<?php
declare(strict_types=1);

require __DIR__ . '/lib/Odoo.php';
require __DIR__ . '/lib/SizeChart.php';
require __DIR__ . '/lib/CottonClassicsFtp.php';

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    fail(500, 'config.php fehlt. Bitte config.sample.php kopieren und ausfüllen.');
}
$cfg = require $configFile;

const DATA = __DIR__ . '/data';
@mkdir(DATA . '/cache', 0775, true);
@mkdir(DATA . '/backs', 0775, true);

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

$action = $_GET['action'] ?? '';

try {
    // --- Anmeldung ---------------------------------------------------------
    if ($action === 'login') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        if (hash_equals((string)$cfg['app_password'], (string)($body['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['ok'] = true;
            json(['ok' => true]);
        }
        fail(401, 'Falsches Passwort');
    }
    if ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        json(['ok' => true]);
    }
    if (empty($_SESSION['ok'])) {
        fail(401, 'Nicht angemeldet');
    }
    session_write_close(); // parallele Bild-Requests nicht blockieren

    $odoo = new Odoo($cfg['odoo']);

    switch ($action) {
        case 'config':
            json([
                'rules' => $cfg['rules'],
                'ci' => array_diff_key($cfg['ci'], ['logo_file' => 1]) + [
                    'has_logo' => !empty($cfg['ci']['logo_file']) && is_file(__DIR__ . '/' . $cfg['ci']['logo_file']),
                ],
                'ftp' => !empty($cfg['ftp']['enabled']),
            ]);

        case 'ci_logo':
            $f = __DIR__ . '/' . ($cfg['ci']['logo_file'] ?? '');
            if (!is_file($f)) fail(404, 'Kein Logo');
            sendFile($f, mime_content_type($f) ?: 'image/png');

        case 'search':
            $q = trim((string)($_GET['q'] ?? ''));
            if (mb_strlen($q) < 2) json([]);
            $domain = ['|', '|', '|',
                ['name', 'ilike', $q], ['default_code', 'ilike', $q],
                ['x_studio_manufacturersku', 'ilike', $q], ['x_studio_hersteller', 'ilike', $q]];
            $rows = $odoo->searchRead('product.template', $domain,
                ['name', 'x_studio_hersteller', 'x_studio_manufacturersku', 'product_variant_count'], 40, 'name asc');
            json(array_map(fn($r) => [
                'id' => $r['id'], 'name' => $r['name'],
                'brand' => $r['x_studio_hersteller'] ?: '', 'sku' => $r['x_studio_manufacturersku'] ?: '',
                'variants' => $r['product_variant_count'],
            ], $rows));

        case 'product':
            json(productInfo($odoo, (int)($_GET['id'] ?? 0), $cfg));

        case 'image':
            // Packshot einer Variante (Vorderseite). Feld image_1920 fällt in Odoo auf das Artikelbild zurück.
            $id = (int)($_GET['id'] ?? 0);
            $cache = DATA . "/cache/variant_$id.img";
            if (!is_file($cache) || filemtime($cache) < time() - 7 * 86400) {
                $r = $odoo->read('product.product', [$id], ['image_variant_1920', 'image_1920']);
                $b64 = $r[0]['image_variant_1920'] ?: ($r[0]['image_1920'] ?? '');
                if (!$b64) fail(404, 'Kein Bild für diese Variante');
                file_put_contents($cache, base64_decode($b64));
            }
            sendFile($cache, detectMime($cache));

        case 'document':
            // Maßtabelle (Produktdokument) als Datei
            $attId = (int)($_GET['id'] ?? 0);
            $tmplId = (int)($_GET['tmpl'] ?? 0);
            // nur Anhänge erlauben, die als Produktdokument an diesem Artikel hängen
            $docs = $odoo->searchRead('product.document',
                [['res_model', '=', 'product.template'], ['res_id', '=', $tmplId], ['ir_attachment_id', '=', $attId]],
                ['name', 'mimetype'], 1);
            if (!$docs) fail(404, 'Dokument nicht gefunden');
            $cache = DATA . "/cache/att_$attId.bin";
            if (!is_file($cache)) {
                $a = $odoo->read('ir.attachment', [$attId], ['datas']);
                file_put_contents($cache, base64_decode($a[0]['datas'] ?? ''));
            }
            header('Content-Disposition: inline; filename="' . rawurlencode($docs[0]['name']) . '"');
            sendFile($cache, $docs[0]['mimetype'] ?: 'application/octet-stream');

        case 'sizechart_suggest':
            // Halbe Brustweite automatisch aus PDF-Maßtabellen lesen (braucht pdftotext auf dem Server)
            $tmplId = (int)($_GET['id'] ?? 0);
            json(['sizes' => suggestSizeChart($odoo, $tmplId, $cfg)]);

        case 'sizechart_images':
            // Bild-Maßtabellen (JPG/PNG/WebP) für die Texterkennung im Browser: Odoo-Dokumente, dann FTP
            $tmplId = (int)($_GET['id'] ?? 0);
            $out = [];
            $docs = $odoo->searchRead('product.document',
                [['res_model', '=', 'product.template'], ['res_id', '=', $tmplId], ['mimetype', 'in', ['image/jpeg', 'image/png', 'image/webp']]],
                ['name', 'ir_attachment_id'], 5);
            foreach ($docs as $d) {
                $out[] = ['name' => $d['name'], 'url' => 'api.php?' . http_build_query(['action' => 'document', 'id' => $d['ir_attachment_id'][0], 'tmpl' => $tmplId])];
            }
            if (!empty($cfg['ftp']['enabled'])) {
                [$brand, $model] = ftpKeys($odoo, $tmplId);
                $ftp = new CottonClassicsFtp($cfg['ftp'], DATA . '/cache');
                foreach ($ftp->sizeChartFiles($brand, $model) as $remote) {
                    if (!preg_match('/\.(jpe?g|png|webp)$/i', $remote)) continue;
                    $out[] = ['name' => basename($remote), 'url' => 'api.php?' . http_build_query(['action' => 'ftp_chart', 'tmpl' => $tmplId, 'f' => md5($remote)])];
                }
            }
            json($out);

        case 'ftp_chart':
            // Bild aus dem FTP-Ordner Groessentabelle; nur Dateien, die dort für diesen Artikel gelistet sind
            $tmplId = (int)($_GET['tmpl'] ?? 0);
            $hash = preg_replace('/[^a-f0-9]/', '', (string)($_GET['f'] ?? ''));
            if (empty($cfg['ftp']['enabled']) || strlen($hash) !== 32) fail(404, 'Nicht gefunden');
            $local = DATA . "/cache/ftp_$hash.img";
            if (!is_file($local)) {
                [$brand, $model] = ftpKeys($odoo, $tmplId);
                $ftp = new CottonClassicsFtp($cfg['ftp'], DATA . '/cache');
                $remote = null;
                foreach ($ftp->sizeChartFiles($brand, $model) as $r) if (md5($r) === $hash) $remote = $r;
                if (!$remote || !$ftp->download($remote, $local)) fail(404, 'Nicht gefunden');
            }
            sendFile($local, detectMime($local));

        case 'sizechart_parse':
            // Text aus der Texterkennung auswerten
            $text = (string)(body()['text'] ?? '');
            json(['sizes' => SizeChart::parseHalfChest(mb_substr($text, 0, 20000))]);

        case 'sizechart_save':
            $b = body();
            $tmplId = (int)($b['tmpl'] ?? 0);
            $sizes = [];
            foreach ((array)($b['sizes'] ?? []) as $s => $v) {
                $v = (float)$v;
                if ($v > 0) $sizes[SizeChart::norm((string)$s)] = $v;
            }
            updateJson('sizecharts.json', fn($all) => array_replace($all, [(string)$tmplId => $sizes]));
            json(['ok' => true]);

        case 'calibration_save':
            // Kragen-/Achselpunkte pro Bild speichern, damit sie nicht jedes Mal neu gesetzt werden müssen
            $b = body();
            $key = preg_replace('/[^a-z0-9_:-]/i', '', (string)($b['key'] ?? ''));
            if (!$key) fail(400, 'Schlüssel fehlt');
            updateJson('calibration.json', fn($all) => array_replace($all, [$key => $b['points'] ?? null]));
            json(['ok' => true]);

        case 'back_upload':
            $tmplId = (int)($_POST['tmpl'] ?? 0);
            $colour = slug((string)($_POST['colour'] ?? ''));
            if (!$tmplId || !$colour || empty($_FILES['file']['tmp_name'])) fail(400, 'Datei fehlt');
            $mime = detectMime($_FILES['file']['tmp_name']);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) fail(400, 'Nur JPG, PNG oder WebP');
            move_uploaded_file($_FILES['file']['tmp_name'], DATA . "/backs/{$tmplId}_{$colour}.img");
            json(['ok' => true]);

        case 'back_image':
            $tmplId = (int)($_GET['tmpl'] ?? 0);
            $colour = slug((string)($_GET['colour'] ?? ''));
            $f = DATA . "/backs/{$tmplId}_{$colour}.img";
            if (!is_file($f) && !empty($cfg['ftp']['enabled'])) {
                fetchBackFromFtp($odoo, $cfg['ftp'], $tmplId, (string)($_GET['colour'] ?? ''), $f);
            }
            if (!is_file($f)) fail(404, 'Keine Rückenansicht vorhanden');
            sendFile($f, detectMime($f));

        default:
            fail(400, 'Unbekannte Aktion');
    }
} catch (Throwable $e) {
    fail(500, $e->getMessage());
}

