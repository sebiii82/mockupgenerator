<?php
declare(strict_types=1);
/** Gemeinsamer Start der beiden Schnittstellen-Endpunkte rest.php und mcp.php. */
require_once __DIR__ . '/MockupService.php';

ini_set('display_errors', '0'); // Warnungen dürfen nicht in JSON oder Bilder geraten
set_time_limit(120);

function loadConfig(): array
{
    $f = dirname(__DIR__) . '/config.php';
    if (!is_file($f)) throw new HttpError(503, 'config.php fehlt', 'nicht_eingerichtet');
    return require $f;
}

/** Öffentliche Adresse der App, aus config.php oder aus der Anfrage. */
function baseUrl(array $cfg): string
{
    if (!empty($cfg['api']['base_url'])) return rtrim($cfg['api']['base_url'], '/');
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
}

function sendJson(int $status, mixed $data, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $h) header($h);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Unerwartete Fehler: Details nur ins Server-Log, nicht nach außen. */
function internalError(Throwable $e): HttpError
{
    error_log('Mockup-Schnittstelle: ' . $e);
    return new HttpError(500, 'Interner Fehler im Mockup-Generator', 'interner_fehler');
}
