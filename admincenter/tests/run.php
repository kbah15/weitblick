<?php
declare(strict_types=1);

/**
 * Tests für Kern und Lizenzvergabe. Brauchen eine LEERE MySQL/MariaDB-Testdatenbank:
 *
 *   AC_TEST_DSN="mysql:host=127.0.0.1;dbname=ac_test;charset=utf8mb4" AC_TEST_USER=ac AC_TEST_PASS=ac php tests/run.php
 *
 * Achtung: Alle Tabellen der Testdatenbank werden gelöscht.
 */

putenv('AC_CONFIG=/nonexistent');
require dirname(__DIR__) . '/app/bootstrap.php';

use Admincenter\Core\Config;
use Admincenter\Core\Db;
use Admincenter\Core\Mailer;
use Admincenter\Core\Migrator;
use Admincenter\Core\Settings;
use Admincenter\Calendar\CalendarException;
use Admincenter\Calendar\CalendarService as Cal;
use Admincenter\Calendar\IcsParser;
use Admincenter\Core\Secret;
use Admincenter\Pdf\PdfDocument;
use Admincenter\Sales\Company;
use Admincenter\Sales\PriceList;
use Admincenter\Sales\QuotePdf;
use Admincenter\Sales\SalesException;
use Admincenter\Sales\SalesService as Sales;
use Admincenter\Core\Totp;
use Admincenter\Jarvis\Briefing;
use Admincenter\Jarvis\JarvisException;
use Admincenter\Jarvis\JarvisService as Jarvis;
use Admincenter\Inquiries\ImapClient;
use Admincenter\Inquiries\InquiryException;
use Admincenter\Inquiries\InquiryService as I;
use Admincenter\Inquiries\MailboxFetcher;
use Admincenter\Inquiries\MimeMessage;
use Admincenter\Mail\MailTemplates;
use Admincenter\Licensing\LicenseException;
use Admincenter\Licensing\LicenseKey;
use Admincenter\Licensing\LicenseService as L;
use Admincenter\Licensing\ProductModules;
use Admincenter\Licensing\Signer;
use Admincenter\Updates\UpdateException;
use Admincenter\Updates\UpdateService as Upd;
use Admincenter\Tickets\TicketException;
use Admincenter\Tickets\TicketService as TK;

$kp = Signer::generateKeypair();
Config::set([
    'timezone' => 'Europe/Vienna',
    'license' => ['key_pepper' => bin2hex(random_bytes(32)), 'signing_secret' => $kp['secret'], 'token_ttl_hours' => 168, 'grace_days' => 7],
    'mail' => ['driver' => 'memory'],
    'updates' => ['dir' => sys_get_temp_dir() . '/ac-test-releases-' . getmypid()],
]);