// -------------------------------------------------------------------------

function productInfo(Odoo $odoo, int $id, array $cfg): array
{
    $t = $odoo->read('product.template', [$id],
        ['name', 'x_studio_hersteller', 'x_studio_manufacturersku', 'product_variant_ids', 'product_document_ids']);
    if (!$t) throw new RuntimeException('Artikel nicht gefunden');
    $t = $t[0];

    $variants = $odoo->read('product.product', $t['product_variant_ids'],
        ['product_template_attribute_value_ids', 'default_code']);
    $ptavIds = array_unique(array_merge(...array_map(fn($v) => $v['product_template_attribute_value_ids'], $variants ?: [['product_template_attribute_value_ids' => []]])));
    $ptavs = [];
    foreach ($odoo->read('product.template.attribute.value', array_values($ptavIds), ['name', 'attribute_id']) as $p) {
        $ptavs[$p['id']] = ['name' => $p['name'], 'attr' => mb_strtolower($p['attribute_id'][1] ?? '')];
    }
    $isColour = fn($a) => in_array($a, $cfg['attributes']['colour'], true);
    $isSize = fn($a) => in_array($a, $cfg['attributes']['size'], true);

    $colours = []; $sizes = [];
    foreach ($variants as $v) {
        $c = null; $s = null;
        foreach ($v['product_template_attribute_value_ids'] as $pid) {
            $p = $ptavs[$pid] ?? null;
            if (!$p) continue;
            if ($isColour($p['attr'])) $c = $p['name'];
            elseif ($isSize($p['attr'])) $s = $p['name'];
        }
        $c = $c ?? 'Standard';
        $colours[$c] = $colours[$c] ?? $v['id']; // erste Variante je Farbe liefert den Packshot
        if ($s !== null) $sizes[$s] = true;
    }
    $order = array_flip($cfg['rules']['size_order']);
    $sizeList = array_keys($sizes);
    usort($sizeList, fn($a, $b) => ($order[SizeChart::norm($a)] ?? 99) <=> ($order[SizeChart::norm($b)] ?? 99));

    $docs = $odoo->read('product.document', $t['product_document_ids'], ['name', 'mimetype', 'ir_attachment_id']);
    $charts = readJson('sizecharts.json');
    $calib = readJson('calibration.json');

    return [
        'id' => $t['id'],
        'name' => $t['name'],
        'brand' => $t['x_studio_hersteller'] ?: '',
        'sku' => $t['x_studio_manufacturersku'] ?: '',
        'colours' => array_map(fn($name, $vid) => ['name' => $name, 'variant' => $vid], array_keys($colours), $colours),
        'sizes' => $sizeList,
        'documents' => array_map(fn($d) => [
            'id' => $d['ir_attachment_id'][0], 'name' => $d['name'], 'mimetype' => $d['mimetype'],
        ], $docs),
        'sizechart' => $charts[(string)$t['id']] ?? null,
        'calibration' => array_filter($calib, fn($k) => str_starts_with($k, $t['id'] . ':'), ARRAY_FILTER_USE_KEY),
    ];
}

