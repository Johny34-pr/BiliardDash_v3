<?php

declare(strict_types=1);

/**
 * Okányi Biliárd Klub - esedékes értesítések kiküldése
 * =============================================================================
 *
 * A nevezés megnyílása IDŐPONT, nem felhasználói művelet: nincs olyan kérés,
 * amihez a körlevél kiküldését hozzá lehetne kötni. Ez az eszköz kilistázza
 * azokat a versenyeket, amelyeknél a nevezés már megnyílt, de az értesítés
 * még nem ment ki.
 *
 * Küldési módban ugyanazt teszi, mint a tools/process-mail-queue.php egy
 * futása: előjegyzi az esedékes értesítéseket a levélsorba, majd kiküld egy
 * adagot a levélsorból (MAIL_QUEUE_BATCH levél, MAIL_QUEUE_TIME_BUDGET
 * másodperc). A levélsorban várakozó többi levél (például nevezési
 * visszaigazolás) is ilyenkor megy ki, akkor is, ha nincs esedékes verseny.
 * Ugyanazt a zárfájlt használja, így a két eszköz nem fut egymással átfedve.
 *
 * Futtatás a projekt gyökeréből:
 *
 *     php tools/send-notifications.php            előjegyzés + egy adag kiküldése
 *     php tools/send-notifications.php --check    csak jelentés, küldés nélkül
 *
 * Ütemezés: az ajánlott cron bejegyzés a tools/process-mail-queue.php
 * percenkénti futtatása (lásd annak fejlécét). Ez az eszköz a meglévő
 * cron bejegyzések kedvéért marad meg; ha csak ez van ütemezve, egy futás
 * csak egy adagot küld ki, a maradék a következő futásra vár.
 *
 *     Linux cron (régi bejegyzés, továbbra is működik):
 *         0 8 * * * cd /var/www/okanyibiliard && php tools/send-notifications.php
 *
 *     Windows Feladatütemező:
 *         C:\xampp\php\php.exe C:\xampp\htdocs\tools\send-notifications.php
 *
 * Kétszeres kiküldés nem fordulhat elő: a competition_notifications tábla
 * (competition_id, kind) párja egyedi, és a foglalás megelőzi az
 * előjegyzést; a levélsor egy levelet legfeljebb egyszer küld el. Ezért az
 * eszköz bármikor, akárhányszor futtatható.
 *
 * Kilépési kód:
 *     0  rendben, vagy egy másik feldolgozás még tart
 *     1  nincs adatbázis-kapcsolat, vagy volt sikertelen / beragadt levél
 *     2  a levélsor feldolgozása váratlan hibán állt meg
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Core\Env;
use App\Models\CompetitionNotification;
use App\Services\EmailService;
use App\Services\MailQueueRunner;
use App\Services\NotificationService;

$root = dirname(__DIR__);
$checkOnly = in_array('--check', $argv, true);

Env::load($root . '/.env');

try {
    $db = Database::getConnection();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Nem sikerült kapcsolódni az adatbázishoz: ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Fut a MySQL kiszolgáló?\n");
    exit(1);
}

$mailConfig = require $root . '/config/mail.php';
$emailService = new EmailService($mailConfig);
$notificationService = new NotificationService($db, $emailService);
$notificationModel = new CompetitionNotification($db);

$due = $notificationModel->findDueForRegistrationOpen();
$recipientCount = $notificationService->countRecipients();

echo "Esedékes értesítések\n";
echo '  Regisztrált tag: ' . $recipientCount . "\n";
echo '  Kiküldésre váró verseny: ' . count($due) . "\n\n";

if ($due === []) {
    echo "Nincs kiküldésre váró értesítés.\n";

    // --check mód: csak jelentés. Küldési módban a levélsor ettől még
    // tartalmazhat függő leveleket, ezért a feldolgozás lefut.
    if ($checkOnly) {
        exit(0);
    }
} else {
    foreach ($due as $competition) {
        echo '  - ' . $competition['name']
            . ' (nevezési határidő: ' . date('Y. m. d. H:i', strtotime($competition['registration_deadline'])) . ")\n";
    }

    echo "\n";

    if ($checkOnly) {
        echo "--check mód: levél nem került kiküldésre.\n";
        exit(0);
    }

    if ($recipientCount === 0) {
        // Címzett nélkül az előjegyzés kimarad (foglalás nélkül), így a
        // versenyek kiküldésre várók maradnak; a levélsor ettől még fut.
        echo "Nincs regisztrált tag, akinek ki lehetne küldeni. A versenyek\n";
        echo "kiküldésre várónak maradnak, amíg lesz címzett.\n\n";
    }
}

// Küldési mód: a tools/process-mail-queue.php egy futása (zár, előjegyzés,
// egy adag kiküldése a levélsorból), ugyanazzal a zárfájllal.
try {
    $summary = MailQueueRunner::fromConfig(
        $notificationService,
        $root . '/storage/locks/mail-queue.lock',
        $mailConfig
    )->run();
} catch (\Throwable $e) {
    fwrite(STDERR, 'A levélsor feldolgozása hibával leállt: ' . $e->getMessage() . "\n");
    exit(MailQueueRunner::EXIT_ERROR);
}

if (!$summary['ran']) {
    echo MailQueueRunner::formatSummary($summary) . "\n";
    exit(MailQueueRunner::EXIT_OK);
}

foreach ($summary['queued'] as $result) {
    echo '  előjegyezve: ' . $result['competition'] . ' - ' . $result['queued'] . " címre\n";
}

$totalSent = $summary['sent'];
$totalFailed = $summary['failed'] + $summary['stale'];

echo "\nEbben a futásban: " . $totalSent . ' elküldött levél';
echo $totalFailed > 0 ? ', ' . $totalFailed . " sikertelen.\n" : ".\n";

if ($summary['released'] > 0) {
    echo 'Az időkeret miatt ' . $summary['released'] . " levél a következő futásra vár.\n";
}

if ($totalFailed > 0) {
    echo "\nA sikertelen címek a szerver naplójában szerepelnek. Ellenőrizd az\n";
    echo "SMTP beállításokat a .env fájlban (MAIL_HOST, MAIL_USERNAME, MAIL_PASSWORD).\n";
}

exit(MailQueueRunner::exitCode($summary));
