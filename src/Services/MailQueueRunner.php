<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

/**
 * A háttérfeldolgozó egy futása: zárolás, előjegyzés, egy adag kiküldése.
 *
 * A tools/process-mail-queue.php (percenkénti cron) és a
 * tools/send-notifications.php küldési módja ugyanezt a logikát futtatja.
 *
 * Egy futás lépései:
 *   1. Nem blokkoló kizárólagos zár (flock) a zárfájlon. Ha egy előző futás
 *      még tart, a futás kimarad, és semmi nem történik.
 *   2. Az esedékes nevezésindítási értesítések előjegyzése.
 *   3. Egy adag kiküldése a levélsorból (MailQueueService::processBatch()).
 *
 * A zárfájlt a futás végén nem töröljük: a törlés és az újralétrehozás
 * között egy másik folyamat egy másik fájlra szerezhetne zárat. Az operációs
 * rendszer a zárat a folyamat leállásakor magától feloldja, így egy
 * megszakadt futás sem akasztja meg a következőt.
 */
final class MailQueueRunner
{
    /** Egy futás legfeljebb ennyi levelet küld, ha a beállítás hiányzik */
    public const DEFAULT_BATCH = 30;

    /** Egy futás időkerete másodpercben, ha a beállítás hiányzik */
    public const DEFAULT_TIME_BUDGET = 45;

    /** Kilépési kód: rendben (vagy egy előző futás még tart) */
    public const EXIT_OK = 0;

    /** Kilépési kód: volt sikertelen vagy beragadt levél */
    public const EXIT_FAILED = 1;

    /** Kilépési kód: a futás nem tudott elindulni vagy váratlan hibán állt meg */
    public const EXIT_ERROR = 2;

    public function __construct(
        private NotificationService $notificationService,
        private string $lockPath,
        private int $batch = self::DEFAULT_BATCH,
        private int $timeBudget = self::DEFAULT_TIME_BUDGET
    ) {
        if ($batch < 1 || $timeBudget < 1) {
            throw new InvalidArgumentException('Az adagméret és az időkeret pozitív egész szám kell legyen.');
        }
    }

    /**
     * Futtató a config/mail.php 'queue_batch' és 'queue_time_budget'
     * értékeivel (lásd limitsFromConfig()).
     *
     * @param array<string, mixed> $mailConfig
     */
    public static function fromConfig(NotificationService $notificationService, string $lockPath, array $mailConfig): self
    {
        $limits = self::limitsFromConfig($mailConfig);

        return new self($notificationService, $lockPath, $limits['batch'], $limits['time_budget']);
    }

    /**
     * Az adagméret és az időkeret a beállításokból.
     *
     * Hiányzó, nem egész vagy nem pozitív értéknél az alapértelmezés
     * (30 levél, 45 másodperc) érvényes, hogy egy elírt .env érték ne
     * állítsa le a kiküldést.
     *
     * @param array<string, mixed> $mailConfig
     * @return array{batch:int, time_budget:int}
     */
    public static function limitsFromConfig(array $mailConfig): array
    {
        return [
            'batch' => self::positiveInt($mailConfig['queue_batch'] ?? null, self::DEFAULT_BATCH),
            'time_budget' => self::positiveInt($mailConfig['queue_time_budget'] ?? null, self::DEFAULT_TIME_BUDGET),
        ];
    }

    /**
     * Egy futás.
     *
     * 'ran' false, ha egy másik futás tartja a zárat; ilyenkor semmi nem
     * történt, és minden darabszám 0.
     *
     * @return array{
     *     ran:bool,
     *     queued:list<array{competition:string, queued:int}>,
     *     sent:int, failed:int, stale:int, released:int
     * }
     * @throws RuntimeException Ha a zárfájl nem hozható létre vagy nem nyitható meg
     */
    public function run(): array
    {
        $handle = $this->acquireLock();

        if ($handle === null) {
            return self::emptySummary(false);
        }

        try {
            $queued = array_values($this->notificationService->enqueueDueRegistrationOpenNotices());
            $batch = $this->notificationService->getMailQueueService()->processBatch($this->batch, $this->timeBudget);

            return [
                'ran' => true,
                'queued' => $queued,
                'sent' => $batch['sent'],
                'failed' => $batch['failed'],
                'stale' => $batch['stale'],
                'released' => $batch['released'],
            ];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Kilépési kód egy futás eredményéből.
     *
     * A beragadt sorelem (stale) is sikertelennek számít: kimenetele
     * ismeretlen, és újra nem küldjük, ezért a címzett valószínűleg nem
     * kapta meg.
     *
     * @param array{sent:int, failed:int, stale:int} $summary
     */
    public static function exitCode(array $summary): int
    {
        return ($summary['failed'] + $summary['stale']) > 0 ? self::EXIT_FAILED : self::EXIT_OK;
    }

    /**
     * Történt-e bármi a futásban (előjegyzés vagy a levélsor változása).
     *
     * @param array{queued:array<mixed>, sent:int, failed:int, stale:int, released:int} $summary
     */
    public static function hasActivity(array $summary): bool
    {
        return $summary['queued'] !== []
            || $summary['sent'] + $summary['failed'] + $summary['stale'] + $summary['released'] > 0;
    }

    /**
     * Egysoros összegzés a naplóba (a cron kimenete percenként egy sor).
     *
     * @param array{
     *     ran:bool,
     *     queued:list<array{competition:string, queued:int}>,
     *     sent:int, failed:int, stale:int, released:int
     * } $summary
     */
    public static function formatSummary(array $summary): string
    {
        if (!$summary['ran']) {
            return 'Egy korábbi feldolgozás még fut, ez a futás kimaradt.';
        }

        $queued = 'előjegyzett értesítés: ' . count($summary['queued']);

        if ($summary['queued'] !== []) {
            $queued .= ' (' . implode(', ', array_map(
                static fn (array $item): string => $item['competition'] . ': ' . $item['queued'] . ' cím',
                $summary['queued']
            )) . ')';
        }

        return $queued
            . '; elküldve: ' . $summary['sent']
            . ', sikertelen: ' . $summary['failed']
            . ', beragadt: ' . $summary['stale']
            . ', sorba visszatéve: ' . $summary['released'];
    }

    /**
     * @return resource|null A zárolt fájl, vagy null, ha más tartja a zárat
     * @throws RuntimeException
     */
    private function acquireLock()
    {
        $directory = dirname($this->lockPath);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('A zárfájl könyvtára nem hozható létre: ' . $directory);
        }

        $handle = @fopen($this->lockPath, 'c');

        if ($handle === false) {
            throw new RuntimeException('A zárfájl nem nyitható meg: ' . $this->lockPath);
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        // Hibakereséshez: melyik folyamat és mikor szerezte a zárat
        ftruncate($handle, 0);
        fwrite($handle, getmypid() . ' ' . date('Y-m-d H:i:s') . "\n");
        fflush($handle);

        return $handle;
    }

    private static function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : $default;
        }

        if (is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
            $number = (int) $value;

            return $number > 0 ? $number : $default;
        }

        return $default;
    }

    /**
     * @return array{ran:bool, queued:list<array{competition:string, queued:int}>, sent:int, failed:int, stale:int, released:int}
     */
    private static function emptySummary(bool $ran): array
    {
        return ['ran' => $ran, 'queued' => [], 'sent' => 0, 'failed' => 0, 'stale' => 0, 'released' => 0];
    }
}
