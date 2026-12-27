<?php
declare(strict_types=1);
/**
 * REST-API unter /v1/ (Umleitung in .htaccess), Beschreibung in docs/SCHNITTSTELLE.md.
 */
require __DIR__ . '/lib/endpoint.php';

try {
    $route = trim((string)($_GET['route'] ?? ''), '/');
    $method = $_SERVER['REQUEST_METHOD'];

    // Fertige Bilder: ohne Schlüssel abrufbar, damit der Link in Apps und E-Mails funktioniert. Der Name ist nicht erratbar.
    if (preg_match('#^mockups/([a-f0-9]+)\.png$#', $route, $mm) && in_array($method, ['GET', 'HEAD'], true)) {
        $file = MockupService::mockupFile($mm[1]);
        header('Access-Control-Allow-Origin: *');
        header('X-Robots-Tag: noindex');
        sendFile($file, 'image/png');
    }

    $cfg = loadConfig();
    $keyName = MockupService::authenticate($cfg, $_SERVER);
    $service = new MockupService($cfg, baseUrl($cfg));

    switch ("$method $route") {
        case 'GET status':
            sendJson(200, ['ok' => true, 'schluessel' => $keyName]);

        case 'GET artikel':
            sendJson(200, $service->searchArticles((string)($_GET['suche'] ?? '')));

        case 'GET artikel/details':
            sendJson(200, $service->article($_GET));

        case 'GET artikel/groessentabelle':
            $chart = $service->sizeChart($_GET);
            sendFile($chart['file'], $chart['mime']);

        case 'POST mockups':
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body)) throw new HttpError(400, 'Der Inhalt muss JSON sein', 'eingabe_ungueltig');
            $service->rateLimit($keyName);
            sendJson(201, $service->createMockup($body));

        default:
            throw new HttpError(404, "Unbekannter Aufruf: $method /v1/$route", 'nicht_gefunden');
    }
} catch (Throwable $e) {
    if (!$e instanceof HttpError) $e = internalError($e);
    sendJson($e->status, ['fehler' => ['code' => $e->errorCode, 'text' => $e->getMessage()] + $e->details],
        $e->status === 401 ? ['WWW-Authenticate: Bearer'] : []);
}
