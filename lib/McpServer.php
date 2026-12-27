<?php
declare(strict_types=1);
/**
 * MCP-Server ohne Sitzungen. Spricht zwei Protokollgenerationen:
 *  - ab 2026-07-28: jede Anfrage trägt Version und Metadaten selbst (_meta und Mcp-Header)
 *  - 2025-06-18 und 2025-11-25: Start mit "initialize"
 */
class McpServer
{
    private const MODERN = '2026-07-28';
    private const LEGACY = ['2025-11-25', '2025-06-18'];
    private const META = 'io.modelcontextprotocol/';
    private const INFO = ['name' => 'stickat-mockup-generator', 'title' => 'stick.at Mockup-Generator', 'version' => '1.0.0'];
    private const INSTRUCTIONS = 'Erstellt maßstabsgetreue Mockups: Logos auf Textilien aus dem Sortiment von Cotton Classics. '
        . 'Ablauf: artikel_suchen, dann artikel_details (Farben und Größen), dann mockup_erstellen. '
        . 'Fehlt die Maßtabelle, mit groessentabelle_ansehen die halbe Brustweite der Größe ablesen und als halbe_brustweite_cm mitgeben.';

    public function __construct(private MockupService $service, private string $keyName)
    {
    }

    /** @return array{int,?array} HTTP-Status und Antwort (null = kein Inhalt) */
    public function handle(string $raw, array $server): array
    {
        $msg = json_decode($raw, true);
        if (!is_array($msg)) return [400, self::error(null, -32700, 'Ungültiges JSON')];
        $method = $msg['method'] ?? null;
        $id = $msg['id'] ?? null;
        if (array_is_list($msg) || ($msg['jsonrpc'] ?? '') !== '2.0' || !is_string($method) || !($id === null || is_string($id) || is_int($id))) {
            return [400, self::error(null, -32600, 'Ungültige Anfrage')];
        }
        if (!array_key_exists('id', $msg)) return [202, null]; // Benachrichtigung
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

        $metaVersion = $params['_meta'][self::META . 'protocolVersion'] ?? null;
        $headVersion = $server['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
        $version = $metaVersion ?? $headVersion;
        $modern = $metaVersion !== null || $headVersion === self::MODERN;
        if ($version !== null && $method !== 'initialize' && !in_array($version, $modern ? [self::MODERN] : self::LEGACY, true)) {
            return [400, self::error($id, -32022, 'Unsupported protocol version', [
                'supported' => [self::MODERN, ...self::LEGACY], 'requested' => $version,
            ])];
        }
        if ($modern && ($problem = self::headerMismatch($method, $params, $metaVersion, $server))) {
            return [400, self::error($id, -32020, "Header mismatch: $problem")];
        }

        $result = match (true) {
            $method === 'tools/list' => ['tools' => self::tools()] + ($modern ? ['ttlMs' => 3600000, 'cacheScope' => 'private'] : []),
            $method === 'tools/call' => $this->callTool($params),
            $modern && $method === 'server/discover' => [
                'supportedVersions' => [self::MODERN, ...self::LEGACY],
                'capabilities' => ['tools' => new stdClass()],
                'instructions' => self::INSTRUCTIONS,
                'ttlMs' => 3600000, 'cacheScope' => 'private',
            ],
            !$modern && $method === 'initialize' => [
                'protocolVersion' => in_array($params['protocolVersion'] ?? '', self::LEGACY, true) ? $params['protocolVersion'] : self::LEGACY[0],
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => self::INFO,
                'instructions' => self::INSTRUCTIONS,
            ],
            !$modern && $method === 'ping' => new stdClass(),
            default => null,
        };
        if ($result === null) {
            return $method === 'tools/call'
                ? [200, self::error($id, -32602, 'Unknown tool: ' . (is_string($params['name'] ?? null) ? $params['name'] : ''))]
                : [$modern ? 404 : 200, self::error($id, -32601, "Method not found: $method")];
        }
        if ($modern) $result = ['resultType' => 'complete'] + $result + ['_meta' => [self::META . 'serverInfo' => self::INFO]];
        return [200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]];
    }

