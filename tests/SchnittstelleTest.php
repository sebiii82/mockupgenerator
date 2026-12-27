<?php
// php tests/SchnittstelleTest.php   Schnittstelle (REST-Logik und MCP) ohne FTP, mit vorbereitetem Zwischenspeicher
declare(strict_types=1);
define('DATA', sys_get_temp_dir() . '/mockup-test-' . getmypid());
mkdir(DATA, 0775);
require __DIR__ . '/../lib/MockupService.php';
require __DIR__ . '/../lib/McpServer.php';
function internalError(Throwable $e): HttpError { echo $e, "\n"; return new HttpError(500, 'intern'); }

$fail = 0;
function check(string $name, bool $cond): void { global $fail; echo ($cond ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$cond) $fail++; }
function code(callable $fn): string { try { $fn(); return ''; } catch (HttpError $e) { return $e->errorCode; } }

// --- Artikel im Zwischenspeicher: 100 px = 10 cm bei halber Brustweite 50 ---
$cfg = require __DIR__ . '/../config.sample.php';
$cfg['ftp']['host'] = '';
$dir = $cfg['ftp']['base_dir'] . '/Marke A/100/Packshot';
$files = ["$dir/(PS) - Test 100 [navy] [Front] (1).jpg", "$dir/(PS) - Test 100 [navy] [Rücken] (1).jpg", "$dir/(PS) - Test 100 [red] [Front] (1).jpg"];
file_put_contents(DATA . '/cache/ftp_' . md5($dir) . '.json', json_encode($files));
$im = imagecreatetruecolor(800, 1000);
imagefill($im, 0, 0, 0xFFFFFF);
imagefilledrectangle($im, 150, 50, 650, 950, 0x202040);
foreach ($files as $f) imagepng($im, DATA . '/cache/file_' . md5($f));
file_put_contents(DATA . '/cache/ftp_' . md5($cfg['ftp']['base_dir'] . '/Marke A/100/Groessentabelle') . '.json', '[]');
file_put_contents(DATA . '/cache/ftp_' . md5($cfg['ftp']['base_dir'] . '/Marke A/200/Groessentabelle') . '.json', '[]');
file_put_contents(DATA . '/catalog.json', json_encode(['built' => time(), 'items' => [
    ['b' => 'Marke A', 'm' => '100'], ['b' => 'Marke A', 'm' => '200'], ['b' => 'Marke B', 'm' => '200']]]));
updateJson('sizecharts.json', fn() => ['Marke A|100' => ['M' => 50, 'L' => 53]]);
$pts = ['hpsA' => ['x' => 300, 'y' => 60], 'hpsB' => ['x' => 500, 'y' => 60], 'collar' => ['x' => 400, 'y' => 100],
    'chestA' => ['x' => 150, 'y' => 400], 'chestB' => ['x' => 650, 'y' => 400]];
updateJson('calibration.json', fn() => ['marke-a-100:navy:front' => $pts, 'marke-a-100:navy:back' => $pts]);

$logo = imagecreatetruecolor(400, 200);
imagefill($logo, 0, 0, 0xFF0000);
ob_start(); imagepng($logo); $png = base64_encode(ob_get_clean());

$s = new MockupService($cfg, 'https://mockup.example');
$brust = ['position' => 'linke_brust', 'breite_cm' => 8, 'base64' => $png];
$in = ['modell' => '100', 'farbe' => 'Navy', 'groesse' => 'M', 'logos' => [$brust]];