function suggestSizeChart(Odoo $odoo, int $tmplId, array $cfg): array
{
    if (!function_exists('shell_exec') || !trim((string)@shell_exec('command -v pdftotext'))) return [];
    $pdfs = [];
    // 1) PDF-Maßtabellen am Artikel in Odoo
    $docs = $odoo->searchRead('product.document',
        [['res_model', '=', 'product.template'], ['res_id', '=', $tmplId], ['mimetype', '=', 'application/pdf']],
        ['ir_attachment_id'], 5);
    foreach ($docs as $d) {
        $attId = $d['ir_attachment_id'][0];
        $cache = DATA . "/cache/att_$attId.bin";
        if (!is_file($cache)) {
            $a = $odoo->read('ir.attachment', [$attId], ['datas']);
            file_put_contents($cache, base64_decode($a[0]['datas'] ?? ''));
        }
        $pdfs[] = $cache;
    }
    // 2) PDFs im Ordner Groessentabelle auf dem Cotton-Classics-FTP
    if (!empty($cfg['ftp']['enabled'])) {
        [$brand, $model] = ftpKeys($odoo, $tmplId);
        $ftp = new CottonClassicsFtp($cfg['ftp'], DATA . '/cache');
        foreach ($ftp->sizeChartFiles($brand, $model) as $remote) {
            if (!preg_match('/\.pdf$/i', $remote)) continue;
            $local = DATA . '/cache/ftp_' . md5($remote) . '.pdf';
            if (is_file($local) || $ftp->download($remote, $local)) $pdfs[] = $local;
        }
    }
    foreach ($pdfs as $file) {
        $text = (string)shell_exec('pdftotext -layout ' . escapeshellarg($file) . ' - 2>/dev/null');
        $sizes = SizeChart::parseHalfChest($text);
        if ($sizes) return $sizes;
    }
    return [];
}

