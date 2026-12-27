<?php
declare(strict_types=1);
/**
 * Gemeinsame Funktionen für die Web-App (api.php) und die Schnittstelle (rest.php, mcp.php).
 */
require_once __DIR__ . '/SizeChart.php';
require_once __DIR__ . '/CottonClassicsFtp.php';
require_once __DIR__ . '/OdooClient.php';

defined('DATA') || define('DATA', dirname(__DIR__) . '/data');
foreach (['cache', 'backs'] as $dir) {
    if (!is_dir(DATA . "/$dir")) @mkdir(DATA . "/$dir", 0775, true);
}

/** Fehler mit HTTP-Status; $errorCode ist die maschinenlesbare Kennung in der REST-API. */
class HttpError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly string $errorCode = 'fehler', public readonly array $details = [])
    {
        parent::__construct($message);
    }
}

/** Positionsregeln aus config.php, ergänzt um später hinzugekommene Werte. */
function placementRules(array $cfg): array
{
    return $cfg['rules'] + ['armpit_clearance_cm' => 2.5];
}

/** Marke und Modell aus der Anfrage, als Ordnernamen geprüft. */
function productKey(array $src): array
{
    $b = trim((string)($src['b'] ?? ''));
    $m = trim((string)($src['m'] ?? ''));
    foreach ([$b, $m] as $v) {
        if ($v === '' || str_contains($v, '/') || str_contains($v, '\\') || str_contains($v, '..') || preg_match('/[\x00-\x1f]/', $v)) {
            throw new HttpError(400, 'Ungültiger Artikel');
        }
    }
    return [$b, $m];
}

/** Katalog aller Marken/Modelle auf dem FTP (Ordnerliste, eine Woche zwischengespeichert). */
function catalog(CottonClassicsFtp $ftp, bool $refresh): array
{
    $file = DATA . '/catalog.json';
    $cat = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    if ($refresh || empty($cat['items']) || ($cat['built'] ?? 0) < time() - 7 * 86400) {
        @set_time_limit(300);
        $items = [];
        foreach ($ftp->listBrands() as $brand) {
            foreach ($ftp->listModels($brand) as $model) $items[] = ['b' => $brand, 'm' => $model];
        }
        if ($items) {
            $cat = ['built' => time(), 'items' => $items];
            file_put_contents($file, json_encode($cat, JSON_UNESCAPED_UNICODE));
        }
    }
    $cat['names'] = readJson('names.json');
    $cat['items'] = $cat['items'] ?? [];
    return $cat;
}

/** Treffer im Katalog über Marke, Modell und Name; exakte Modellnummer zuerst. */
function searchCatalog(array $catalog, string $q): array
{
    $q = mb_strtolower($q);
    $words = preg_split('/\s+/', $q);
    $hits = [];
    foreach ($catalog['items'] as $it) {
        $hay = mb_strtolower($it['b'] . ' ' . $it['m'] . ' ' . ($catalog['names'][$it['b'] . '|' . $it['m']] ?? ''));
        foreach ($words as $w) if (!str_contains($hay, $w)) continue 2;
        // exakte Modellnummer nach oben
        $score = (mb_strtolower($it['m']) === $q ? 0 : 1);
        $hits[] = [$score, $it];
        if (count($hits) > 400) break;
    }
    usort($hits, fn($a, $b) => $a[0] <=> $b[0] ?: strnatcasecmp($a[1]['b'] . $a[1]['m'], $b[1]['b'] . $b[1]['m']));
    return array_map(fn($h) => [
        'b' => $h[1]['b'], 'm' => $h[1]['m'],
        'name' => $catalog['names'][$h[1]['b'] . '|' . $h[1]['m']] ?? '',
    ], array_slice($hits, 0, 50));
}

function fetchCached(CottonClassicsFtp $ftp, string $remote): string
{
    $local = DATA . '/cache/file_' . md5($remote);
    if (!is_file($local) && !$ftp->download($remote, $local)) throw new HttpError(502, 'Datei konnte nicht vom FTP geladen werden');
    return $local;
}