$dsn = getenv('AC_TEST_DSN') ?: 'mysql:host=127.0.0.1;dbname=ac_test;charset=utf8mb4';
$pdo = new PDO($dsn, getenv('AC_TEST_USER') ?: 'ac', getenv('AC_TEST_PASS') ?: 'ac', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET time_zone = '+00:00'");
Db::setPdo($pdo);

// Testdatenbank leeren
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $pdo->exec("DROP TABLE `$t`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  ✓ $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $name\n      " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function ok(bool $cond, string $msg = 'Bedingung nicht erfüllt'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}
function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($msg ? "$msg: " : '') . 'erwartet ' . var_export($expected, true) . ', erhalten ' . var_export($actual, true));
    }
}
function throws(callable $fn, string $contains = ''): void
{
    try {
        $fn();
    } catch (LicenseException $e) {
        if ($contains !== '' && !str_contains($e->getMessage(), $contains)) {
            throw new RuntimeException("Falsche Meldung: {$e->getMessage()}");
        }
        return;
    }
    throw new RuntimeException('LicenseException erwartet');
}
function customer(string $name = 'ICC Fassadentechnik'): int
{
    $now = Db::now();
    return Db::insert('customers', ['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
}
function product(string $code): int
{
    return (int) Db::value('SELECT id FROM products WHERE code = ?', [$code]);
}

echo "Kern\n";

test('TOTP entspricht RFC 6238 (Testvektor)', function () {
    $secret = Totp::base32Encode('12345678901234567890');
    eq('287082', Totp::code($secret, 59));
    eq('081804', Totp::code($secret, 1111111109));
    ok(Totp::verify($secret, '287082', 59));
    ok(Totp::verify($secret, '287 082', 89), 'Toleranz ±30 s');
    ok(!Totp::verify($secret, '000000', 59));
});

test('Migrationen laufen auf leerer Datenbank und nur einmal', function () {
    eq(['001_core_und_lizenzen.sql', '002_email_designer.sql', '003_anfragen.sql', '004_kalender.sql', '005_angebote_auftraege.sql', '006_preise.sql', '007_jarvis.sql', '008_module.sql', '009_tickets.sql', '010_updates.sql'], Migrator::migrate());
    eq([], Migrator::migrate());
    eq([], Migrator::pending());
    ok((int) Db::value("SELECT COUNT(*) FROM products WHERE code = 'SAFETYHUB'") === 1);
    ok((int) Db::value("SELECT COUNT(*) FROM products WHERE code = 'ARIS'") === 0, 'A.R.I.S. bleibt ausgenommen');
});

test('Adressen ohne mod_rewrite (index.php?r=) und mit schönen Adressen', function () {
    $_SERVER['SCRIPT_NAME'] = '/admincenter/public/index.php';
    eq('/admincenter/public', Admincenter\Core\Http::base());
    eq('/admincenter/public/index.php', url('/'));
    eq('/admincenter/public/index.php?r=/einrichtung', url('/einrichtung'));
    eq('/admincenter/public/index.php?r=/lizenzen/neu&kunde=5', url('/lizenzen/neu?kunde=5'));
    eq('/admincenter/public/assets/app.css', asset('/assets/app.css'));
    $_GET['r'] = '/lizenzen/7';
    eq('/lizenzen/7', Admincenter\Core\Http::path());
    unset($_GET['r']);
    $_SERVER['REQUEST_URI'] = '/admincenter/public/index.php?x=1';
    eq('/', Admincenter\Core\Http::path());
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    eq('', Admincenter\Core\Http::base());
    eq('/index.php?r=/kunden', url('/kunden'));
});

echo "Schlüssel und Signatur\n";

test('Schlüsselformat WB-XXXXX-XXXXX-XXXXX-XXXXX, eindeutig', function () {
    $seen = [];
    for ($i = 0; $i < 500; $i++) {
        $k = LicenseKey::generate();
        ok((bool) preg_match('/^WB(-[0-9A-HJKMNP-TV-Z]{5}){4}$/', $k), "Format: $k");
        $seen[$k] = true;
    }
    eq(500, count($seen));
});

test('Schlüsseleingabe wird tolerant normalisiert', function () {
    $k = LicenseKey::generate();
    eq($k, LicenseKey::normalize(strtolower(str_replace('-', ' ', $k))));
    eq(LicenseKey::hash($k), LicenseKey::hash(' ' . strtolower($k) . ' '));
    eq('WB-00000-11111-AAAAA-VVVVV', LicenseKey::normalize('wb-OOOOO-iIlL1-aaaaa-uuuuu'));
    eq('', LicenseKey::normalize('WB-123'));
});

test('Signatur: gültig, manipuliert, falscher Schlüssel', function () use ($kp) {
    $t = Signer::sign(['email' => 'a@b.at', 'exp' => 1]);
    eq('a@b.at', Signer::verify($t, $kp['public'])['email'] ?? null);
    [$body, $sig] = explode('.', $t);
    $forged = Signer::b64url((string) json_encode(['email' => 'evil@b.at', 'exp' => 1])) . '.' . $sig;
    eq(null, Signer::verify($forged, $kp['public']));
    eq(null, Signer::verify($t, Signer::generateKeypair()['public']));
    eq(null, Signer::verify('kaputt', $kp['public']));
});

echo "Lizenzvergabe\n";

$cust = customer();
$safety = product('SAFETYHUB');
$elina = product('ELINA');

test('Paket mit 5 Lizenzen, 3 E-Mails: 3 Schlüssel, 2 frei', function () use ($cust, $safety) {
    $res = L::createPackage($cust, $safety, 5, ['Anna@ICC.at', 'bernd@icc.at', 'carla@icc.at'], 'BUSINESS', '2026-01-01', '2099-12-31');
    eq(3, count($res['keys']));
    ok(isset($res['keys']['anna@icc.at']), 'E-Mail wird klein geschrieben');
    eq(3, L::usedSeats($res['package_id']));
    $stored = Db::all('SELECT key_hash, key_hint FROM licenses WHERE package_id = ?', [$res['package_id']]);
    foreach ($stored as $row) {
        ok(!in_array($row['key_hash'], $res['keys'], true), 'kein Klartext in der Datenbank');
        eq(64, strlen((string) $row['key_hash']));
    }
    $audit = (string) Db::value('SELECT GROUP_CONCAT(details) FROM audit_log');
    foreach ($res['keys'] as $k) {
        ok(!str_contains($audit, $k), 'kein Schlüssel im Protokoll');
    }
});

test('Mehr E-Mails als Lizenzen, doppelte oder ungültige Adressen werden abgelehnt', function () use ($cust, $safety) {
    throws(fn () => L::createPackage($cust, $safety, 1, ['a@x.at', 'b@x.at']), 'nur 1 Lizenzen');
    throws(fn () => L::createPackage($cust, $safety, 5, ['a@x.at', 'A@x.at']), 'doppelt');
    throws(fn () => L::createPackage($cust, $safety, 5, ['keine-mail']), 'Ungültige E-Mail');
    throws(fn () => L::createPackage($cust, $safety, 0, []));
    throws(fn () => L::createPackage($cust, $safety, 1, [], 'STANDARD', '2027-01-01', '2026-01-01'), 'vor Gültig ab');
});

test('E-Mail-Liste aus Textfeld (Zeilen, Komma, Strichpunkt)', function () {
    eq(['a@x.at', 'b@x.at', 'c@x.at'], L::parseEmailList("a@x.at\n b@x.at; c@x.at,\n"));
});

test('Gültige Lizenz: Aktivierung und signierte Bescheinigung', function () use ($cust, $safety, $kp) {
    $res = L::createPackage($cust, $safety, 1, ['dora@icc.at'], 'STANDARD', '2026-01-01', '2099-06-30');
    $key = $res['keys']['dora@icc.at'];
    $r = L::validate('safetyhub', 'Dora@ICC.at ', strtolower($key), 'inst-1', 'Büro-PC', '10.0.0.1');
    eq(true, $r['valid'], $r['reason']);
    $payload = Signer::verify($r['token'], $kp['public']);
    ok($payload !== null, 'Token-Signatur');
    eq('SAFETYHUB', $payload['product']);
    eq('dora@icc.at', $payload['email']);
    eq('inst-1', $payload['installation_id']);
    ok($payload['exp'] > time() && $payload['exp'] <= time() + 168 * 3600, 'Ablauf der Bescheinigung');
    eq(1, (int) Db::value('SELECT COUNT(*) FROM activations'));
    // Zweiter Aufruf derselben Installation legt keine neue Aktivierung an
    eq(true, L::validate('SAFETYHUB', 'dora@icc.at', $key, 'inst-1')['valid']);
    eq(1, (int) Db::value('SELECT COUNT(*) FROM activations'));
});

test('Ablehnungsgründe: Schlüssel, E-Mail, Produkt, Anfrage', function () use ($cust, $safety) {
    $key = L::createPackage($cust, $safety, 1, ['emil@icc.at'])['keys']['emil@icc.at'];
    eq('invalid_key', L::validate('SAFETYHUB', 'emil@icc.at', LicenseKey::generate(), 'i')['reason']);
    eq('invalid_key', L::validate('SAFETYHUB', 'emil@icc.at', 'WB-1234', 'i')['reason']);
    eq('email_mismatch', L::validate('SAFETYHUB', 'fremd@icc.at', $key, 'i')['reason']);
    eq('wrong_product', L::validate('ELINA', 'emil@icc.at', $key, 'i')['reason']);
    eq('invalid_request', L::validate('SAFETYHUB', 'emil@icc.at', $key, '')['reason']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM activations a JOIN licenses l ON l.id = a.license_id WHERE l.email = ?', ['emil@icc.at']));
});

test('Gerätegrenze je Lizenz, Gerät entfernen gibt Platz frei', function () use ($cust, $elina) {
    $res = L::createPackage($cust, $elina, 1, ['fritz@icc.at'], 'STANDARD', null, null, 2);
    $key = $res['keys']['fritz@icc.at'];
    eq(true, L::validate('ELINA', 'fritz@icc.at', $key, 'a')['valid']);
    eq(true, L::validate('ELINA', 'fritz@icc.at', $key, 'b')['valid']);
    eq('activation_limit', L::validate('ELINA', 'fritz@icc.at', $key, 'c')['reason']);
    eq(true, L::validate('ELINA', 'fritz@icc.at', $key, 'a')['valid'], 'bekanntes Gerät geht weiter');
    $act = (int) Db::value("SELECT a.id FROM activations a JOIN licenses l ON l.id = a.license_id WHERE l.email = 'fritz@icc.at' AND a.installation_id = 'b'");
    L::removeActivation($act);
    eq(true, L::validate('ELINA', 'fritz@icc.at', $key, 'c')['valid']);
});

test('Sperren, Entsperren, Widerrufen', function () use ($cust, $safety) {
    $res = L::createPackage($cust, $safety, 1, ['gina@icc.at']);
    $key = $res['keys']['gina@icc.at'];
    $id = (int) Db::value('SELECT id FROM licenses WHERE package_id = ?', [$res['package_id']]);
    L::setStatus($id, 'suspended');
    eq('license_suspended', L::validate('SAFETYHUB', 'gina@icc.at', $key, 'x')['reason']);
    L::setStatus($id, 'active');
    eq(true, L::validate('SAFETYHUB', 'gina@icc.at', $key, 'x')['valid']);
    L::setStatus($id, 'revoked');
    eq('license_revoked', L::validate('SAFETYHUB', 'gina@icc.at', $key, 'x')['reason']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM activations WHERE license_id = ?', [$id]), 'Geräte gelöscht');
    throws(fn () => L::setStatus($id, 'active'), 'bleiben widerrufen');
    eq(0, L::usedSeats($res['package_id']), 'widerrufene Lizenz gibt Platz frei');
});

test('Paket gesperrt, abgelaufen, noch nicht gültig', function () use ($cust, $safety) {
    $res = L::createPackage($cust, $safety, 2, ['hans@icc.at'], 'STANDARD', '2026-01-01', '2099-01-01');
    $key = $res['keys']['hans@icc.at'];
    $pid = $res['package_id'];
    L::updatePackage($pid, 2, '2099-01-01', 'suspended', 3, '');
    eq('package_suspended', L::validate('SAFETYHUB', 'hans@icc.at', $key, 'x')['reason']);
    L::updatePackage($pid, 2, '2026-01-02', 'active', 3, '');
    eq('expired', L::validate('SAFETYHUB', 'hans@icc.at', $key, 'x')['reason']);
    $future = L::createPackage($cust, $safety, 1, ['ida@icc.at'], 'STANDARD', '2099-01-01');
    eq('not_yet_valid', L::validate('SAFETYHUB', 'ida@icc.at', $future['keys']['ida@icc.at'], 'x')['reason']);
});

test('Bescheinigung endet spätestens mit dem Lizenzende', function () use ($cust, $safety) {
    $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/Vienna')))->format('Y-m-d');
    $res = L::createPackage($cust, $safety, 1, ['jana@icc.at'], 'TEST', '2026-01-01', $tomorrow);
    $r = L::validate('SAFETYHUB', 'jana@icc.at', $res['keys']['jana@icc.at'], 'x');
    eq(true, $r['valid']);
    $payload = Signer::verify($r['token'], Signer::publicKey());
    eq(strtotime($tomorrow . ' 23:59:59 UTC'), $payload['exp']);
});

test('Freie Lizenzen vergeben bis das Paket voll ist, dann aufstocken', function () use ($cust, $safety) {
    $res = L::createPackage($cust, $safety, 2, ['k1@icc.at']);
    $pid = $res['package_id'];
    $k2 = L::addLicense($pid, 'k2@icc.at');
    eq(true, L::validate('SAFETYHUB', 'k2@icc.at', $k2, 'x')['valid']);
    throws(fn () => L::addLicense($pid, 'k3@icc.at'), 'Alle Lizenzen');
    throws(fn () => L::addLicense($pid, 'k1@icc.at'));
    throws(fn () => L::updatePackage($pid, 1, null, 'active', 3, ''), 'bereits 2 Lizenzen');
    L::updatePackage($pid, 5, null, 'active', 3, 'aufgestockt');
    L::addLicense($pid, 'k3@icc.at');
    eq(3, L::usedSeats($pid));
});

test('Neu ausstellen macht den alten Schlüssel ungültig', function () use ($cust, $safety) {
    $res = L::createPackage($cust, $safety, 1, ['lena@icc.at']);
    $old = $res['keys']['lena@icc.at'];
    $id = (int) Db::value('SELECT id FROM licenses WHERE package_id = ?', [$res['package_id']]);
    L::validate('SAFETYHUB', 'lena@icc.at', $old, 'x');
    $new = L::reissue($id);
    ok($new !== $old);
    eq('invalid_key', L::validate('SAFETYHUB', 'lena@icc.at', $old, 'x')['reason']);
    eq(true, L::validate('SAFETYHUB', 'lena@icc.at', $new, 'y')['valid']);
});

test('Übertragen auf neue E-Mail: alter Inhaber und alter Schlüssel ungültig', function () use ($cust, $safety) {
    $res = L::createPackage($cust, $safety, 1, ['max@icc.at']);
    $old = $res['keys']['max@icc.at'];
    $id = (int) Db::value('SELECT id FROM licenses WHERE package_id = ?', [$res['package_id']]);
    $new = L::transfer($id, 'Nina@icc.at');
    eq('nina@icc.at', L::license($id)['email']);
    eq('invalid_key', L::validate('SAFETYHUB', 'max@icc.at', $old, 'x')['reason']);
    eq('email_mismatch', L::validate('SAFETYHUB', 'max@icc.at', $new, 'x')['reason']);
    eq(true, L::validate('SAFETYHUB', 'nina@icc.at', $new, 'x')['valid']);
});

test('Schlüssel per E-Mail senden', function () use ($cust, $safety) {
    Mailer::$sent = [];
    $res = L::createPackage($cust, $safety, 1, ['otto@icc.at'], 'STANDARD', '2026-01-01', '2027-12-31');
    $key = $res['keys']['otto@icc.at'];
    $id = (int) Db::value('SELECT id FROM licenses WHERE package_id = ?', [$res['package_id']]);
    ok(L::sendKey($id, $key));
    eq(1, count(Mailer::$sent));
    eq('otto@icc.at', Mailer::$sent[0]['to']);
    ok(str_contains(Mailer::$sent[0]['body'], $key), 'Schlüssel im Text');
    ok(str_contains(Mailer::$sent[0]['body'], '31.12.2027'), 'Ablaufdatum im Text');
    ok(Db::value('SELECT sent_at FROM licenses WHERE id = ?', [$id]) !== null);
    throws(fn () => L::sendKey($id, LicenseKey::generate()), 'passt nicht');
});


echo "E-Mail-Designer\n";

test('Lizenzmail als HTML mit Textfassung, Gestaltung aus dem Designer', function () use ($cust, $safety) {
    Settings::set('mail.brand_name', 'WEITBLICK Test');
    Settings::set('mail.color_primary', '#aa3300');
    Settings::set('mail.footer', "WEITBLICK\nAttersee");
    Settings::set('mail.from_email', 'lizenz@weitblick.test');
    Mailer::$sent = [];
    $res = L::createPackage($cust, $safety, 1, ['paula@icc.at']);
    $id = (int) Db::value('SELECT id FROM licenses WHERE package_id = ?', [$res['package_id']]);
    ok(L::sendKey($id, $res['keys']['paula@icc.at']));
    $m = Mailer::$sent[0];
    eq('Ihr Lizenzschlüssel für SafetyHub', $m['subject']);
    ok(str_contains((string) $m['html'], '#aa3300'), 'Farbe im HTML');
    ok(str_contains((string) $m['html'], $res['keys']['paula@icc.at']), 'Schlüssel im HTML');
    ok(str_contains($m['body'], 'Attersee'), 'Fußzeile im Text');
    ok(str_contains($m['headers']['From'], 'lizenz@weitblick.test'));
    ok(str_contains($m['headers']['Content-Type'], 'multipart/alternative'));
});

test('Eigene Vorlage, Platzhalter, Zurücksetzen', function () {
    MailTemplates::save('license_key', 'Lizenz {{produkt}} für {{kunde}}', "Hallo,\n\n[[button Jetzt aktivieren | https://weitblick.at/x]]\n\n{{unbekannt}}", null);
    $m = MailTemplates::render('license_key', ['produkt' => 'ELINA', 'kunde' => 'Muster']);
    eq('Lizenz ELINA für Muster', $m['subject']);
    ok(str_contains($m['html'], 'href="https://weitblick.at/x"'), 'Schaltfläche');
    ok(str_contains($m['text'], 'Jetzt aktivieren: https://weitblick.at/x'), 'Schaltfläche als Text');
    ok(str_contains($m['text'], '{{unbekannt}}'), 'unbekannte Platzhalter bleiben stehen');
    MailTemplates::reset('license_key');
    eq(false, MailTemplates::get('license_key')['custom']);
});

test('Werte können kein HTML, keine Steuerzeichen und keinen zweiten Header einschleusen', function () {
    $m = MailTemplates::render('license_key', [
        'produkt' => "<script>x</script>\r\nBcc: boese@x.at",
        'kunde' => '[[button Klick | javascript:alert(1)]]',
        'email' => 'a@b.at', 'lizenzschluessel' => 'k', 'edition' => 'e', 'gueltig_bis' => 'g',
    ]);
    ok(!str_contains($m['html'], '<script>'), 'HTML maskiert');
    ok(!str_contains($m['subject'], "\n") && !str_contains($m['subject'], "\r"), 'Betreff einzeilig');
    ok(!str_contains($m['html'], 'href="javascript'), 'kein eingeschleuster Link');
});

test('Schaltflächen nur mit http(s)- oder mailto-Link', function () {
    MailTemplates::save('license_key', 'x', "[[button A | javascript:alert(1)]]\n\n[[button B | mailto:a@b.at]]", null);
    $m = MailTemplates::render('license_key', []);
    ok(!str_contains($m['html'], 'javascript:'));
    ok(str_contains($m['html'], 'mailto:a@b.at'));
    MailTemplates::reset('license_key');
});


echo "Anfragen\n";

/** IMAP-Server-Attrappe: Antworten werden vorab in die Verbindung geschrieben. @param list<string> $lines */
function fakeImap(array $lines): ImapClient
{
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($server, implode('', $lines));
    $GLOBALS['imapServers'][] = $server; // offen halten
    stream_set_timeout($client, 2);
    return new ImapClient($client);
}
function rawMail(string $from, string $subject, string $body, string $msgId, string $extra = ''): string
{
    return "From: $from\r\nTo: anfrage@weitblick.test\r\nSubject: $subject\r\nMessage-ID: <$msgId>\r\nDate: Tue, 24 Nov 2026 09:15:00 +0100\r\n{$extra}Content-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
}

test('Zugangsdaten werden verschlüsselt gespeichert', function () {
    $enc = Secret::encrypt('geheim-ß-123');
    ok(str_starts_with($enc, 'v1:') && !str_contains($enc, 'geheim'));
    eq('geheim-ß-123', Secret::decrypt($enc));
    eq('', Secret::decrypt('v1:' . base64_encode(str_repeat('x', 60))), 'manipuliert');
    eq('', Secret::encrypt(''));
});

test('E-Mail lesen: Multipart, Quoted-Printable, Latin-1, kodierter Betreff', function () {
    $raw = "From: =?ISO-8859-1?Q?J=FCrgen_M=FCller?= <Juergen@Beispiel.AT>\r\n"
        . "Subject: =?UTF-8?B?QW5mcmFnZSB6dSBFTElOQSDigJMgRGVtbw==?=\r\n"
        . "Message-ID: <abc123@beispiel.at>\r\nDate: Tue, 24 Nov 2026 08:00:00 +0100\r\nMIME-Version: 1.0\r\n"
        . "Content-Type: multipart/mixed; boundary=\"aussen\"\r\n\r\n"
        . "Preamble\r\n--aussen\r\nContent-Type: multipart/alternative; boundary=innen\r\n\r\n"
        . "--innen\r\nContent-Type: text/plain; charset=ISO-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
        . "Gr=FC=DF Gott,\r\nwir h=E4tten gerne eine Vorf=FChrung.=\r\n Danke!\r\n"
        . "--innen\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>HTML-Fassung</p>\r\n--innen--\r\n"
        . "--aussen\r\nContent-Type: application/pdf; name=x.pdf\r\nContent-Disposition: attachment; filename=x.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\nJVBERi0=\r\n--aussen--\r\n";
    $m = MimeMessage::parse($raw);
    eq('juergen@beispiel.at', $m->fromEmail);
    eq('Jürgen Müller', $m->fromName);
    eq('Anfrage zu ELINA – Demo', $m->subject);
    eq('abc123@beispiel.at', $m->messageId);
    eq('2026-11-24 07:00:00', $m->date);
    eq("Grüß Gott,\nwir hätten gerne eine Vorführung. Danke!", $m->text);
    ok(!$m->automatic && !$m->bounce && !$m->ownMail);
});

test('E-Mail lesen: nur HTML (Base64), Reply-To, Abwesenheitsnotiz, eigene Mails', function () {
    $html = '<html><head><style>p{color:red}</style></head><body><p>Hallo&nbsp;Team,</p><p>Zeile 1<br>Zeile 2</p><ul><li>A</li></ul></body></html>';
    $raw = "From: Formular <noreply@website.at>\r\nReply-To: \"Eva Kunde\" <eva@kunde.at>\r\nSubject: Kontakt\r\nAuto-Submitted: auto-generated\r\n"
        . "Content-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html));
    $m = MimeMessage::parse($raw);
    eq('eva@kunde.at', $m->fromEmail);
    eq('Eva Kunde', $m->fromName);
    eq("Hallo Team,\n\nZeile 1\nZeile 2\n\n- A", $m->text);
    ok($m->automatic, 'automatisch');
    $b = MimeMessage::parse("From: MAILER-DAEMON@mx.at\r\nSubject: Undelivered\r\n\r\nx");
    ok($b->bounce);
    $own = MimeMessage::parse("From: a@b.at\r\nX-Weitblick-Admincenter: 1.2.0\r\nSubject: Neue Anfrage\r\n\r\nx");
    ok($own->ownMail);
});

test('IMAP-Client: Anmeldung, ungelesene Mails, Abruf mit Literal, als gelesen markieren', function () {
    $mail = "Subject: Test\r\n\r\nHallo\r\n";
    $c = fakeImap([
        "* OK IMAP4rev1 bereit\r\n",
        "A001 OK LOGIN completed\r\n",
        "* 3 EXISTS\r\n* OK [UIDVALIDITY 1]\r\nA002 OK [READ-WRITE] SELECT completed\r\n",
        "* SEARCH 12 5\r\nA003 OK SEARCH completed\r\n",
        "* 1 FETCH (UID 5 BODY[] {" . strlen($mail) . "}\r\n" . $mail . ")\r\nA004 OK FETCH completed\r\n",
        "A005 OK STORE completed\r\n",
        "* BYE\r\nA006 OK LOGOUT completed\r\n",
    ]);
    $c->greeting();
    $c->login('anfrage@weitblick.test', 'pa"ss');
    $c->select('INBOX');
    eq([5, 12], $c->unseen());
    eq($mail, $c->fetch(5));
    $c->markSeen(5);
    $c->logout();
    $bad = fakeImap(["* OK bereit\r\n", "A001 NO [AUTHENTICATIONFAILED] Invalid credentials\r\n"]);
    $bad->greeting();
    try {
        $bad->login('x', 'y');
        ok(false, 'Fehler erwartet');
    } catch (RuntimeException $e) {
        ok(str_contains($e->getMessage(), 'Anmeldung am Postfach fehlgeschlagen'));
    }
});

test('Anfrage vom Website-Formular: Nummer, Kunde erkannt, Team und Absender bekommen Mail', function () {
    Mailer::$sent = [];
    Settings::set('inquiry.notify_email', 'andreas@weitblick.test, office@weitblick.test');
    $cid = customer('Seebad Attersee');
    Db::run('UPDATE customers SET email = ? WHERE id = ?', ['info@seebad.at', $cid]);
    $id = I::create([
        'name' => "Max  Bad\r\nBcc: x@y.at", 'email' => 'INFO@seebad.at', 'phone' => '0664 1', 'company' => 'Seebad',
        'message' => "Wir brauchen 10 Lizenzen.\r\nDanke", 'product' => 'safetyhub', 'page' => 'Kontakt',
    ], 'web');
    $i = I::find($id);
    eq(sprintf('A-%s-%04d', date('Y'), $id), $i['number']);
    eq('new', $i['status']);
    eq($cid, (int) $i['customer_id'], 'Kunde über E-Mail erkannt');
    eq('SafetyHub', $i['product_name']);
    eq('Max Bad Bcc: x@y.at', $i['name'], 'Name einzeilig');
    eq('Wir brauchen 10 Lizenzen.', $i['subject'], 'Betreff aus erster Zeile');
    eq("Wir brauchen 10 Lizenzen.\nDanke", $i['message']);
    eq(3, count(Mailer::$sent));
    eq(['andreas@weitblick.test', 'office@weitblick.test', 'info@seebad.at'], array_column(Mailer::$sent, 'to'));
    ok(str_contains(Mailer::$sent[0]['subject'], $i['number']));
    eq('info@seebad.at', Mailer::$sent[0]['headers']['Reply-To'], 'Team antwortet direkt dem Kunden');
    ok(!str_contains((string) Mailer::$sent[0]['html'], 'Unternehmen:</td><td') || str_contains((string) Mailer::$sent[0]['html'], 'Seebad'));
    ok(str_contains(Mailer::$sent[2]['subject'], '[' . $i['number'] . ']'), 'Bestätigung mit Nummer im Betreff');
});

test('Pflichtfelder und leere Felder in der Benachrichtigung', function () {
    Mailer::$sent = [];
    foreach ([[['email' => 'a@b.at'], 'Nachricht'], [['message' => 'x'], 'E-Mail-Adresse'], [['message' => 'x', 'email' => 'kaputt'], 'ungültig']] as [$in, $msg]) {
        try {
            I::create($in, 'web');
            ok(false, 'Fehler erwartet');
        } catch (InquiryException $e) {
            ok(str_contains($e->getMessage(), $msg), $e->getMessage());
        }
    }
    eq(0, count(Mailer::$sent));
    I::create(['message' => 'Rückruf erbeten', 'name' => 'Herr Huber'], 'manual');
    eq(2, count(Mailer::$sent), 'manuell: nur Team, keine Bestätigung');
    ok(!str_contains(Mailer::$sent[0]['body'], 'Telefon:'), 'leere Zeile im Kasten fällt weg');
    ok(!str_contains((string) Mailer::$sent[0]['html'], '>Telefon<'));
});

test('Antwort, Status, Zuständigkeit, Notiz, Kunde anlegen', function () {
    Mailer::$sent = [];
    Settings::set('inquiry.confirm', '0');
    $id = I::create(['name' => 'Eva Neu', 'company' => 'Neu GmbH', 'email' => 'eva@neu.at', 'message' => 'Angebot bitte'], 'web');
    eq(2, count(Mailer::$sent), 'Bestätigung abgeschaltet');
    $uid = Db::insert('users', ['email' => 'm@weitblick.test', 'name' => 'Mia', 'password_hash' => 'x', 'role' => 'staff', 'created_at' => Db::now()]);
    I::assign($id, $uid, $uid);
    eq('open', I::find($id)['status']);
    I::note($id, 'Rückruf Dienstag', $uid);
    Settings::set('inquiry.imap_enabled', '1');
    Settings::set('inquiry.imap_user', 'anfrage@weitblick.test');
    Mailer::$sent = [];
    I::reply($id, "Guten Tag,\n\ngerne!", $uid);
    $m = Mailer::$sent[0];
    eq('eva@neu.at', $m['to']);
    eq('Re: Angebot bitte [' . I::find($id)['number'] . ']', $m['subject']);
    eq('anfrage@weitblick.test', $m['headers']['Reply-To'], 'Antwort des Kunden landet im Anfragen-Postfach');
    ok(str_contains($m['body'], 'gerne!'));
    $i = I::find($id);
    eq('waiting', $i['status']);
    ok($i['answered_at'] !== null);
    eq(['assign', 'note', 'reply'], array_column(I::events($id), 'type'));
    $cid = I::createCustomer($id, $uid);
    $c = Db::one('SELECT * FROM customers WHERE id = ?', [$cid]);
    eq('Neu GmbH', $c['name']);
    eq('Eva Neu', $c['contact_person']);
    eq($cid, (int) I::find($id)['customer_id']);
    try {
        I::setStatus($id, 'erfunden', $uid);
        ok(false);
    } catch (InquiryException) {
    }
    Settings::set('inquiry.confirm', '1');
    Settings::set('inquiry.imap_enabled', '0');
});

test('Postfach-Abruf: neue Anfrage, Doppelte, Antwort mit Nummer, eigene Mails', function () {
    Mailer::$sent = [];
    eq('new', MailboxFetcher::import(rawMail('Karl Kunde <karl@kunde.at>', 'Frage zu LogiGPro', "Hallo,\nwas kostet das?", 'm1@kunde.at')));
    $id = (int) Db::value("SELECT id FROM inquiries WHERE message_id = 'm1@kunde.at'");
    $i = I::find($id);
    eq('email', $i['source']);
    eq('karl@kunde.at', $i['email']);
    eq('Frage zu LogiGPro', $i['subject']);
    eq('2026-11-24 08:15:00', $i['received_at']);
    eq('skipped', MailboxFetcher::import(rawMail('Karl Kunde <karl@kunde.at>', 'Frage zu LogiGPro', 'x', 'm1@kunde.at')), 'doppelt');
    I::setStatus($id, 'waiting', null);
    eq('appended', MailboxFetcher::import(rawMail('karl@kunde.at', 'AW: Re: Frage zu LogiGPro [' . $i['number'] . ']', 'Passt, bitte Angebot.', 'm2@kunde.at')));
    eq('new', I::find($id)['status'], 'Antwort holt die Anfrage wieder nach oben');
    eq('Passt, bitte Angebot.', end(I::events($id))['body']);
    eq('skipped', MailboxFetcher::import(rawMail('a@weitblick.test', 'Neue Anfrage', 'x', 'm3@x', "X-Weitblick-Admincenter: 1.2.0\r\n")));
    $before = count(Mailer::$sent);
    eq('new', MailboxFetcher::import(rawMail('auto@kunde.at', 'Abwesend', 'Bin weg', 'm4@kunde.at', "Auto-Submitted: auto-replied\r\n")));
    eq($before + 2, count(Mailer::$sent), 'Abwesenheitsnotiz: Team ja, keine Bestätigung zurück');
});

test('Postfach-Abruf über IMAP mit Zeitsperre', function () {
    Settings::set('inquiry.imap_enabled', '1');
    Settings::set('inquiry.imap_host', 'imap.weitblick.test');
    Settings::set('inquiry.imap_user', 'anfrage@weitblick.test');
    Settings::set('inquiry.imap_pass', Secret::encrypt('pw'));
    Settings::set('inquiry.last_fetch', '0');
    $mail = rawMail('Lena <lena@firma.at>', 'Schulung', 'Termin?', 'imap1@firma.at');
    MailboxFetcher::$connector = fn () => fakeImap([
        "A001 OK\r\n", "A002 OK\r\n", "* SEARCH 7\r\nA003 OK\r\n",
        "* 1 FETCH (UID 7 BODY[] {" . strlen($mail) . "}\r\n$mail)\r\nA004 OK\r\n", "A005 OK\r\n", "A006 OK\r\n",
    ]);
    $r = MailboxFetcher::runIfDue();
    eq(['new' => 1, 'appended' => 0, 'skipped' => 0, 'error' => ''], $r);
    eq(null, MailboxFetcher::runIfDue(), 'innerhalb von 5 Minuten kein zweiter Abruf');
    MailboxFetcher::$connector = fn () => fakeImap(["A001 NO falsch\r\n"]);
    $r = MailboxFetcher::run();
    ok(str_contains($r['error'], 'Anmeldung'), $r['error']);
    MailboxFetcher::$connector = null;
    Settings::set('inquiry.imap_enabled', '0');
});

echo "Kalender\n";

function ics(string $events): string
{
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\n" . $events . "END:VCALENDAR\r\n";
}
function vie(string $s): DateTimeImmutable
{
    return new DateTimeImmutable($s, new DateTimeZone('Europe/Vienna'));
}
/** @param list<array<string, mixed>> $evs @return list<string> */
function starts(array $evs): array
{
    return array_map(static fn ($e) => $e['start']->setTimezone(new DateTimeZone('Europe/Vienna'))->format('Y-m-d H:i'), $evs);
}

test('ICS aus Outlook: Windows-Zeitzone, Serie mit Ausnahme und verschobenem Termin, ganztägig, abgesagt', function () {
    $ics = ics(
        "BEGIN:VTIMEZONE\r\nTZID:W. Europe Standard Time\r\nBEGIN:STANDARD\r\nDTSTART:16010101T030000\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
        . "BEGIN:VEVENT\r\nUID:serie-1\r\nSUMMARY:Jour fixe\\, Team\r\nLOCATION:Büro Attersee\r\nDESCRIPTION:Zeile 1\\nZeile 2\r\n"
        . "DTSTART;TZID=W. Europe Standard Time:20261207T090000\r\nDTEND;TZID=W. Europe Standard Time:20261207T100000\r\n"
        . "RRULE:FREQ=WEEKLY;BYDAY=MO,WE;COUNT=5\r\nEXDATE;TZID=W. Europe Standard Time:20261209T090000\r\n"
        . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Erinnerung\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:serie-1\r\nRECURRENCE-ID;TZID=W. Europe Standard Time:20261214T090000\r\nSUMMARY:Jour fixe (verschoben)\r\n"
        . "DTSTART;TZID=W. Europe Standard Time:20261214T140000\r\nDTEND;TZID=W. Europe Standard Time:20261214T150000\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:urlaub\r\nSUMMARY:Messe Wels\r\nDTSTART;VALUE=DATE:20261210\r\nDTEND;VALUE=DATE:20261212\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:abgesagt\r\nSUMMARY:Fällt aus\r\nSTATUS:CANCELLED\r\nDTSTART:20261208T080000Z\r\nDTEND:20261208T090000Z\r\nEND:VEVENT\r\n"
    );
    $evs = (new IcsParser(new DateTimeZone('Europe/Vienna')))->events($ics, vie('2026-12-01'), vie('2027-01-01'));
    eq(['2026-12-07 09:00', '2026-12-10 00:00', '2026-12-14 14:00', '2026-12-16 09:00', '2026-12-21 09:00'], starts($evs));
    eq('Jour fixe, Team', $evs[0]['title']);
    eq("Zeile 1\nZeile 2", $evs[0]['description'], 'Beschreibung nicht von VALARM überschrieben');
    eq('Büro Attersee', $evs[0]['location']);
    eq('2026-12-07 08:00:00', $evs[0]['start']->format('Y-m-d H:i:s'), 'UTC');
    eq('Jour fixe (verschoben)', $evs[2]['title']);
    ok($evs[1]['all_day']);
    eq('2026-12-11 23:00', $evs[1]['end']->format('Y-m-d H:i'), 'Ende ganztägig exklusiv (12.12. 00:00 Wien)');
});

test('ICS aus Google: UTC, Sommerzeit, monatlich 2. Dienstag, letzter Freitag, täglich bis, gefaltete Zeile', function () {
    $ics = ics(
        "BEGIN:VEVENT\r\nUID:w\r\nSUMMARY:Wöchentlich 10 Uhr\r\nDTSTART;TZID=Europe/Vienna:20270315T100000\r\nDTEND;TZID=Europe/Vienna:20270315T103000\r\nRRULE:FREQ=WEEKLY;UNTIL=20270405T080000Z\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:m\r\nSUMMARY:Monatsrunde mit einem sehr langen Titel, der über mehrere Zeilen gefa\r\n ltet wurde\r\nDTSTART:20270112T130000Z\r\nDTEND:20270112T140000Z\r\nRRULE:FREQ=MONTHLY;BYDAY=2TU;COUNT=3\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:l\r\nSUMMARY:Abschluss\r\nDTSTART;TZID=Europe/Vienna:20270129T150000\r\nDURATION:PT2H\r\nRRULE:FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1;COUNT=2\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:d\r\nSUMMARY:Täglich\r\nDTSTART;TZID=Europe/Vienna:20270301T070000\r\nDTEND;TZID=Europe/Vienna:20270301T071500\r\nRRULE:FREQ=DAILY;INTERVAL=2;UNTIL=20270305\r\nEND:VEVENT\r\n"
    );
    $evs = (new IcsParser(new DateTimeZone('Europe/Vienna')))->events($ics, vie('2027-01-01'), vie('2027-05-01'));
    $by = [];
    foreach ($evs as $e) {
        $by[$e['uid']][] = $e;
    }
    eq(['2027-03-15 10:00', '2027-03-22 10:00', '2027-03-29 10:00', '2027-04-05 10:00'], starts($by['w']), 'Ortszeit bleibt über die Sommerzeit');
    eq('09:00', $by['w'][0]['start']->format('H:i'));
    eq('08:00', $by['w'][2]['start']->format('H:i'), 'UTC nach Umstellung');
    eq(['2027-01-12 14:00', '2027-02-09 14:00', '2027-03-09 14:00'], starts($by['m']));
    eq('Monatsrunde mit einem sehr langen Titel, der über mehrere Zeilen gefaltet wurde', $by['m'][0]['title']);
    eq(['2027-01-29 15:00', '2027-02-26 15:00'], starts($by['l']), 'letzter Werktag im Monat');
    eq('17:00', $by['l'][0]['end']->setTimezone(new DateTimeZone('Europe/Vienna'))->format('H:i'), 'DURATION');
    eq(['2027-03-01 07:00', '2027-03-03 07:00', '2027-03-05 07:00'], starts($by['d']));
});

test('Lange Serie seit Jahren: Termine im Zeitraum werden trotzdem gefunden', function () {
    $ics = ics("BEGIN:VEVENT\r\nUID:alt\r\nSUMMARY:Täglich seit 2012\r\nDTSTART:20120101T080000Z\r\nDTEND:20120101T081500Z\r\nRRULE:FREQ=DAILY\r\nEND:VEVENT\r\n");
    $evs = (new IcsParser(new DateTimeZone('Europe/Vienna')))->events($ics, vie('2026-12-01'), vie('2026-12-04'));
    eq(3, count($evs));
});

test('Eigener Termin: Prüfung, ganztägig mehrtägig, Ansicht nach Tagen', function () {
    foreach ([[['date' => '2026-12-01'], 'Titel'], [['title' => 'x', 'date' => 'morgen'], 'Datum'], [['title' => 'x', 'date' => '2026-12-01', 'start' => '10:00', 'end' => '09:00'], 'nach dem Beginn'], [['title' => 'x', 'date' => '2026-12-01', 'start' => '25:00'], 'Uhrzeiten']] as [$in, $msg]) {
        try {
            Cal::save(null, $in, null);
            ok(false, 'Fehler erwartet: ' . $msg);
        } catch (CalendarException $e) {
            ok(str_contains($e->getMessage(), $msg), $e->getMessage());
        }
    }
    $inq = I::create(['name' => 'Termin Test', 'email' => 'termin@test.at', 'message' => 'Bitte um Termin'], 'manual');
    $id = Cal::save(null, ['title' => 'Vorführung', 'date' => '2026-12-03', 'start' => '9:30', 'end' => '11:00', 'location' => 'Teams', 'inquiry_id' => $inq], null);
    $e = Cal::find($id);
    eq('2026-12-03 08:30:00', $e['starts_at']);
    eq('2026-12-03 10:00:00', $e['ends_at']);
    eq(1, count(Cal::forInquiry($inq)));
    $multi = Cal::save(null, ['title' => 'Urlaub', 'date' => '2026-12-04', 'all_day' => 1, 'end_date' => '2026-12-06'], null);
    eq('2026-12-03 23:00:00', Cal::find($multi)['starts_at']);
    eq('2026-12-06 23:00:00', Cal::find($multi)['ends_at']);
    $from = vie('2026-11-30');
    $days = Admincenter\Modules\Calendar\CalendarModule::byDay(Cal::between($from, $from->modify('+7 days')), $from, $from->modify('+7 days'));
    eq(['Vorführung'], array_column($days['2026-12-03'], 'title'));
    eq('09:30', $days['2026-12-03'][0]['time']);
    foreach (['2026-12-04', '2026-12-05', '2026-12-06'] as $d) {
        eq(['Urlaub'], array_column($days[$d], 'title'), $d);
    }
    eq([], $days['2026-12-07'] ?? [], 'Ende exklusiv');
});

test('Outlook/Google-Abo: Abgleich ersetzt Termine, Fehler wird vermerkt, Adresse verschlüsselt', function () {
    $d = (new DateTimeImmutable('+3 days', new DateTimeZone('Europe/Vienna')))->format('Ymd');
    Cal::$fetcher = fn (string $url) => ics("BEGIN:VEVENT\r\nUID:a\r\nSUMMARY:Outlook-Termin\r\nDTSTART;TZID=Europe/Vienna:{$d}T100000\r\nDTEND;TZID=Europe/Vienna:{$d}T110000\r\nEND:VEVENT\r\n");
    $fid = Cal::addFeed('Andreas Outlook', 'webcal://outlook.office365.com/owa/calendar/abc/reachcalendar.ics', 'outlook', '#AA3300');
    $f = Cal::feed($fid);
    ok(!str_contains((string) $f['url_enc'], 'outlook.office365'), 'Adresse verschlüsselt');
    eq('https://outlook.office365.com/owa/calendar/abc/reachcalendar.ics', Secret::decrypt((string) $f['url_enc']), 'webcal → https');
    eq(1, Cal::sync($fid));
    eq(1, Cal::sync($fid), 'erneuter Abgleich verdoppelt nicht');
    eq(1, (int) Db::value('SELECT COUNT(*) FROM calendar_events WHERE feed_id = ?', [$fid]));
    $ev = Db::one('SELECT * FROM calendar_events WHERE feed_id = ?', [$fid]);
    try {
        Cal::delete((int) $ev['id']);
        ok(false);
    } catch (CalendarException $e) {
        ok(str_contains($e->getMessage(), 'Outlook oder Google'));
    }
    Cal::$fetcher = fn (string $url) => '<html>Anmeldung erforderlich</html>';
    try {
        Cal::sync($fid);
        ok(false);
    } catch (CalendarException $e) {
        ok(str_contains($e->getMessage(), 'kein Kalender'));
    }
    ok(Cal::feed($fid)['last_error'] !== null);
    eq(1, (int) Db::value('SELECT COUNT(*) FROM calendar_events WHERE feed_id = ?', [$fid]), 'alte Termine bleiben bei Fehler');
    Cal::toggleFeed($fid);
    $n = vie('today');
    eq([], array_values(array_filter(Cal::between($n, $n->modify('+7 days')), fn ($e) => $e['feed_id'] !== null)), 'ausgeblendet');
    Cal::deleteFeed($fid);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM calendar_events WHERE feed_id = ?', [$fid]));
    try {
        Cal::addFeed('x', 'file:///etc/passwd', 'ics', '#000000');
        ok(false);
    } catch (CalendarException) {
    }
    Cal::$fetcher = null;
});

test('Export als Kalender-Abo (ICS) für Outlook und Google', function () {
    Cal::save(null, ['title' => 'Besprechung; Angebot, ELINA – sehr langer Titel damit die Zeile gefaltet werden muss ÄÖÜ', 'date' => date('Y-m-d', strtotime('+5 days')), 'start' => '14:00', 'end' => '15:00', 'description' => "Punkt 1\nPunkt 2"], null);
    $ics = Cal::exportIcs();
    ok(str_starts_with($ics, "BEGIN:VCALENDAR\r\n"));
    foreach (explode("\r\n", $ics) as $line) {
        ok(strlen($line) <= 76, 'Zeile zu lang: ' . $line);
    }
    ok(str_contains($ics, 'DESCRIPTION:Punkt 1\\nPunkt 2'));
    $evs = (new IcsParser(new DateTimeZone('Europe/Vienna')))->events($ics, vie('today'), vie('today')->modify('+30 days'));
    $titles = array_column($evs, 'title');
    ok(in_array('Besprechung; Angebot, ELINA – sehr langer Titel damit die Zeile gefaltet werden muss ÄÖÜ', $titles, true), 'Rundreise');
});

echo "Angebote und Aufträge\n";

test('Zahlen und Beträge: deutsche Eingabe, Rundung, Steuer je Satz, Rabatt', function () {
    eq(1234.5, Sales::number('1.234,50'));
    eq(1234.5, Sales::number('1234.5'));
    eq(12.0, Sales::number('€ 12'));
    eq('€ 1.234,50', Sales::money(1234.5));
    eq('2,5', Sales::qty('2.50'));
    eq('12', Sales::qty('12.00'));
    $c = Sales::calculate([
        ['description' => 'SafetyHub Lizenz', 'quantity' => '12', 'unit' => 'Lizenz', 'unit_price' => '199,00', 'discount_pct' => '10', 'tax_rate' => '20'],
        ['description' => 'Schulung', 'quantity' => '1,5', 'unit' => 'Tag', 'unit_price' => '890', 'discount_pct' => '', 'tax_rate' => '20'],
        ['description' => 'Fachbuch', 'quantity' => '2', 'unit_price' => '24,90', 'tax_rate' => '10'],
        ['description' => '', 'unit_price' => ''],
    ], false);
    eq(3, count($c['items']), 'leere Zeile fällt weg');
    eq(2149.2, $c['items'][0]['line_net']);
    eq(1335.0, $c['items'][1]['line_net']);
    eq(3534.0, $c['net']);
    eq(['10.00' => ['net' => 49.8, 'tax' => 4.98], '20.00' => ['net' => 3484.2, 'tax' => 696.84]], $c['taxes']);
    eq(701.82, $c['tax']);
    eq(4235.82, $c['gross']);
    $k = Sales::calculate([['description' => 'X', 'quantity' => '1', 'unit_price' => '100', 'tax_rate' => '20']], true);
    eq(0.0, $k['tax'], 'Kleinunternehmer');
    try {
        Sales::calculate([['description' => '', 'quantity' => '1', 'unit_price' => '50']], false);
        ok(false);
    } catch (SalesException $e) {
        ok(str_contains($e->getMessage(), 'Beschreibung'));
    }
});

test('PDF-Schreiber: gültiges PDF, Umlaute und €, Umbruch, mehrere Seiten', function () {
    $pdf = new PdfDocument('Test');
    $pdf->addPage();
    $pdf->text(50, 50, 'Grüße – 1.234,50 € (Prüfung)', 10);
    $max = $pdf->width('Satz zum Umbrechen', 10) + 1;
    $lines = $pdf->wrap('Ein recht langer Satz zum Umbrechen', $max, 10);
    ok(count($lines) >= 2, 'Text wird umgebrochen');
    foreach ($lines as $l) {
        ok($pdf->width($l, 10) <= $max, 'Zeile passt: ' . $l);
    }
    eq('Ein recht langer Satz zum Umbrechen', implode(' ', $lines));
    ok($pdf->width('WWW', 10, true) > $pdf->width('iii', 10, true));
    $pdf->addPage();
    $pdf->text(50, 50, 'Seite 2', 10);
    $out = $pdf->output();
    ok(str_starts_with($out, '%PDF-1.4'));
    ok(str_ends_with($out, "%%EOF\n"));
    ok(str_contains($out, '/Count 2'));
    preg_match('/startxref\n(\d+)/', $out, $m);
    eq('xref', substr($out, (int) $m[1], 4), 'xref-Offset stimmt');
    $first = (string) gzuncompress((string) substr($out, strpos($out, "stream\n", strpos($out, '8 0 obj')) + 7, (int) preg_replace('/.*\/Length (\d+).*/s', '$1', substr($out, strpos($out, '8 0 obj'), 80))));
    ok(str_contains($first, "Gr\xFC\xDFe \x96 1.234,50 \x80 \\(Pr\xFCfung\\)"), 'WinAnsi und Klammern maskiert');
});

test('Angebot aus Anfrage: Nummer, Positionen, PDF, Versand mit Anhang und Link', function () {
    Mailer::$sent = [];
    Settings::set('company.name', 'WEITBLICK');
    Settings::set('company.address', "Seestraße 1\n4864 Attersee");
    Settings::set('company.uid', 'ATU12345678');
    Settings::set('company.iban', 'AT00 1234 5678 9012 3456');
    $inq = I::create(['name' => 'Anna Muster', 'company' => 'Musterfirma GmbH', 'email' => 'anna@muster.at', 'message' => 'Angebot SafetyHub bitte'], 'manual');
    Mailer::$sent = [];
    $rows = [];
    for ($n = 1; $n <= 30; $n++) {
        $rows[] = ['description' => "Position $n mit einer etwas längeren Beschreibung, die im PDF umgebrochen werden muss – inkl. Umlauten äöü", 'quantity' => '1', 'unit' => 'Stk.', 'unit_price' => '10', 'tax_rate' => '20'];
    }
    $id = Sales::saveQuote(null, ['title' => 'SafetyHub für 12 Mitarbeiter', 'recipient' => "Musterfirma GmbH\nz. H. Anna Muster\nHauptplatz 1\n4020 Linz", 'email' => 'anna@muster.at', 'inquiry_id' => $inq, 'quote_date' => '2026-11-24', 'valid_until' => date('Y-m-d', strtotime('+30 days'))], $rows, null);
    $q = Sales::quote($id);
    eq(sprintf('AN-%s-0001', date('Y')), $q['number']);
    eq('draft', $q['status']);
    eq('300.00', $q['net_total']);
    eq('360.00', $q['gross_total']);
    $id2 = Sales::saveQuote(null, ['title' => 'Zweites', 'recipient' => 'X'], [['description' => 'A', 'quantity' => '1', 'unit_price' => '1']], null);
    eq(sprintf('AN-%s-0002', date('Y')), Sales::quote($id2)['number'], 'fortlaufend');
    $pdf = QuotePdf::render($id);
    ok(str_starts_with($pdf, '%PDF'));
    ok(preg_match('/\/Count (\d+)/', $pdf, $m) === 1 && (int) $m[1] >= 2, 'mehrseitig');
    $_SERVER['HTTP_HOST'] = 'admin.weitblick.test';
    Sales::send($id, 'anna@muster.at', null);
    $m = Mailer::$sent[0];
    eq('anna@muster.at', $m['to']);
    eq('Ihr Angebot ' . $q['number'] . ': SafetyHub für 12 Mitarbeiter', $m['subject']);
    eq($q['number'] . '.pdf', $m['attachments'][0]['name']);
    ok(str_starts_with($m['attachments'][0]['data'], '%PDF'));
    ok(str_contains($m['headers']['Content-Type'], 'multipart/mixed'));
    ok(str_contains((string) $m['html'], $q['public_token']), 'Link zum Online-Angebot');
    eq('sent', Sales::quote($id)['status']);
    eq('waiting', I::find($inq)['status'], 'Anfrage wartet auf Kunden');
    ok(str_contains((string) end(I::events($inq))['body'], $q['number']), 'Notiz in der Anfrage');
});

test('Online annehmen: Auftrag entsteht, Team wird benachrichtigt, kein zweites Mal', function () {
    Mailer::$sent = [];
    $q = Sales::quoteByToken((string) Db::value("SELECT public_token FROM quotes WHERE status = 'sent' LIMIT 1"));
    ok($q !== null);
    eq(null, Sales::quoteByToken('kaputt'));
    eq(null, Sales::quoteByToken(str_repeat('0', 48)));
    $orderId = Sales::decide((int) $q['id'], true, 'Anna Muster: Start im Jänner', null, true);
    $o = Sales::order((int) $orderId);
    eq(sprintf('AU-%s-0001', date('Y')), $o['number']);
    eq('open', $o['status']);
    eq('360.00', $o['gross_total']);
    eq((int) $q['id'], (int) $o['quote_id']);
    eq('accepted', Sales::quote((int) $q['id'])['status']);
    eq('done', I::find((int) $q['inquiry_id'])['status']);
    ok(count(Mailer::$sent) >= 1 && str_contains(Mailer::$sent[0]['subject'], 'angenommen'), 'Team informiert');
    try {
        Sales::decide((int) $q['id'], true, '', null, true);
        ok(false);
    } catch (SalesException $e) {
        ok(str_contains($e->getMessage(), 'bereits entschieden'));
    }
    try {
        Sales::saveQuote((int) $q['id'], ['title' => 'x', 'recipient' => 'y'], [['description' => 'a', 'unit_price' => '1']], null);
        ok(false);
    } catch (SalesException $e) {
        ok(str_contains($e->getMessage(), 'nicht mehr geändert'));
    }
    eq((int) $orderId, Sales::createOrderFromQuote((int) $q['id'], null), 'kein doppelter Auftrag');
    $copy = Sales::copyQuote((int) $q['id'], null);
    eq('draft', Sales::quote($copy)['status']);
    eq(30, count(Sales::items($copy)));
});

test('Abgelaufenes oder nicht gesendetes Angebot kann online nicht angenommen werden; Auftrag bearbeiten', function () {
    $id = Sales::saveQuote(null, ['title' => 'Alt', 'recipient' => 'Firma', 'quote_date' => '2026-01-01', 'valid_until' => '2026-01-31'], [['description' => 'A', 'quantity' => '1', 'unit_price' => '100']], null);
    try {
        Sales::decide($id, true, 'x', null, true);
        ok(false, 'Entwurf');
    } catch (SalesException) {
    }
    Db::run("UPDATE quotes SET status = 'sent' WHERE id = ?", [$id]);
    ok(Sales::expired(Sales::quote($id)));
    try {
        Sales::decide($id, true, 'x', null, true);
        ok(false, 'abgelaufen');
    } catch (SalesException $e) {
        ok(str_contains($e->getMessage(), 'nicht mehr angenommen'));
    }
    Sales::decide($id, false, 'zu teuer', null);
    eq('declined', Sales::quote($id)['status']);
    $oid = Sales::saveOrder(null, ['title' => 'Wartung 2027', 'net_total' => '1.000,00', 'due_date' => '2027-01-15'], null);
    $o = Sales::order($oid);
    eq('1000.00', $o['net_total']);
    eq('1200.00', $o['gross_total'], 'brutto aus Steuersatz');
    Sales::saveOrder($oid, ['title' => 'Wartung 2027', 'status' => 'done', 'net_total' => '1000', 'gross_total' => '1200'], null);
    ok(Sales::order($oid)['done_at'] !== null);
});

test('Kleinunternehmer: keine Umsatzsteuer, Hinweis im PDF', function () {
    Settings::set('company.small_business', '1');
    $id = Sales::saveQuote(null, ['title' => 'Klein', 'recipient' => 'Firma'], [['description' => 'Beratung', 'quantity' => '2', 'unit' => 'Std.', 'unit_price' => '80', 'tax_rate' => '20']], null);
    $q = Sales::quote($id);
    eq('160.00', $q['gross_total']);
    eq('1', (string) $q['small_business']);
    $pdf = QuotePdf::render($id);
    $text = '';
    preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $mm);
    foreach ($mm[1] as $st) {
        $d = @gzuncompress($st);
        if ($d !== false) {
            $text .= $d;
        }
    }
    ok(str_contains($text, 'Kleinunternehmer'), 'Hinweis im PDF');
    Settings::set('company.small_business', '0');
    eq(20.0, Company::taxRate());
});

test('Preisliste: Staffelpreise je Edition und Abrechnung, Einrichtungsgebühr', function () {
    $pid = product('SAFETYHUB');
    PriceList::save($pid, [
        ['edition' => 'STANDARD', 'billing' => 'year', 'min_seats' => '1', 'unit_price' => '99'],
        ['edition' => 'STANDARD', 'billing' => 'year', 'min_seats' => '10', 'unit_price' => '79,50'],
        ['edition' => 'STANDARD', 'billing' => 'year', 'min_seats' => '5', 'unit_price' => '89'],
        ['edition' => 'BUSINESS', 'billing' => 'month', 'min_seats' => '1', 'unit_price' => '12'],
        ['edition' => 'STANDARD', 'billing' => 'year', 'min_seats' => '', 'unit_price' => ''],
    ], '290');
    eq(99.0, PriceList::price($pid, 'STANDARD', 1));
    eq(99.0, PriceList::price($pid, 'STANDARD', 4));
    eq(89.0, PriceList::price($pid, 'STANDARD', 5));
    eq(79.5, PriceList::price($pid, 'STANDARD', 12));
    eq(null, PriceList::price($pid, 'BUSINESS', 3));
    eq(12.0, PriceList::price($pid, 'business', 3, 'month'));
    eq([1, 5, 10, 1], array_map(static fn ($r) => (int) $r['min_seats'], PriceList::tiers($pid)));
    eq('ab € 12,00 / Lizenz/Monat', PriceList::summary($pid));
    $opts = array_values(array_filter(PriceList::options(), static fn ($o) => $o['product_id'] === $pid));
    eq(2, count($opts));
    eq('SafetyHub Standard – Jahreslizenz', $opts[0]['name']);
    eq('Lizenz/Jahr', $opts[0]['unit']);
    eq(290.0, $opts[0]['setup_fee']);
    eq(79.5, PriceList::fromTiers($opts[0]['tiers'], 25));
    eq(null, PriceList::fromTiers([], 1));
    // Fehler: doppelte Staffel, fehlender Einstiegspreis, unbekannte Edition; alte Liste bleibt
    foreach ([
        [['edition' => 'STANDARD', 'billing' => 'year', 'min_seats' => '1', 'unit_price' => '1'], ['edition' => 'STANDARD', 'billing' => 'year', 'min_seats' => '1', 'unit_price' => '2']],
        [['edition' => 'STANDARD', 'billing' => 'year', 'min_seats' => '5', 'unit_price' => '1']],
        [['edition' => 'INTERN', 'billing' => 'year', 'min_seats' => '1', 'unit_price' => '1']],
    ] as $bad) {
        $thrown = false;
        try {
            PriceList::save($pid, $bad, '');
        } catch (SalesException) {
            $thrown = true;
        }
        ok($thrown, 'ungültige Preisliste abgelehnt');
    }
    eq(4, count(PriceList::tiers($pid)));
    // leeren
    PriceList::save($pid, [], '');
    eq([], PriceList::tiers($pid));
    eq(null, Db::value('SELECT setup_fee FROM products WHERE id = ?', [$pid]));
});

echo "JARVIS\n";

function jthrows(callable $fn, string $contains): void
{
    try {
        $fn();
    } catch (JarvisException $e) {
        if (!str_contains($e->getMessage(), $contains)) {
            throw new RuntimeException("Falsche Meldung: {$e->getMessage()}");
        }
        return;
    }
    throw new RuntimeException('JarvisException erwartet');
}

test('Schlüssel: nur Hash gespeichert, prüfen, widerrufen', function () {
    ok(!Jarvis::checkToken('jv_irgendwas'), 'ohne Schlüssel kein Zugriff');
    $t = Jarvis::newToken();
    ok(str_starts_with($t, 'jv_') && strlen($t) === 51);
    ok(!str_contains((string) Db::value("SELECT GROUP_CONCAT(value) FROM settings WHERE name LIKE 'jarvis.%'"), $t), 'Klartext nicht gespeichert');
    ok(Jarvis::checkToken($t));
    ok(Settings::get('jarvis.last_access') !== '', 'letzter Zugriff gemerkt');
    ok(!Jarvis::checkToken($t . 'x'));
    ok(!Jarvis::checkToken(''));
    $t2 = Jarvis::newToken();
    ok(!Jarvis::checkToken($t), 'alter Schlüssel ungültig');
    ok(Jarvis::checkToken($t2));
    Jarvis::revokeToken();
    ok(!Jarvis::checkToken($t2), 'widerrufen');
});

test('Vorschläge: prüfen, Wiederholschutz, übernehmen ohne zu senden, verwerfen', function () {
    Mailer::$sent = [];
    $iid = I::create(['name' => 'Eva Jarvis', 'email' => 'eva@jarvis-test.at', 'company' => 'Testbau', 'message' => 'Was kostet SafetyHub für 8 Personen?', 'subject' => 'Preis SafetyHub'], 'manual');
    $cid = customer('Jarvis Kunde GmbH');
    jthrows(fn () => Jarvis::suggest(['kind' => 'mail', 'title' => 'x', 'body' => 'y']), 'kind');
    jthrows(fn () => Jarvis::suggest(['kind' => 'reply', 'title' => 'x', 'body' => 'y']), 'Anfrage');
    jthrows(fn () => Jarvis::suggest(['kind' => 'note', 'title' => 'x', 'body' => 'y']), 'Anfrage oder einen Kunden');
    jthrows(fn () => Jarvis::suggest(['kind' => 'note', 'title' => '', 'body' => 'y', 'customer_id' => $cid]), 'title');
    jthrows(fn () => Jarvis::suggest(['kind' => 'note', 'title' => 'x', 'body' => 'y', 'customer_id' => 999999]), 'Kunde nicht gefunden');
    jthrows(fn () => Jarvis::suggest(['kind' => 'note', 'title' => 'x', 'body' => 'y', 'customer_id' => $cid, 'sources' => [['title' => 'böse', 'url' => 'javascript:alert(1)']]]), 'http');
    jthrows(fn () => Jarvis::suggest(['kind' => 'note', 'title' => 'x', 'body' => 'y', 'customer_id' => $cid, 'ref' => 'mit leerzeichen']), 'ref');

    $r = Jarvis::suggest(['kind' => 'reply', 'title' => 'Antwort zu Preis SafetyHub', 'body' => "Guten Tag Frau Jarvis,\n\nfür 8 Personen …", 'inquiry_id' => $iid, 'ref' => 'mail-123', 'sources' => [['title' => 'Preisliste', 'url' => 'https://weitblick.at/preise']]]);
    ok($r['created']);
    $again = Jarvis::suggest(['kind' => 'reply', 'title' => 'nochmal', 'body' => 'anders', 'inquiry_id' => $iid, 'ref' => 'mail-123']);
    eq(['id' => $r['id'], 'created' => false], $again, 'gleiche ref legt nichts neu an');
    $s = Jarvis::suggestion($r['id']);
    eq('open', $s['status']);
    eq([['title' => 'Preisliste', 'url' => 'https://weitblick.at/preise']], $s['sources']);
    eq(1, count(Jarvis::suggestions('open')));

    $sentBefore = count(Mailer::$sent);
    $path = Jarvis::accept($r['id'], null);
    eq('/anfragen/' . $iid . '?vorschlag=' . $r['id'], $path);
    eq($sentBefore, count(Mailer::$sent), 'Übernehmen sendet nichts');
    eq("Guten Tag Frau Jarvis,\n\nfür 8 Personen …", Jarvis::replyDraft($r['id'], $iid));
    eq(null, Jarvis::replyDraft($r['id'], $iid + 1), 'Entwurf nur bei seiner Anfrage');
    eq('accepted', Jarvis::suggestion($r['id'])['status']);
    jthrows(fn () => Jarvis::accept($r['id'], null), 'schon entschieden');

    // Notiz bei Anfrage und bei Kunde
    $n1 = Jarvis::suggest(['kind' => 'note', 'title' => 'Hinweis', 'body' => 'Kunde hatte 2025 schon ELINA.', 'inquiry_id' => $iid]);
    eq('/anfragen/' . $iid, Jarvis::accept($n1['id'], null));
    ok(in_array(true, array_map(static fn ($e) => str_contains((string) ($e['text'] ?? $e['body'] ?? ''), 'Kunde hatte 2025 schon ELINA.'), I::events($iid)), true), 'Notiz im Verlauf der Anfrage');
    $n2 = Jarvis::suggest(['kind' => 'note', 'title' => 'Ansprechperson', 'body' => 'Neu: Frau Berger', 'customer_id' => $cid]);
    eq('/kunden/' . $cid, Jarvis::accept($n2['id'], null));
    ok(str_contains((string) Db::value('SELECT notes FROM customers WHERE id = ?', [$cid]), 'JARVIS: Ansprechperson'));
    $n3 = Jarvis::suggest(['kind' => 'note', 'title' => 'Unnötig', 'body' => 'x', 'customer_id' => $cid]);
    Jarvis::dismiss($n3['id'], null);
    eq('dismissed', Jarvis::suggestion($n3['id'])['status']);
    eq(0, count(Jarvis::suggestions('open')));
    eq(4, count(Jarvis::suggestions('decided')));
});

test('Suche über Kunden, Anfragen, Angebote, Aufträge und Lizenzen', function () {
    eq([], Jarvis::search('a'), 'mindestens 2 Zeichen');
    $types = array_column(Jarvis::search('Jarvis'), 'type');
    ok(in_array('kunde', $types, true) && in_array('anfrage', $types, true), implode(',', $types));
    eq([], Jarvis::search('%'), 'Platzhalter werden nicht ausgewertet');
    $qid = Sales::saveQuote(null, ['title' => 'Jarvis Testangebot', 'recipient' => 'Testbau'], [['description' => 'X', 'quantity' => '1', 'unit_price' => '10']], null);
    $hit = array_values(array_filter(Jarvis::search(Sales::quote($qid)['number']), static fn ($r) => $r['type'] === 'angebot'));
    eq('/angebote/' . $qid, $hit[0]['path']);
});

test('Briefing aus echten Daten und tägliche E-Mail', function () {
    $now = new DateTimeImmutable('now', Cal::tz());
    $iid = I::create(['name' => 'Alt', 'email' => 'alt@jarvis-test.at', 'message' => 'alt', 'subject' => 'Alte Anfrage'], 'manual');
    Db::run("UPDATE inquiries SET status = 'open', received_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', time() - 5 * 86400), $iid]);
    $qid = Sales::saveQuote(null, ['title' => 'Läuft bald ab', 'recipient' => 'Testbau', 'valid_until' => $now->modify('+3 days')->format('Y-m-d')], [['description' => 'X', 'quantity' => '1', 'unit_price' => '10']], null);
    Db::run("UPDATE quotes SET status = 'sent' WHERE id = ?", [$qid]);
    $oid = Sales::saveOrder(null, ['title' => 'Überfälliger Auftrag', 'due_date' => $now->modify('-2 days')->format('Y-m-d')], null);
    $b = Briefing::build($now);
    $by = [];
    foreach ($b['sections'] as $s) {
        $by[$s['key']] = $s['items'];
    }
    $find = static fn (array $items, string $needle) => array_values(array_filter($items, static fn ($i) => str_contains($i['text'], $needle)));
    $alt = $find($by['anfragen'], 'Alte Anfrage');
    eq(1, count($alt));
    eq('warn', $alt[0]['level']);
    ok(str_contains($alt[0]['detail'], 'seit 5 Tagen offen'), $alt[0]['detail']);
    eq('/angebote/' . $qid, $find($by['angebote'], 'Läuft bald ab')[0]['path']);
    $late = $find($by['auftraege'], 'Überfälliger Auftrag');
    ok(str_contains($late[0]['detail'], 'überfällig'), 'überfällig markiert');
    ok(str_starts_with($b['summary'], 'Heute: '), $b['summary']);
    ok(str_contains($b['summary'], 'überfällig'), $b['summary']);

    // E-Mail: nur wenn eingeschaltet, Adresse gültig, Uhrzeit erreicht und heute noch nicht gesendet
    Mailer::$sent = [];
    $at8 = $now->setTime(8, 0);
    ok(!Jarvis::briefingDue($at8), 'aus');
    Settings::set('jarvis.briefing_enabled', '1');
    Settings::set('jarvis.briefing_email', 'andreas@weitblick.test');
    Settings::set('jarvis.briefing_hour', '7');
    ok(!Jarvis::briefingDue($now->setTime(6, 30)), 'vor 7 Uhr nicht');
    ok(Jarvis::sendBriefingIfDue($at8));
    ok(!Jarvis::sendBriefingIfDue($at8->modify('+2 hours')), 'nur einmal am Tag');
    ok(Jarvis::briefingDue($at8->modify('+1 day')), 'am nächsten Tag wieder');
    eq(1, count(Mailer::$sent));
    $m = Mailer::$sent[0];
    eq('andreas@weitblick.test', $m['to']);
    ok(str_contains($m['subject'], 'Briefing'), $m['subject']);
    ok(str_contains($m['body'], 'Alte Anfrage') && str_contains($m['body'], 'Überfälliger Auftrag'), 'Punkte im Text');
    ok(str_contains((string) $m['html'], '/jarvis'), 'Link ins Admincenter');
    jthrows(fn () => Jarvis::sendBriefing('keine-adresse'), 'E-Mail');
    Settings::set('jarvis.briefing_enabled', '0');
});

echo "\nModule je Lizenzpaket (1.6.0)\n";

test('SafetyHub hat 8 Module, Katalog wird geprüft und normalisiert', function () {
    $cat = ProductModules::forProduct(product('SAFETYHUB'));
    eq(8, count($cat));
    eq('Sicherheit am Bau', $cat['BAU']);
    eq("A-1 = Erstes\nZWEI = ZWEI", ProductModules::normalizeCatalog("# Kommentar\n a-1 = Erstes \n\nzwei"));
    eq([], ProductModules::forProduct(product('ELINA')), 'andere Produkte ohne Module');
});

test('Firmenlizenz: Module und Benutzerzahl stehen in der signierten Bescheinigung', function () use ($kp) {
    $c = customer('Modul GmbH');
    $safety = product('SAFETYHUB');
    $res = L::createPackage($c, $safety, 1, ['firma@modul.at'], 'STANDARD', null, null, 3, '', ['bau', 'ARBEITSMITTEL'], 15);
    $pkg = $res['package_id'];
    $key = $res['keys']['firma@modul.at'];
    $r = L::validate('SAFETYHUB', 'firma@modul.at', $key, 'inst-m');
    eq(true, $r['valid'], $r['reason']);
    $p = Signer::verify($r['token'], $kp['public']);
    eq(['ARBEITSMITTEL', 'BAU'], $p['modules'], 'Reihenfolge wie im Katalog');
    eq(15, $p['max_users']);
    eq(2, $p['v']);
    // Aufstocken ohne neuen Schlüssel
    L::setModules($pkg, ['ARBEITSMITTEL', 'BAU', 'KI'], null);
    $p = Signer::verify(L::validate('SAFETYHUB', 'firma@modul.at', $key, 'inst-m')['token'], $kp['public']);
    eq(['ARBEITSMITTEL', 'BAU', 'KI'], $p['modules']);
    eq(null, $p['max_users']);
    ok(str_contains((string) Db::value("SELECT details FROM audit_log WHERE action = 'lizenzpaket_module' ORDER BY id DESC LIMIT 1"), '+KI'), 'Protokoll');
    throws(fn () => L::setModules($pkg, ['GIBTSNICHT'], null), 'GIBTSNICHT');
    throws(fn () => L::createPackage($c, $safety, 1, [], 'STANDARD', null, null, 3, '', [], 0), 'Benutzerkonten');
    // Produkt ohne Module: kein Feld modules, Version 1 wie bisher
    $e = L::createPackage($c, product('ELINA'), 1, ['elina@modul.at']);
    $pe = Signer::verify(L::validate('ELINA', 'elina@modul.at', $e['keys']['elina@modul.at'], 'inst-e')['token'], $kp['public']);
    ok(!array_key_exists('modules', $pe) && $pe['v'] === 1, 'ELINA unverändert');
});

echo "\nTickets (1.7.0)\n";

function tthrows(callable $fn, string $contains): void
{
    try {
        $fn();
    } catch (TicketException $e) {
        if (!str_contains($e->getMessage(), $contains)) {
            throw new RuntimeException("Falsche Meldung: {$e->getMessage()}");
        }
        return;
    }
    throw new RuntimeException('TicketException erwartet');
}
function sys(string $code): array
{
    return Db::one('SELECT * FROM ticket_systems WHERE code = ?', [$code]);
}

test('Systeme: ELINA, JARVIS, SafetyHub, Website vorhanden; Schlüssel nur als Hash, prüfen, widerrufen, deaktivieren', function () {
    eq(['ELINA', 'JARVIS', 'SAFETYHUB', 'WEBSITE'], array_column(Db::all('SELECT code FROM ticket_systems ORDER BY code'), 'code'));
    $elina = sys('ELINA');
    eq(null, TK::systemByKey('tk_' . str_repeat('0', 48)), 'ohne Schlüssel kein Zugriff');
    $k = TK::newKey((int) $elina['id']);
    ok((bool) preg_match('/^tk_[0-9a-f]{48}$/', $k), $k);
    $row = sys('ELINA');
    ok($row['key_hash'] === hash('sha256', $k) && !str_contains(json_encode($row), $k), 'nur Hash gespeichert');
    ok(str_starts_with((string) $row['key_hint'], 'tk_') && str_contains((string) $row['key_hint'], '…'));
    eq((int) $elina['id'], (int) TK::systemByKey($k)['id']);
    ok(sys('ELINA')['last_used_at'] !== null, 'letzter Zugriff gemerkt');
    eq(null, TK::systemByKey($k . '0'));
    eq(null, TK::systemByKey(strtoupper($k)));
    $k2 = TK::newKey((int) $elina['id']);
    eq(null, TK::systemByKey($k), 'alter Schlüssel ungültig');
    $js = TK::newKey((int) sys('JARVIS')['id']);
    eq('JARVIS', TK::systemByKey($js)['code'], 'jedes System eigener Schlüssel');
    Db::run("UPDATE ticket_systems SET active = 0 WHERE code = 'ELINA'");
    eq(null, TK::systemByKey($k2), 'deaktiviert');
    Db::run("UPDATE ticket_systems SET active = 1 WHERE code = 'ELINA'");
    TK::revokeKey((int) $elina['id']);
    eq(null, TK::systemByKey($k2), 'widerrufen');
});

test('System anlegen und ändern: Kürzel, doppelt, Adressen, Benutzer', function () {
    tthrows(fn () => TK::saveSystem(null, ['code' => 'x', 'name' => 'X']), 'Kürzel');
    tthrows(fn () => TK::saveSystem(null, ['code' => 'elina', 'name' => 'Nochmal']), 'gibt es schon');
    tthrows(fn () => TK::saveSystem(null, ['code' => 'ARIS2', 'name' => '']), 'Namen');
    tthrows(fn () => TK::saveSystem(null, ['code' => 'NEU', 'name' => 'Neu', 'notify_email' => 'a@b.at, kaputt']), 'kaputt');
    tthrows(fn () => TK::saveSystem(null, ['code' => 'NEU', 'name' => 'Neu', 'default_assignee' => '999999']), 'Benutzer');
    $id = TK::saveSystem(null, ['code' => 'mail-bot', 'name' => 'Mail Bot', 'color' => 'rot', 'notify_email' => 'A@B.at; c@d.at', 'active' => '1']);
    $s = TK::system($id);
    eq('MAIL-BOT', $s['code']);
    eq('#0f6cbd', $s['color'], 'ungültige Farbe → Standard');
    eq('a@b.at, c@d.at', $s['notify_email']);
    TK::saveSystem($id, ['code' => 'MAIL-BOT', 'name' => 'Mail-Bot', 'color' => '#AABBCC', 'active' => '0']);
    $s = TK::system($id);
    eq(['Mail-Bot', '#aabbcc', 0, null], [$s['name'], $s['color'], (int) $s['active'], $s['notify_email']]);
});

test('Ticket melden: Nummer, Aliase, Pflichtfelder, kein Duplikat bei gleicher Referenz', function () {
    Mailer::$sent = [];
    $safety = sys('SAFETYHUB');
    tthrows(fn () => TK::create(['description' => 'x'], $safety), 'Titel');
    tthrows(fn () => TK::create(['title' => 'x', 'description' => '  '], $safety), 'Beschreibung');
    tthrows(fn () => TK::create(['title' => 'x', 'description' => 'y', 'priority' => 'sofort'], $safety), 'Priorität');
    tthrows(fn () => TK::create(['title' => 'x', 'description' => 'y', 'type' => 'beschwerde'], $safety), 'Art');
    tthrows(fn () => TK::create(['title' => 'x', 'description' => 'y', 'reporter_email' => 'kein-mail'], $safety), 'E-Mail');

    $r = TK::create(['title' => "Login\tgeht   nicht", 'description' => "Seit dem Update\r\nkein Login.", 'priority' => 'Kritisch', 'type' => 'Störung', 'external_ref' => 'SH-4711',
        'reporter' => ['name' => 'Max Bauer', 'email' => 'MAX@bauhof.test'], 'context' => ['version' => '3.2.0', 'debug' => true, 'nested' => ['a' => 1], 'böse<script>' => 'x', 'leer' => null]], $safety);
    ok($r['created']);
    eq(sprintf('T-%s-%04d', date('Y'), $r['id']), $r['number']);
    $t = TK::find($r['id']);
    eq(['Login geht nicht', "Seit dem Update\nkein Login.", 'urgent', 'incident', 'new', 'max@bauhof.test', 'Max Bauer', 'SafetyHub'],
        [$t['title'], $t['description'], $t['priority'], $t['type'], $t['status'], $t['reporter_email'], $t['reporter_name'], $t['system_name']]);
    eq(['version' => '3.2.0', 'debug' => 'ja', 'nested' => '{"a":1}', 'bösescript' => 'x'], TK::context($t));

    $again = TK::create(['title' => 'anders', 'description' => 'anders', 'external_ref' => 'SH-4711'], $safety);
    eq(['id' => $r['id'], 'number' => $r['number'], 'created' => false], $again, 'gleiche Referenz → selbes Ticket');
    $other = TK::create(['title' => 'Fremd', 'description' => 'gleiche Referenz, anderes System', 'external_ref' => 'SH-4711'], sys('ELINA'));
    ok($other['created'] && $other['id'] !== $r['id'], 'Referenz gilt je System');
    $plain = TK::create(['title' => 'Frage', 'description' => 'Wie geht X?'], null);
    $p = TK::find($plain['id']);
    eq(['normal', 'other', null], [$p['priority'], $p['type'], $p['system_id']]);
});

test('Kunde über E-Mail oder Lizenz erkannt, Produkt und Zuständiger vom System, Team bekommt Mail', function () {
    Mailer::$sent = [];
    $cid = customer('Bauhof Ticketdorf');
    Db::run('UPDATE customers SET email = ? WHERE id = ?', ['chef@ticketdorf.test', $cid]);
    $uid = Db::insert('users', ['email' => 'tina@weitblick.test', 'name' => 'Tina', 'password_hash' => 'x', 'role' => 'staff', 'created_at' => Db::now()]);
    $sid = TK::saveSystem((int) sys('ELINA')['id'], ['code' => 'ELINA', 'name' => 'ELINA', 'color' => '#7a4fb5', 'product_id' => (string) product('ELINA'), 'default_assignee' => (string) $uid, 'notify_email' => 'support@weitblick.test', 'active' => '1', 'jarvis_visible' => '0']);
    $r = TK::create(['title' => 'Export bricht ab', 'description' => 'Zeitüberschreitung', 'reporter_email' => 'chef@ticketdorf.test', 'priority' => 'high', 'context' => ['seite' => '/export']], TK::system($sid));
    $t = TK::find($r['id']);
    eq([$cid, product('ELINA'), $uid], [(int) $t['customer_id'], (int) $t['product_id'], (int) $t['assigned_to']]);
    eq(['support@weitblick.test', 'tina@weitblick.test'], array_column(Mailer::$sent, 'to'), 'Adresse beim System + Standard-Zuständige');
    $m = Mailer::$sent[0];
    ok(str_contains($m['subject'], $r['number']) && str_contains($m['subject'], 'Hoch') && str_contains($m['subject'], 'ELINA'), $m['subject']);
    ok(str_contains($m['body'], 'Zeitüberschreitung') && str_contains($m['body'], 'seite: /export') && str_contains($m['body'], 'Bauhof Ticketdorf'), 'Inhalt');
    ok(str_contains((string) $m['html'], '/tickets/' . $r['id']), 'Link');

    // Lizenznehmer ohne eigenen Kundendatensatz → Kunde des Lizenzpakets
    L::createPackage($cid, product('ELINA'), 1, ['mitarbeiter@ticketdorf.test']);
    $r2 = TK::create(['title' => 'Frage', 'description' => 'x', 'reporter_email' => 'mitarbeiter@ticketdorf.test'], null);
    eq($cid, (int) TK::find($r2['id'])['customer_id'], 'über Lizenz-E-Mail');

    // ohne Adresse beim System: allgemeine Einstellung
    Mailer::$sent = [];
    Settings::set('ticket.notify_email', 'zentrale@weitblick.test');
    TK::create(['title' => 'Web', 'description' => 'x'], sys('WEBSITE'));
    eq(['zentrale@weitblick.test'], array_column(Mailer::$sent, 'to'));
    Settings::set('ticket.notify_email', '');
});

test('Bearbeiten: Status, Priorität, Zuweisung mit Mail, interne Notiz, Antwort, Nachtrag öffnet wieder', function () {
    $safety = sys('SAFETYHUB');
    $andreas = Db::insert('users', ['email' => 'andreas@ticket.test', 'name' => 'Andreas', 'password_hash' => 'x', 'role' => 'admin', 'created_at' => Db::now()]);
    $kollege = Db::insert('users', ['email' => 'kollege@ticket.test', 'name' => 'Kollege', 'password_hash' => 'x', 'role' => 'staff', 'created_at' => Db::now()]);
    $r = TK::create(['title' => 'Druck geht nicht', 'description' => 'PDF leer', 'reporter_email' => 'user@kunde.test', 'reporter_name' => 'Uschi', 'external_ref' => 'SH-1'], $safety);
    $id = $r['id'];

    tthrows(fn () => TK::setStatus($id, 'weg', $andreas), 'Status');
    tthrows(fn () => TK::setPriority($id, 'egal', $andreas), 'Priorität');
    tthrows(fn () => TK::assign($id, 999999, $andreas), 'Benutzer');

    TK::assign($id, $andreas, $andreas);
    eq('open', TK::find($id)['status'], 'selbst übernommen → in Bearbeitung');
    Mailer::$sent = [];
    TK::assign($id, $kollege, $andreas);
    eq(1, count(Mailer::$sent));
    eq('kollege@ticket.test', Mailer::$sent[0]['to']);
    ok(str_contains(Mailer::$sent[0]['body'], 'Andreas hat dir das Ticket'), Mailer::$sent[0]['body']);
    TK::setPriority($id, 'high', $andreas);
    TK::note($id, 'Intern: liegt am Drucker-Treiber', $andreas);
    tthrows(fn () => TK::note($id, ' ', $andreas), 'leer');

    Mailer::$sent = [];
    ok(TK::reply($id, 'Bitte Version 3.2.1 installieren.', $andreas));
    $t = TK::find($id);
    eq('waiting', $t['status']);
    ok($t['first_response_at'] !== null);
    eq('user@kunde.test', Mailer::$sent[0]['to']);
    ok(str_contains(Mailer::$sent[0]['subject'], '[' . $r['number'] . ']'), Mailer::$sent[0]['subject']);
    ok(str_contains(Mailer::$sent[0]['body'], 'Bitte Version 3.2.1 installieren.'));

    // Was das System über die Schnittstelle sieht: keine internen Notizen, keine Zuständigen
    $api = TK::forApi(TK::findForSystem((int) $safety['id'], 'SH-1'));
    eq($r['number'], $api['number']);
    eq('waiting', $api['status']);
    $types = array_column($api['events'], 'type');
    ok(!in_array('note', $types, true) && !in_array('assign', $types, true) && !in_array('priority', $types, true), implode(',', $types));
    ok(in_array('reply', $types, true));
    ok(!str_contains(json_encode($api), 'Drucker-Treiber') && !str_contains(json_encode($api), 'Kollege'), 'nichts Internes');
    eq('Andreas', array_values(array_filter($api['events'], static fn ($e) => $e['type'] === 'reply'))[0]['author']);
    eq(null, TK::findForSystem((int) sys('ELINA')['id'], 'SH-1'), 'andere Systeme sehen das Ticket nicht');
    eq(null, TK::findForSystem((int) sys('ELINA')['id'], $r['number']));

    // Nachtrag vom System holt das Ticket zurück
    TK::comment($id, 'Hat nicht geholfen.', (int) $safety['id'], 'Uschi');
    eq('open', TK::find($id)['status']);
    tthrows(fn () => TK::comment($id, "\x00 ", (int) $safety['id']), 'leer');

    // Antwort ohne E-Mail und gleich gelöst
    Mailer::$sent = [];
    ok(!TK::reply($id, 'Treiber getauscht, erledigt.', $andreas, false, 'resolved'));
    eq([], Mailer::$sent);
    $t = TK::find($id);
    eq('resolved', $t['status']);
    ok($t['resolved_at'] !== null);
    TK::setStatus($id, 'open', $andreas);
    eq(null, TK::find($id)['resolved_at'], 'wieder offen → nicht mehr gelöst');
    TK::setStatus($id, 'closed', $andreas);
    ok(TK::find($id)['resolved_at'] !== null);

    // Ohne E-Mail des Melders: Antwort nur für das System
    $r2 = TK::create(['title' => 'Ohne Mail', 'description' => 'x'], $safety);
    Mailer::$sent = [];
    ok(!TK::reply($r2['id'], 'Antwort nur über die Schnittstelle', $andreas));
    eq([], Mailer::$sent);
});

test('Tickets im Briefing von JARVIS und in der Suche', function () {
    $r = TK::create(['title' => 'Server down', 'description' => 'ELINA nicht erreichbar', 'priority' => 'urgent', 'reporter_email' => 'ops@ticket.test'], sys('ELINA'));
    $b = Briefing::build();
    $items = [];
    foreach ($b['sections'] as $s) {
        if ($s['key'] === 'tickets') {
            $items = $s['items'];
        }
    }
    $hit = array_values(array_filter($items, static fn ($i) => str_contains($i['text'], 'Server down')));
    eq(1, count($hit));
    eq(['/tickets/' . $r['id'], 'warn'], [$hit[0]['path'], $hit[0]['level']]);
    ok(str_contains($hit[0]['text'], '(ELINA)'), $hit[0]['text']);
    ok(str_contains($b['summary'], 'dringend'), $b['summary']);
    $found = array_values(array_filter(Jarvis::search($r['number']), static fn ($x) => $x['type'] === 'ticket'));
    eq('/tickets/' . $r['id'], $found[0]['path']);
    ok(str_contains($found[0]['detail'], 'Dringend'), $found[0]['detail']);

    // Über die JARVIS-Schnittstelle nur Systeme mit „Für JARVIS sichtbar“ (ELINA ist ein eigener Kontext, vorerst aus)
    $jarvisText = json_encode(Briefing::build(null, true), JSON_UNESCAPED_UNICODE);
    ok(!str_contains($jarvisText, 'Server down'), 'ELINA-Ticket nicht an JARVIS');
    eq([], array_values(array_filter(Jarvis::search($r['number'], 10, true), static fn ($x) => $x['type'] === 'ticket')));
    $w = TK::create(['title' => 'Webformular kaputt', 'description' => 'x', 'priority' => 'urgent'], sys('WEBSITE'));
    ok(str_contains(json_encode(Briefing::build(null, true), JSON_UNESCAPED_UNICODE), 'Webformular kaputt'), 'Website-Ticket geht an JARVIS');
    eq('/tickets/' . $w['id'], Jarvis::search('Webformular kaputt', 10, true)[0]['path']);
});

echo "\nUpdates an Installationen (1.8.0)\n";

function makeZip(array $files): string
{
    $f = tempnam(sys_get_temp_dir(), 'wbz') . '.zip';
    $z = new ZipArchive();
    $z->open($f, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $n => $c) {
        $z->addFromString($n, $c);
    }
    $z->close();
    return $f;
}
function updThrows(callable $fn, string $contains = ''): void
{
    try {
        $fn();
    } catch (UpdateException $e) {
        if ($contains !== '' && !str_contains($e->getMessage(), $contains)) {
            throw new RuntimeException("Falsche Meldung: {$e->getMessage()}");
        }
        return;
    }
    throw new RuntimeException('UpdateException erwartet');
}

test('Versionen vergleichen (SemVer, -test.N vor der fertigen Version)', function () {
    eq(1, Upd::compare('1.10.0', '1.9.3'));
    eq(-1, Upd::compare('1.4.0-test.1', '1.4.0'));
    eq(1, Upd::compare('1.4.0-test.2', '1.4.0-test.1'));
    eq(1, Upd::compare('1.4.0-test.1', '1.3.9'));
    eq(0, Upd::compare('1.4.0', '1.4.0'));
    ok(!Upd::validVersion('1.4') && !Upd::validVersion('1.4.0-beta') && Upd::validVersion('2.0.0-test.3'));
});

test('Update anlegen, ankündigen, freigeben – Installationen sehen genau das Richtige', function () use ($kp) {
    $safety = product('SAFETYHUB');
    $c = customer('Update GmbH');
    $res = L::createPackage($c, $safety, 1, ['it@update.at']);
    $key = $res['keys']['it@update.at'];
    $tok = L::validate('SAFETYHUB', 'it@update.at', $key, 'inst-u1', 'server-1')['token'];
    $lic = Upd::authenticate($tok);
    ok($lic !== null, 'Bescheinigung als Anmeldung');
    eq('inst-u1', $lic['installation_id']);
    ok(Upd::authenticate($tok . 'x') === null, 'manipuliert');

    updThrows(fn () => Upd::create(['product_id' => $safety, 'version' => '1.4', 'title' => 'x'], makeZip(['a' => 'b'])), 'HAUPT');
    updThrows(fn () => Upd::create(['product_id' => $safety, 'version' => '1.4.0', 'title' => 'x'], null), 'ZIP');
    $txt = tempnam(sys_get_temp_dir(), 'wbt');
    file_put_contents($txt, 'kein zip');
    updThrows(fn () => Upd::create(['product_id' => $safety, 'version' => '1.4.0', 'title' => 'x'], $txt), 'keine ZIP');
    updThrows(fn () => Upd::create(['product_id' => $safety, 'version' => '1.4.0', 'title' => 'x'], makeZip(['../evil.php' => 'x'])), 'unzulässige');

    $id = Upd::create(['product_id' => $safety, 'version' => '1.4.0', 'title' => 'QR-Unterweisung', 'notes' => "• neu\n• schneller", 'kind' => 'funktion'], makeZip(['safetyhub/index.php' => '<?php // 1.4.0']));
    $r = Upd::get($id);
    eq('draft', $r['status']);
    ok(is_file(Upd::dir() . '/' . $r['file_name']) && strlen((string) $r['file_sha256']) === 64, 'Datei gespeichert');
    updThrows(fn () => Upd::create(['product_id' => $safety, 'version' => '1.4.0', 'title' => 'x'], makeZip(['a' => 'b'])), 'schon');

    // Entwurf: nichts sichtbar
    $o = Upd::offer($lic, '1.3.0');
    ok($o['update'] === null && $o['announcement'] === null, 'Entwurf unsichtbar');

    // Angekündigt mit Datum in der Zukunft: Ankündigung, kein Download
    Upd::update($id, ['version' => '1.4.0', 'title' => 'QR-Unterweisung', 'notes' => 'neu', 'available_at' => date('Y-m-d H:i', time() + 86400)]);
    Upd::announce($id);
    $o = Upd::offer($lic, '1.3.0');
    ok($o['update'] === null, 'noch kein Download');
    eq('1.4.0', $o['announcement']['version']);
    ok($o['announcement']['available_at'] !== null);
    // ... und ab dem Zeitpunkt von selbst freigegeben
    $o = Upd::offer($lic, '1.3.0', time() + 2 * 86400);
    eq('1.4.0', $o['update']['version'] ?? null, 'automatisch freigegeben');
    // Wer schon 1.4.0 hat, bekommt nichts
    $o = Upd::offer($lic, '1.4.0');
    ok($o['update'] === null && $o['announcement'] === null);

    Upd::release($id);
    $o = Upd::offer($lic, '1.3.0');
    $u = $o['update'];
    eq('1.4.0', $u['version']);
    $m = Signer::verify($u['manifest'], $kp['public']);
    eq('SAFETYHUB', $m['product']);
    eq(Upd::get($id)['file_sha256'], $m['sha256'], 'Manifest signiert die Prüfsumme');
    eq(false, $u['auto_install']);

    // Rückmeldungen
    Upd::track($id, $lic, 'notified', '1.3.0');
    Upd::track($id, $lic, 'downloaded');
    Upd::track($id, $lic, 'notified', '1.3.0'); // überschreibt den späteren Stand nicht
    eq('downloaded', Db::value('SELECT status FROM release_installs WHERE release_id = ?', [$id]));
    Upd::track($id, $lic, 'installed');
    Upd::seen((int) $lic['license_id'], 'inst-u1', '1.4.0');
    eq(1, Upd::counts($id)['installed']);
    eq(1, Upd::versionSpread($safety)['1.4.0'] ?? 0);
    eq('1.4.0', array_key_first(Upd::versionSpread($safety)), 'neueste zuerst');
    $inst = array_values(array_filter(Upd::installations($safety, $id), static fn ($i) => $i['installation_id'] === 'inst-u1'));
    eq('installed', $inst[0]['install_status']);
    eq('1.4.0', $inst[0]['version']);

    // Zurückziehen: nicht mehr angeboten, Entwurf-Löschen nur für Entwürfe
    Upd::withdraw($id);
    ok(Upd::offer($lic, '1.3.0')['update'] === null, 'zurückgezogen');
    updThrows(fn () => Upd::delete($id), 'Entwürfe');
    updThrows(fn () => Upd::replaceFile($id, makeZip(['a' => 'b'])), 'Entwurf');
    ok((int) Db::value("SELECT COUNT(*) FROM audit_log WHERE action IN ('update_angelegt','update_angekuendigt','update_freigegeben','update_zurueckgezogen') AND entity_id = ?", [$id]) === 4, 'Protokoll');

    // Gesperrte Lizenz: Bescheinigung reicht nicht mehr
    L::setStatus((int) $lic['license_id'], 'suspended');
    ok(Upd::authenticate($tok) === null, 'gesperrt');
    L::setStatus((int) $lic['license_id'], 'active');
    ok(Upd::authenticate($tok) !== null);
});

test('Mindestversion, Testversionen, Teil-Verteilung und E-Mail-Ankündigung', function () {
    $elina = product('ELINA');
    $c = customer('Boot GmbH');
    $std = L::createPackage($c, $elina, 2, ['a@boot.at', 'b@boot.at']);
    $tst = L::createPackage($c, $elina, 1, ['t@boot.at'], 'TEST');
    $licA = Upd::authenticate(L::validate('ELINA', 'a@boot.at', $std['keys']['a@boot.at'], 'boot-a')['token']);
    $licT = Upd::authenticate(L::validate('ELINA', 't@boot.at', $tst['keys']['t@boot.at'], 'boot-t')['token']);

    $v2 = Upd::create(['product_id' => $elina, 'version' => '2.0.0', 'title' => 'Hauptversion', 'kind' => 'haupt', 'min_version' => '1.5.0'], makeZip(['x.php' => '2']));
    $v15 = Upd::create(['product_id' => $elina, 'version' => '1.5.0', 'title' => 'Zwischenschritt'], makeZip(['x.php' => '1.5']));
    $t = Upd::create(['product_id' => $elina, 'version' => '2.1.0-test.1', 'title' => 'Test'], makeZip(['x.php' => 't']));
    updThrows(fn () => Upd::create(['product_id' => $elina, 'version' => '3.0.0', 'title' => 'x', 'min_version' => '3.0.0'], makeZip(['a' => 'b'])), 'kleiner');
    Upd::release($v2);
    Upd::release($v15);
    Upd::release($t);

    // 1.2.0 muss erst auf 1.5.0
    $o = Upd::offer($licA, '1.2.0');
    eq('1.5.0', $o['update']['version']);
    eq('2.0.0', $o['blocked']['version']);
    // 1.5.0 darf direkt auf 2.0.0, Testversion sieht nur die TEST-Edition
    $o = Upd::offer($licA, '1.5.0');
    eq('2.0.0', $o['update']['version']);
    ok($o['blocked'] === null);
    eq('2.1.0-test.1', Upd::offer($licT, '2.0.0')['update']['version']);
    ok(Upd::offer($licA, '2.0.0')['update'] === null, 'keine Testversion für STANDARD');

    // Teil-Verteilung: fester Topf je Installation, ca. der eingestellte Anteil
    Db::run('UPDATE releases SET rollout_percent = 30 WHERE id = ?', [$v2]);
    $r = Upd::get($v2);
    $in = 0;
    for ($i = 0; $i < 1000; $i++) {
        $in += Upd::inRollout($r, 'inst-' . $i) ? 1 : 0;
    }
    ok($in > 240 && $in < 360, "Anteil $in von 1000");
    eq(Upd::inRollout($r, 'inst-7'), Upd::inRollout($r, 'inst-7'));
    // Wer noch nicht dran ist, sieht es als Ankündigung
    $out = null;
    for ($i = 0; $i < 50 && $out === null; $i++) {
        if (!Upd::inRollout($r, 'x' . $i)) {
            $out = 'x' . $i;
        }
    }
    $o = Upd::offer(['product' => 'ELINA', 'edition' => 'STANDARD', 'installation_id' => $out], '1.5.0');
    ok($o['update'] === null && $o['announcement']['version'] === '2.0.0', 'außerhalb des Anteils: Ankündigung');

    // E-Mail an aktive Lizenznehmer, Testversion nur an TEST/INTERN
    $boot = static fn (array $rc): array => array_values(array_filter(array_column($rc, 'email'), static fn ($e) => str_ends_with($e, '@boot.at')));
    eq(['a@boot.at', 'b@boot.at', 't@boot.at'], $boot(Upd::recipients($v2)));
    eq(['t@boot.at'], array_column(Upd::recipients($t), 'email'), 'Testversion nur an TEST/INTERN');
    Mailer::$sent = [];
    eq(['sent' => count(Upd::recipients($v2)), 'failed' => 0], Upd::sendAnnouncement($v2));
    ok(str_contains(Mailer::$sent[0]['subject'], 'ELINA 2.0.0'), Mailer::$sent[0]['subject']);
    ok(str_contains(Mailer::$sent[0]['body'], 'Hauptversion'));
    updThrows(fn () => Upd::sendAnnouncement(Upd::create(['product_id' => $elina, 'version' => '2.2.0', 'title' => 'E'], makeZip(['a' => 'b']))), 'ankündigen');
});

test('Entwurf bearbeiten, Datei tauschen und löschen', function () {
    $p = product('LOGIGPRO');
    $id = Upd::create(['product_id' => $p, 'version' => '1.0.1', 'title' => 'Korrektur', 'kind' => 'korrektur'], makeZip(['a.php' => '1']));
    $old = Upd::get($id);
    Upd::replaceFile($id, makeZip(['a.php' => '2']));
    $new = Upd::get($id);
    ok($old['file_sha256'] !== $new['file_sha256'] && !is_file(Upd::dir() . '/' . $old['file_name']), 'alte Datei weg');
    Upd::update($id, ['version' => '1.0.2', 'title' => 'Korrektur 2', 'priority' => 'sicherheit', 'rollout_percent' => '50']);
    $r = Upd::get($id);
    eq('1.0.2', $r['version']);
    eq('sicherheit', $r['priority']);
    eq(50, (int) $r['rollout_percent']);
    Upd::delete($id);
    ok(!is_file(Upd::dir() . '/' . $new['file_name']));
    updThrows(fn () => Upd::get($id), 'nicht gefunden');
});

echo "\n$passed bestanden, $failed fehlgeschlagen\n";
exit($failed > 0 ? 1 : 0);