/** Marke und Modell für die Ordner auf dem Cotton-Classics-FTP, aus Odoo gelesen (nicht vom Browser). */
function ftpKeys(Odoo $odoo, int $tmplId): array
{
    $t = $odoo->read('product.template', [$tmplId], ['name', 'x_studio_hersteller', 'x_studio_manufacturersku']);
    if (!$t) return ['', ''];
    $brand = trim((string)($t[0]['x_studio_hersteller'] ?: ''));
    $model = CottonClassicsFtp::modelFromName((string)$t[0]['name'], (string)($t[0]['x_studio_manufacturersku'] ?: ''));
    return [$brand, $model];
}

function fetchBackFromFtp(Odoo $odoo, array $ftpCfg, int $tmplId, string $colour, string $target): void
{
    [$brand, $model] = ftpKeys($odoo, $tmplId);
    $ftp = new CottonClassicsFtp($ftpCfg, DATA . '/cache');
    $remote = $ftp->findPackshot($brand, $model, $colour, 'back');
    if ($remote) $ftp->download($remote, $target);
}

function body(): array { return json_decode(file_get_contents('php://input'), true) ?: []; }
function slug(string $s): string { return trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($s)), '-'); }

function readJson(string $file): array
{
    $f = DATA . '/' . $file;
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}

function updateJson(string $file, callable $fn): void
{
    $f = DATA . '/' . $file;
    $h = fopen($f, 'c+');
    flock($h, LOCK_EX);
    $data = json_decode((string)stream_get_contents($h), true) ?: [];
    $data = $fn($data);
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    flock($h, LOCK_UN);
    fclose($h);
}

function detectMime(string $f): string
{
    $sig = (string)file_get_contents($f, false, null, 0, 12);
    if (str_starts_with($sig, "\x89PNG")) return 'image/png';
    if (str_starts_with($sig, "\xFF\xD8")) return 'image/jpeg';
    if (str_starts_with($sig, 'RIFF') && substr($sig, 8, 4) === 'WEBP') return 'image/webp';
    if (str_starts_with($sig, '%PDF')) return 'application/pdf';
    return 'application/octet-stream';
}

function sendFile(string $f, string $mime): never
{
    header('Content-Type: ' . $mime);
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($f);
    exit;
}

function json($data): never
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(int $code, string $msg): never
{
    http_response_code($code);
    json(['error' => $msg]);
}