/**
 * Größentabelle des Artikels als Bild (PDF wird mit pdftoppm in PNG umgewandelt).
 * Quelle: Odoo-Produktdokument, sonst der FTP-Ordner Groessentabelle. Ein Tag zwischengespeichert.
 * @return array{t:int,source:?string,name?:string,file?:string,odoo_error?:string}
 */
function sizeChartImage(CottonClassicsFtp $ftp, array $cfg, string $b, string $m, bool $refresh): array
{
    $key = md5("$b|$m");
    $metaFile = DATA . "/cache/chart_$key.json";
    $meta = is_file($metaFile) ? json_decode((string)file_get_contents($metaFile), true) : null;
    if ($refresh || !$meta || ($meta['t'] ?? 0) < time() - 86400 || (!empty($meta['file']) && !is_file($meta['file']))) {
        $meta = ['t' => time(), 'source' => null];
        if (OdooClient::configured($cfg['odoo'] ?? [])) {
            try {
                $doc = (new OdooClient($cfg['odoo']))->sizeChart($b, $m);
                if ($doc) {
                    $raw = DATA . "/cache/chart_{$key}_odoo";
                    file_put_contents($raw, $doc['data']);
                    if ($img = chartToImage($raw)) $meta = ['source' => 'Odoo', 'name' => $doc['name'], 'file' => $img] + $meta;
                }
            } catch (Throwable $e) {
                $meta['odoo_error'] = $e->getMessage();
                $meta['t'] = time() - 86400 + 300; // bei Fehler in 5 Minuten neu versuchen
            }
        }
        if (!$meta['source']) {
            foreach ($ftp->sizeChartFiles($b, $m) as $r) {
                $local = DATA . '/cache/file_' . md5($r);
                if (!is_file($local) && !$ftp->download($r, $local)) continue;
                if ($img = chartToImage($local)) {
                    $meta = ['source' => 'Cotton Classics', 'name' => CottonClassicsFtp::utf8(basename($r)), 'file' => $img] + $meta;
                    break;
                }
            }
        }
        file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));
    }
    return $meta;
}

function chartToImage(string $file): ?string
{
    $mime = detectMime($file);
    if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) return $file;
    if ($mime !== 'application/pdf' || !function_exists('shell_exec') || !trim((string)@shell_exec('command -v pdftoppm'))) return null;
    $out = $file . '_p1';
    @shell_exec('pdftoppm -png -r 130 -f 1 -l 1 -singlefile ' . escapeshellarg($file) . ' ' . escapeshellarg($out) . ' 2>/dev/null');
    return is_file("$out.png") ? "$out.png" : null;
}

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

function sendFile(string $f, ?string $mime): never
{
    header('Content-Type: ' . ($mime ?? detectMime($f)));
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($f);
    exit;
}

/** Lokaler Pfad des Packshots (front | back). Ein hochgeladenes Rückenbild hat Vorrang. */
function packshotFile(CottonClassicsFtp $ftp, string $b, string $m, string $colour, string $view): string
{
    if ($view === 'back') {
        $up = DATA . '/backs/' . slug("$b|$m|$colour") . '.img';
        if (is_file($up)) return $up;
    }
    $remote = $ftp->findPackshot($b, $m, $colour, $view);
    if (!$remote) {
        throw new HttpError(404, $view === 'back' ? 'Keine Rückenansicht vorhanden' : 'Kein Packshot vorhanden', 'bild_fehlt');
    }
    return fetchCached($ftp, $remote);
}

/** Halbe Brustweiten aus einer PDF-Größentabelle am FTP (braucht pdftotext). */
function sizesFromPdf(CottonClassicsFtp $ftp, string $b, string $m): array
{
    if (!function_exists('shell_exec') || !trim((string)@shell_exec('command -v pdftotext'))) return [];
    foreach ($ftp->sizeChartFiles($b, $m) as $r) {
        if (!preg_match('/\.pdf$/i', $r)) continue;
        $text = (string)shell_exec('pdftotext -layout ' . escapeshellarg(fetchCached($ftp, $r)) . ' - 2>/dev/null');
        if ($sizes = SizeChart::parseHalfChest($text)) return $sizes;
    }
    return [];
}