// --- Mockup ---
$r = $s->createMockup($in);
check('Marke ergänzt, Farbe in Schreibweise des Artikels', $r['artikel']['marke'] === 'Marke A' && $r['artikel']['farbe'] === 'navy');
check('gespeicherte Punkte verwendet', $r['bilder'][0]['punkte'] === 'gespeichert');
check('Maße: 8 × 4 cm, 8,5 cm Abstand (M)', $r['logos'][0]['hoehe_cm'] === 4.0 && $r['logos'][0]['abstand_cm'] === 8.5);
$out = imagecreatefrompng(MockupService::mockupFile($r['bilder'][0]['id']));
// Oberkante = 60 + 100 + 85 = 245, Mitte x = 500, Breite 80, Höhe 40
$red = fn($x, $y) => (imagecolorat($out, $x, $y) & 0xFFFFFF) === 0xFF0000;
check('Logo sitzt pixelgenau', $red(460, 245) && $red(539, 284) && !$red(459, 245) && !$red(460, 244) && !$red(540, 284) && !$red(539, 285));
$r = $s->createMockup(['logos' => [$brust, ['position' => 'ruecken_mittig'] + $brust]] + $in);
check('Vorne und hinten: zwei Bilder', array_column($r['bilder'], 'ansicht') === ['vorne', 'hinten']);
check('halbe_brustweite_cm wird übernommen', $s->createMockup($in + ['halbe_brustweite_cm' => 60])['halbe_brustweite_cm'] === 60.0);
check('ohne gespeicherte Punkte: automatische Erkennung', $s->createMockup(['farbe' => 'red'] + $in)['bilder'][0]['punkte'] === 'automatisch');

// --- Fehler ---
check('unbekannte Farbe', code(fn() => $s->createMockup(['farbe' => 'pink'] + $in)) === 'farbe_unbekannt');
check('Größe fehlt in der Maßtabelle', code(fn() => $s->createMockup(['groesse' => 'XL'] + $in)) === 'groesse_unbekannt');
check('mehrdeutiges Modell', code(fn() => $s->article(['modell' => '200'])) === 'artikel_mehrdeutig');
check('Pfad im Modell', code(fn() => $s->article(['modell' => '../100'])) === 'artikel_nicht_gefunden');
check('Rückenbild fehlt', code(fn() => $s->createMockup(['farbe' => 'red', 'logos' => [['position' => 'ruecken_mittig'] + $brust]] + $in)) === 'bild_fehlt');
check('ohne Logos', code(fn() => $s->createMockup(['logos' => []] + $in)) === 'eingabe_ungueltig');
check('Breite 0', code(fn() => $s->createMockup(['logos' => [['breite_cm' => 0] + $brust]] + $in)) === 'eingabe_ungueltig');
check('SVG', code(fn() => $s->createMockup(['logos' => [['base64' => base64_encode('<svg xmlns="x"/>')] + $brust]] + $in)) === 'logo_svg');
check('kein Bild', code(fn() => $s->createMockup(['logos' => [['base64' => base64_encode('hallo')] + $brust]] + $in)) === 'logo_ungueltig');
updateJson('sizecharts.json', fn() => []);
check('Maßtabelle fehlt', code(fn() => $s->createMockup($in)) === 'masstabelle_fehlt');
updateJson('sizecharts.json', fn() => ['Marke A|100' => ['M' => 50]]);
check('fremder Dateiname', code(fn() => MockupService::mockupFile('../../config')) === 'nicht_gefunden');

// --- Logo-Adressen ---
foreach (['http://example.com/a.png', 'file:///etc/passwd', 'https://127.0.0.1/a.png', 'https://10.0.0.5/', 'https://169.254.169.254/latest', 'https://user@example.com/', 'https://example.com:8443/', 'https://localhost/'] as $u) {
    check("gesperrt: $u", code(fn() => LogoLoader::checkUrl($u)) !== '');
}
check('öffentliche und interne IP', LogoLoader::isPublicIp('85.13.128.1') && !LogoLoader::isPublicIp('100.64.1.1') && !LogoLoader::isPublicIp('192.168.1.1') && !LogoLoader::isPublicIp('224.0.0.1') && !LogoLoader::isPublicIp('0.0.0.0'));

