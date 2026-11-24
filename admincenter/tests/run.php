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
use Admincenter\Core\Totp;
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
    eq(['001_core_und_lizenzen.sql', '002_email_designer.sql'], Migrator::migrate());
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

echo "\n$passed bestanden, $failed fehlgeschlagen\n";
exit($failed > 0 ? 1 : 0);
