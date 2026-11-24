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
use Admincenter\Core\Totp;
use Admincenter\Inquiries\ImapClient;
use Admincenter\Inquiries\InquiryException;
use Admincenter\Inquiries\InquiryService as I;
use Admincenter\Inquiries\MailboxFetcher;
use Admincenter\Inquiries\MimeMessage;
use Admincenter\Mail\MailTemplates;
use Admincenter\Licensing\LicenseException;
use Admincenter\Licensing\LicenseKey;
use Admincenter\Licensing\LicenseService as L;
use Admincenter\Licensing\Signer;

$kp = Signer::generateKeypair();
Config::set([
    'timezone' => 'Europe/Vienna',
    'license' => ['key_pepper' => bin2hex(random_bytes(32)), 'signing_secret' => $kp['secret'], 'token_ttl_hours' => 168, 'grace_days' => 7],
    'mail' => ['driver' => 'memory'],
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
    eq(['001_core_und_lizenzen.sql', '002_email_designer.sql', '003_anfragen.sql', '004_kalender.sql'], Migrator::migrate());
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

echo "\n$passed bestanden, $failed fehlgeschlagen\n";
exit($failed > 0 ? 1 : 0);