// --- Aufräumen und Limit ---
$old = MockupService::mockupFile($r['bilder'][0]['id']);
touch($old, time() - 91 * 86400);
$s->createMockup($in);
check('abgelaufene Bilder werden gelöscht', !is_file($old));
$few = new MockupService(['api' => ['max_per_minute' => 2]] + $cfg, '');
check('Limit pro Minute', code(function () use ($few) { for ($i = 0; $i < 6; $i++) $few->rateLimit('x'); }) === 'zu_viele_anfragen');

// --- Zugang ---
$key = str_repeat('k', 32);
$with = ['api' => ['keys' => ['Lovable' => $key]]];
check('Bearer', MockupService::authenticate($with, ['HTTP_AUTHORIZATION' => "Bearer $key"]) === 'Lovable');
check('X-Api-Key', MockupService::authenticate($with, ['HTTP_X_API_KEY' => $key]) === 'Lovable');
check('falscher Schlüssel', code(fn() => MockupService::authenticate($with, ['HTTP_X_API_KEY' => 'x'])) === 'nicht_angemeldet');
check('ohne Schlüssel', code(fn() => MockupService::authenticate($with, [])) === 'nicht_angemeldet');
check('leerer Schlüssel in config.php schaltet nichts frei', code(fn() => MockupService::authenticate($cfg, ['HTTP_X_API_KEY' => ''])) === 'nicht_eingerichtet');

// --- MCP ---
$mcp = new McpServer($s, 'test');
$call = function (string $method, array $params = [], ?array $head = null) use ($mcp) {
    if ($head !== null) {
        $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass()];
        $head += ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => $method, 'HTTP_MCP_NAME' => $params['name'] ?? null];
    }
    return $mcp->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object)$params]), $head ?? []);
};
check('initialize übernimmt bekannte Version', $call('initialize', ['protocolVersion' => '2025-06-18'])[1]['result']['protocolVersion'] === '2025-06-18');
check('initialize mit unbekannter Version', $call('initialize', ['protocolVersion' => '2024-01-01'])[1]['result']['protocolVersion'] === '2025-11-25');
check('Benachrichtigung: 202 ohne Inhalt', $mcp->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}', []) === [202, null]);
check('vier Werkzeuge', count($call('tools/list')[1]['result']['tools']) === 4);
$m = $call('tools/call', ['name' => 'mockup_erstellen', 'arguments' => $in])[1]['result'];
check('mockup_erstellen liefert Link und Bild', !$m['isError'] && str_starts_with($m['structuredContent']['bilder'][0]['url'], 'https://mockup.example/v1/mockups/') && $m['content'][1]['type'] === 'image');
check('Werkzeug-Fehler als isError', $call('tools/call', ['name' => 'mockup_erstellen', 'arguments' => ['farbe' => 'pink'] + $in])[1]['result']['isError'] === true);
check('unbekanntes Werkzeug', $call('tools/call', ['name' => 'x'])[1]['error']['code'] === -32602);
check('2026-07-28: server/discover', $call('server/discover', [], [])[1]['result']['resultType'] === 'complete');
check('2026-07-28: tools/call', $call('tools/call', ['name' => 'artikel_suchen', 'arguments' => ['suche' => 'marke']], [])[1]['result']['structuredContent']['artikel'][0]['modell'] === '100');
[$st, $e] = $call('tools/call', ['name' => 'artikel_suchen'], ['HTTP_MCP_NAME' => 'mockup_erstellen']);
check('2026-07-28: Header passt nicht', $st === 400 && $e['error']['code'] === -32020);
[$st, $e] = $call('ping', [], []);
check('2026-07-28: unbekannte Methode', $st === 404 && $e['error']['code'] === -32601);
[$st, $e] = $mcp->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}', ['HTTP_MCP_PROTOCOL_VERSION' => '1900-01-01']);
check('unbekannte Protokollversion', $st === 400 && $e['error']['code'] === -32022);

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(DATA, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
rmdir(DATA);
exit($fail ? 1 : 0);