    public static function error(string|int|null $id, int $code, string $message, ?array $data = null): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message] + ($data ? ['data' => $data] : [])];
    }

    /** Ab 2026-07-28 müssen die Header zum Inhalt passen. */
    private static function headerMismatch(string $method, array $params, ?string $metaVersion, array $server): ?string
    {
        if (($server['HTTP_MCP_PROTOCOL_VERSION'] ?? null) !== $metaVersion) return 'MCP-Protocol-Version';
        if (($server['HTTP_MCP_METHOD'] ?? null) !== $method) return 'Mcp-Method';
        if ($method === 'tools/call') {
            $name = $server['HTTP_MCP_NAME'] ?? null;
            if ($name !== null && preg_match('/^=\?base64\?(.*)\?=$/', $name, $m)) $name = base64_decode($m[1], true);
            if ($name !== ($params['name'] ?? null)) return 'Mcp-Name';
        }
        return null;
    }

    private function callTool(array $params): ?array
    {
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        try {
            switch ($params['name'] ?? null) {
                case 'artikel_suchen':
                    return self::result($this->service->searchArticles(is_scalar($args['suche'] ?? '') ? (string)($args['suche'] ?? '') : ''));
                case 'artikel_details':
                    return self::result($this->service->article($args));
                case 'groessentabelle_ansehen':
                    $chart = $this->service->sizeChart($args);
                    return self::result(['datei' => $chart['name']], [[$chart['file'], $chart['mime']]]);
                case 'mockup_erstellen':
                    $this->service->rateLimit($this->keyName);
                    $r = $this->service->createMockup($args);
                    return self::result($r, array_map(static fn($b) => [MockupService::mockupFile($b['id']), 'image/png'], $r['bilder']));
            }
            return null;
        } catch (Throwable $e) {
            // als Werkzeug-Fehler melden, damit das Modell die Eingabe korrigieren kann
            if (!$e instanceof HttpError) $e = internalError($e);
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        }
    }

    /** @param array<int,array{string,string}> $images Dateien, die das Modell sehen soll */
    private static function result(array $data, array $images = []): array
    {
        $content = [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)]];
        foreach ($images as [$file, $mime]) {
            if (filesize($file) > 3 * 1024 * 1024) continue; // sehr große Bilder nur als Link
            $content[] = ['type' => 'image', 'data' => base64_encode((string)file_get_contents($file)), 'mimeType' => $mime];
        }
        return ['content' => $content, 'structuredContent' => $data, 'isError' => false];
    }

    private static function tools(): array
    {
        $article = [
            'marke' => ['type' => 'string', 'description' => 'Marke wie in artikel_suchen, z. B. "James & Nicholson". Darf fehlen, wenn das Modell eindeutig ist.'],
            'modell' => ['type' => 'string', 'description' => 'Modellnummer, z. B. "8010"'],
        ];
        // Alle Werkzeuge ändern keine bestehenden Daten; mockup_erstellen legt nur ein neues Bild mit Ablaufdatum ab
        $tool = static fn(string $name, string $title, string $description, array $props, array $required, bool $openWorld = false) => [
            'name' => $name, 'title' => $title, 'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false],
            'annotations' => ['title' => $title, 'readOnlyHint' => true, 'openWorldHint' => $openWorld],
        ];
        return [
            $tool('artikel_suchen', 'Artikel suchen', 'Sucht Textilien nach Marke, Modellnummer oder Name. Liefert Marke und Modell für die anderen Werkzeuge (höchstens 50 Treffer).',
                ['suche' => ['type' => 'string', 'minLength' => 2, 'description' => 'z. B. "8010" oder "nicholson polo"']], ['suche']),
            $tool('artikel_details', 'Farben und Größen', 'Zeigt Farben (mit Vorder- und Rückenbild) und die halbe Brustweite pro Größe.', $article, ['modell']),
            $tool('groessentabelle_ansehen', 'Größentabelle ansehen', 'Liefert die Größentabelle des Herstellers als Bild. Nur nötig, wenn artikel_details keine halbe Brustweite kennt.', $article, ['modell']),
            $tool('mockup_erstellen', 'Mockup erstellen', 'Setzt ein oder mehrere Logos maßstabsgetreu auf das Textil. Liefert je Ansicht ein PNG mit öffentlichem Link, der nach dem Datum in gueltig_bis abläuft. '
                . 'Für dauerhafte Verwendung das Bild herunterladen und selbst speichern.', $article + [
                'farbe' => ['type' => 'string', 'description' => 'Farbname genau wie in artikel_details, z. B. "navy"'],
                'groesse' => ['type' => 'string', 'description' => 'Größe, z. B. "M"', 'default' => 'M'],
                'logos' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 6, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'position' => ['type' => 'string', 'enum' => array_keys(MockupService::POSITIONEN), 'description' => 'Seiten vom Träger aus gesehen'],
                        'breite_cm' => ['type' => 'number', 'minimum' => 1, 'maximum' => 45, 'description' => 'Logobreite in cm. Üblich: Brust 8 bis 10, Rücken 25 bis 30.'],
                        'url' => ['type' => 'string', 'description' => 'Öffentliche https-Adresse des Logos (PNG mit transparentem Hintergrund, JPG oder WebP, kein SVG)'],
                        'base64' => ['type' => 'string', 'description' => 'Alternative zu url: Bilddatei als Base64'],
                    ],
                    'required' => ['position', 'breite_cm'], 'additionalProperties' => false,
                ]],
                'halbe_brustweite_cm' => ['type' => 'number', 'minimum' => 20, 'maximum' => 95, 'description' => 'Nur wenn artikel_details keine Werte kennt: halbe Brustweite dieser Größe aus der Größentabelle'],
            ], ['modell', 'farbe', 'logos'], true),
        ];
    }
}
