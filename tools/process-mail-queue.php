<?php

declare(strict_types=1);

/**
 * Okányi Biliárd Klub - levélsor háttérfeldolgozója
 * =============================================================================
 *
 * A webkérések a versenyértesítőket és a nevezési visszaigazolást csak
 * előjegyzik a mail_queue táblába. Ez az eszköz küldi ki őket adagokban:
 *
 *   1. jelzi az esedékes nevezésindítási értesítéseket (előjegyzés),
 *   2. kiküld legfeljebb MAIL_QUEUE_BATCH levelet (alapértelmezés 30),
 *      legfeljebb MAIL_QUEUE_TIME_BUDGET másodperc alatt (alapértelmezés 45),
 *   3. lezárja az érintett értesítéseket (kiküldve / sikertelen).
 *
 * Futtatás a projekt gyökeréből:
 *
 *     php tools/process-mail-queue.php             egy futás
 *     php tools/process-mail-queue.php --verbose   összegzés üres futásnál is
 *
 * Ütemezés percenként (osztott tárhelyen a kezelőfelület cron menüjében):
 *
 *     * * * * * /usr/bin/php /home/<fiók>/okanyibiliard/tools/process-mail-queue.php >> /home/<fiók>/logs/mail-queue.log 2>&1
 *
 *     Windows Feladatütemező:
 *         C:\xampp\php\php.exe C:\xampp\htdocs\tools\process-mail-queue.php
 *
 * Átfedés nincs: a storage/locks/mail-queue.lock fájlon nem blokkoló zárat
 * kér. Ha az előző futás még tart, ez a futás azonnal kilép (kód 0). Egy
 * levelet legfeljebb egyszer küld el: a küldés közben megszakadt levél
 * 10 perc után sikertelenként (ismeretlen kimenetel) zárul, újra nem megy ki.
 *
 * Kimenet: egy sor futásonként. Cronból (nem terminálon) az üres futás
 * nem ír semmit, hogy a napló ne nőjön percenként egy sorral; terminálon
 * vagy --verbose kapcsolóval mindig ír.
 *
 * Kilépési kód:
 *     0  rendben, vagy egy előző futás még tart
 *     1  volt sikertelen vagy beragadt (ismeretlen kimenetelű) levél
 *     2  a futás nem tudott elindulni vagy váratlan hibán állt meg
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
    }
    echo "Ez az eszköz csak parancssorból futtatható.\n";
    exit(2);
}

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Core\Env;
use App\Services\EmailService;
use App\Services\MailQueueRunner;
use App\Services\NotificationService;

$root = dirname(__DIR__);
$verbose = in_array('--verbose', $argv, true) || in_array('-v', $argv, true);
$interactive = function_exists('stream_isatty') && stream_isatty(STDOUT);
$stamp = static fn (): string => '[' . date('Y-m-d H:i:s') . '] ';

try {
    Env::load($root . '/.env');

    try {
        $db = Database::getConnection();
    } catch (\Throwable $e) {
        fwrite(STDERR, $stamp() . 'Nem sikerült kapcsolódni az adatbázishoz: ' . $e->getMessage() . "\n");
        exit(MailQueueRunner::EXIT_ERROR);
    }

    $mailConfig = require $root . '/config/mail.php';
    $notificationService = new NotificationService($db, new EmailService($mailConfig));
    $runner = MailQueueRunner::fromConfig(
        $notificationService,
        $root . '/storage/locks/mail-queue.lock',
        $mailConfig
    );

    $summary = $runner->run();
} catch (\Throwable $e) {
    fwrite(STDERR, $stamp() . 'A levélsor feldolgozása hibával leállt: ' . $e->getMessage() . "\n");
    exit(MailQueueRunner::EXIT_ERROR);
}

if (!$summary['ran'] || $verbose || $interactive || MailQueueRunner::hasActivity($summary)) {
    echo $stamp() . MailQueueRunner::formatSummary($summary) . "\n";
}

exit(MailQueueRunner::exitCode($summary));
