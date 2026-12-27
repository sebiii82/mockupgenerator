<?php
declare(strict_types=1);
/** MCP-Endpunkt (Streamable HTTP), Beschreibung in docs/SCHNITTSTELLE.md. */
require __DIR__ . '/lib/endpoint.php';
require __DIR__ . '/lib/McpServer.php';

try {
    $cfg = loadConfig();
    // Schutz vor DNS-Rebinding (Vorgabe im MCP-Standard): Browser-Anfragen nur von bekannten Seiten
    $origin = strtolower((string)parse_url((string)($_SERVER['HTTP_ORIGIN'] ?? ''), PHP_URL_HOST));
    if (isset($_SERVER['HTTP_ORIGIN']) && $origin !== parse_url(baseUrl($cfg), PHP_URL_HOST)
        && !preg_match('/(^|\.)(lovable\.dev|lovable\.app|claude\.ai)$/', $origin)) {
        throw new HttpError(403, 'Herkunft nicht erlaubt', 'herkunft');
    }
    $keyName = MockupService::authenticate($cfg, $_SERVER);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJson(405, McpServer::error(null, -32600, 'Nur POST'), ['Allow: POST']);
    }
    $server = new McpServer(new MockupService($cfg, baseUrl($cfg)), $keyName);
    [$status, $response] = $server->handle((string)file_get_contents('php://input'), $_SERVER);
    if ($response === null) {
        http_response_code($status);
        exit;
    }
    sendJson($status, $response);
} catch (Throwable $e) {
    if (!$e instanceof HttpError) $e = internalError($e);
    sendJson($e->status, ['jsonrpc' => '2.0', 'error' => ['code' => -32000, 'message' => $e->getMessage()]],
        $e->status === 401 ? ['WWW-Authenticate: Bearer'] : []);
}
