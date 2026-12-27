<?php
declare(strict_types=1);

require __DIR__ . '/lib/common.php';

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    fail(500, 'config.php fehlt. Bitte config.sample.php kopieren und ausfüllen.');
}
$cfg = require $configFile;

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

    $ftp = new CottonClassicsFtp($cfg['ftp'], DATA . '/cache');

    switch ($action) {
        case 'config':
            $ci = ciConfig($cfg);
            json([
                'rules' => placementRules($cfg),
                'ci' => array_diff_key($ci, ['logo_file' => 1]) + [
                    'has_logo' => !empty($ci['logo_file']) && is_file(__DIR__ . '/' . $ci['logo_file']),
                ],
                'odoo' => OdooClient::configured($cfg['odoo'] ?? []),
                'odoo_quote_pdf' => OdooClient::configured($cfg['odoo'] ?? []) && ($cfg['odoo']['quote_pdf'] ?? true),
            ]);

        case 'ci_logo':
            $f = __DIR__ . '/' . (ciConfig($cfg)['logo_file'] ?? '');
            if (!is_file($f)) fail(404, 'Kein Logo');
            sendFile($f, mime_content_type($f) ?: 'image/png');

        case 'search':
            // Suche über Marke, Modellnummer und (sobald einmal geöffnet) Artikelname
            $q = mb_strtolower(trim((string)($_GET['q'] ?? '')));
            if (mb_strlen($q) < 2) json([]);
            json(searchCatalog(catalog($ftp, !empty($_GET['refresh'])), $q));

        case 'product':
            [$b, $m] = productKey($_GET);
            $info = CottonClassicsFtp::parsePackshots($ftp->packshotFiles($b, $m));
            if (!$info['colours']) fail(404, 'Keine Packshots für diesen Artikel gefunden');
            if ($info['title']) {
                updateJson('names.json', fn($all) => array_replace($all, ["$b|$m" => $info['title']]));
            }
            $key = "$b|$m";
            $chart = readJson('sizecharts.json')[$key] ?? null;
            $calib = readJson('calibration.json');
            $prefix = slug($key) . ':';
            json([
                'id' => $key,
                'brand' => $b,
                'model' => $m,
                'name' => $info['title'] ?: "$b $m",
                'colours' => array_map(fn($name, $views) => [
                    'name' => $name,
                    'front' => isset($views['front']),
                    'back' => isset($views['back']),
                ], array_keys($info['colours']), $info['colours']),
                'sizechart' => $chart,
                'sizechartFiles' => array_map(fn($r) => [
                    'name' => CottonClassicsFtp::utf8(basename($r)),
                    'url' => 'api.php?' . http_build_query(['action' => 'chart_file', 'b' => $b, 'm' => $m, 'f' => md5($r)]),
                    'pdf' => (bool)preg_match('/\.pdf$/i', $r),
                ], $ftp->sizeChartFiles($b, $m)),
                'calibration' => array_filter($calib, fn($k) => str_starts_with($k, $prefix), ARRAY_FILTER_USE_KEY),
            ]);

        case 'image':
            // Packshot vom FTP: view = front | back. Ein hochgeladenes Rückenbild hat Vorrang.
            [$b, $m] = productKey($_GET);
            $colour = (string)($_GET['colour'] ?? '');
            $view = ($_GET['view'] ?? 'front') === 'back' ? 'back' : 'front';
            sendFile(packshotFile($ftp, $b, $m, $colour, $view), null);

        case 'debug_files':
            // Fehlersuche: Dateinamen im Packshot-Ordner, wie der FTP sie liefert (mit Hex der Ansicht)
            [$b, $m] = productKey($_GET);
            json(array_map(function ($f) {
                $base = basename($f);
                preg_match_all('/\[([^\]]*)\]/', $base, $mm);
                return ['name' => CottonClassicsFtp::utf8($base), 'brackets_hex' => array_map('bin2hex', $mm[1])];
            }, $ftp->packshotFiles($b, $m)));

        case 'chart_file':
            // Datei aus dem Ordner Groessentabelle; nur Dateien, die dort für diesen Artikel gelistet sind
            [$b, $m] = productKey($_GET);
            $hash = preg_replace('/[^a-f0-9]/', '', (string)($_GET['f'] ?? ''));
            foreach ($ftp->sizeChartFiles($b, $m) as $r) {
                if (md5($r) === $hash) {
                    header('Content-Disposition: inline; filename="' . rawurlencode(basename($r)) . '"');
                    sendFile(fetchCached($ftp, $r), null);
                }
            }
            fail(404, 'Nicht gefunden');

        case 'sizechart_doc':
            // Größentabelle als Bild für das Freigabe-PDF: zuerst Odoo (Produktdokument), sonst FTP
            [$b, $m] = productKey($_GET);
            $chart = sizeChartImage($ftp, $cfg, $b, $m, !empty($_GET['refresh']));
            json($chart['source'] ? [
                'source' => $chart['source'],
                'name' => $chart['name'],
                'url' => 'api.php?' . http_build_query(['action' => 'sizechart_image', 'b' => $b, 'm' => $m, 'v' => $chart['t']]),
            ] + (isset($chart['odoo_error']) ? ['odoo_error' => $chart['odoo_error']] : [])
              : ['source' => null] + (isset($chart['odoo_error']) ? ['odoo_error' => $chart['odoo_error']] : []));

        case 'sizechart_image':
            [$b, $m] = productKey($_GET);
            $chart = sizeChartImage($ftp, $cfg, $b, $m, false);
            if (empty($chart['source']) || empty($chart['file']) || !is_file($chart['file'])) fail(404, 'Keine Größentabelle');
            sendFile($chart['file'], null);

        case 'sizechart_suggest':
            // PDF-Größentabellen serverseitig lesen (braucht pdftotext); Bilder liest der Browser per Texterkennung
            [$b, $m] = productKey($_GET);
            json(['sizes' => sizesFromPdf($ftp, $b, $m)]);

        case 'sizechart_parse':
            $text = (string)(body()['text'] ?? '');
            json(['sizes' => SizeChart::parseHalfChest(mb_substr($text, 0, 20000))]);

        case 'sizechart_save':
            $body = body();
            [$b, $m] = productKey($body);
            $sizes = [];
            foreach ((array)($body['sizes'] ?? []) as $s => $v) {
                $v = (float)$v;
                if ($v > 0) $sizes[SizeChart::norm((string)$s)] = $v;
            }
            updateJson('sizecharts.json', fn($all) => array_replace($all, ["$b|$m" => $sizes]));
            json(['ok' => true]);

        case 'calibration_save':
            // Schulter-/Kragen-/Brustpunkte pro Bild speichern
            $body = body();
            $key = preg_replace('/[^a-z0-9_:-]/i', '', (string)($body['key'] ?? ''));
            if (!$key) fail(400, 'Schlüssel fehlt');
            updateJson('calibration.json', fn($all) => array_replace($all, [$key => $body['points'] ?? null]));
            json(['ok' => true]);

        case 'back_upload':
            [$b, $m] = productKey($_POST);
            $colour = (string)($_POST['colour'] ?? '');
            if ($colour === '' || empty($_FILES['file']['tmp_name'])) fail(400, 'Datei fehlt');
            $mime = detectMime($_FILES['file']['tmp_name']);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) fail(400, 'Nur JPG, PNG oder WebP');
            move_uploaded_file($_FILES['file']['tmp_name'], DATA . '/backs/' . slug("$b|$m|$colour") . '.img');
            json(['ok' => true]);

        case 'odoo_order':
            // Angebot zur eingegebenen Nummer: Kunde und Status zur Kontrolle vor dem Anhängen
            $odoo = odooOrFail($cfg);
            $order = $odoo->findOrder((string)($_GET['ref'] ?? ''));
            if (!$order) fail(404, 'Kein Angebot mit dieser Nummer in Odoo gefunden');
            json(publicOrder($order, $cfg));

        case 'odoo_attach':
            // Freigabe-PDF (und PNGs) ans Angebot hängen; optional als Seite ins Angebots-PDF
            $odoo = odooOrFail($cfg);
            $order = $odoo->findOrder((string)($_POST['ref'] ?? ''));
            if (!$order) fail(404, 'Kein Angebot mit dieser Nummer in Odoo gefunden');
            $files = [];
            $pdf = null;
            foreach (['pdf', 'png_front', 'png_back'] as $field) {
                $f = $_FILES[$field] ?? null;
                if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                if ($f['error'] !== UPLOAD_ERR_OK) fail(400, 'Datei zu groß oder unvollständig übertragen');
                $mime = detectMime($f['tmp_name']);
                if ($mime !== ($field === 'pdf' ? 'application/pdf' : 'image/png')) fail(400, 'Ungültiger Dateityp');
                $name = safeFileName((string)$f['name'], $field === 'pdf' ? 'pdf' : 'png');
                $files[] = ['name' => $name, 'mimetype' => $mime, 'data' => (string)file_get_contents($f['tmp_name'])];
                if ($field === 'pdf') $pdf = end($files);
            }
            if (!$pdf) fail(400, 'Freigabe-PDF fehlt');
            $inQuote = !empty($_POST['in_quote']) && ($cfg['odoo']['quote_pdf'] ?? true);
            $article = mb_substr(trim((string)($_POST['article'] ?? '')), 0, 200);
            $key = slug(mb_substr((string)($_POST['key'] ?? $pdf['name']), 0, 120)) ?: 'mockup';
            $note = 'Mockup aus dem Mockup-Generator' . ($article !== '' ? ": $article" : '')
                . ($inQuote ? ' (als Seite im Angebots-PDF eingefügt)' : '');
            $res = $odoo->attachToOrder($order, $files, $note, $inQuote ? [
                'name' => 'Mockup ' . ($article !== '' ? $article : $order['name']) . '.pdf',
                'data' => $pdf['data'],
                'key' => $key,
            ] : null);
            try { $odoo->archiveOldQuoteDocs(); } catch (Throwable $e) { /* Aufräumen ist optional */ }
            $url = rtrim((string)$cfg['odoo']['url'], '/') . '/odoo/sale.order/' . $order['id'];
            json(publicOrder($order, $cfg) + [
                'ok' => true,
                'files' => count($files),
                'in_quote' => (bool)$res['quote_document'],
                'replaced' => $res['quote_document_replaced'],
                'url' => $url,
            ]);

        default:
            fail(400, 'Unbekannte Aktion');
    }
} catch (HttpError $e) {
    fail($e->status, $e->getMessage());
} catch (Throwable $e) {
    fail(500, $e->getMessage());
}

// -------------------------------------------------------------------------

/**
 * CI für das Freigabe-PDF: Werte aus config.php, fehlende Werte aus dem stick.at-Standard.
 * Die alten Platzhalterfarben aus früheren config.sample.php gelten als nicht gesetzt.
 */
function ciConfig(array $cfg): array
{
    $defaults = [
        'company'   => 'stick.at',
        'web'       => 'https://stick.at',
        'email'     => 'info@stick.at',
        'phone'     => '+43 1 803 80 55',
        'color'     => '#0a2d40',   // Navy aus dem Logo (Schrift "stick")
        'accent'    => '#4897b9',   // Blau der Homepage (".at", Buttons)
        'muted'     => '#f4fdfd',   // helles Aqua der Homepage (Flächen)
        'logo_file' => 'assets/stickat-logo.png',
        // Fußzeile wie in den Odoo-Belegen (Angebot/Rechnung), je Spalte eine Liste von Zeilen
        'footer' => [
            ['info@stick.at', 'https://stick.at', '+43 1 803 80 55'],
            ['USt: ATU43365309'],
            ['Dirmhirngasse 106-108, Top2', '1230 Wien', 'Österreich'],
            ['Oberbank AG', 'IBAN: AT85 1500 0041 1101 5139', 'BIC: OBKLAT2L'],
        ],
    ];
    $ci = array_filter($cfg['ci'] ?? [], fn($v) => $v !== '' && $v !== null && $v !== []);
    if (strtolower($ci['color'] ?? '') === '#1a1a1a') unset($ci['color']);
    if (strtolower($ci['accent'] ?? '') === '#c8102e') unset($ci['accent']);
    if (($ci['web'] ?? '') === 'www.stick.at') unset($ci['web']);
    return $ci + $defaults;
}

function odooOrFail(array $cfg): OdooClient
{
    if (!OdooClient::configured($cfg['odoo'] ?? [])) fail(400, 'Odoo ist nicht eingerichtet (config.php, Abschnitt odoo)');
    return new OdooClient($cfg['odoo']);
}

/** Angebot für die Anzeige im Browser; gibt an, ob Odoo Zusatzseiten ins PDF übernimmt. */
function publicOrder(array $o, array $cfg): array
{
    $labels = ['draft' => 'Angebot', 'sent' => 'Angebot gesendet', 'sale' => 'Auftrag', 'cancel' => 'Storniert'];
    return [
        'id' => $o['id'],
        'name' => $o['name'],
        'partner' => $o['partner'],
        'state' => $o['state'],
        'state_label' => $labels[$o['state']] ?? $o['state'],
        // Odoo hängt Zusatzseiten nur an Angebote an, nicht an bestätigte Aufträge
        'quote_pdf_possible' => in_array($o['state'], ['draft', 'sent'], true),
    ];
}

/** Dateiname aus dem Browser: nur harmlose Zeichen, feste Endung. */
function safeFileName(string $name, string $ext): string
{
    $base = preg_replace('/\.[a-z0-9]+$/i', '', basename($name));
    $base = trim(preg_replace('/[^\p{L}\p{N} ._()+-]+/u', '_', $base), ' ._') ?: 'mockup';
    return mb_substr($base, 0, 120) . '.' . $ext;
}

function body(): array { return json_decode(file_get_contents('php://input'), true) ?: []; }

function json($data): never
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(int $code, string $msg): never
{
    http_response_code($code);
    json(['error' => $msg]);
}
