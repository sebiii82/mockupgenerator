<?php
/**
 * Schlanker Odoo-Zugriff über JSON-RPC (nur lesend), Anmeldung mit API-Schlüssel.
 * Wird für die Größentabelle des Artikels (Produktdokument am Produkt) verwendet.
 */
class OdooClient
{
    private ?int $uid = null;

    public function __construct(private array $cfg)
    {
    }

    public static function configured(array $cfg): bool
    {
        return !empty($cfg['url']) && !empty($cfg['db']) && !empty($cfg['login']) && !empty($cfg['api_key']);
    }

    /** @return array<int,array<string,mixed>> */
    public function searchRead(string $model, array $domain, array $fields, int $limit = 0): array
    {
        return $this->call('object', 'execute_kw', [
            $this->cfg['db'], $this->uid(), $this->cfg['api_key'],
            $model, 'search_read', [$domain], ['fields' => $fields, 'limit' => $limit],
        ]) ?: [];
    }

    /** @return array<int,array<string,mixed>> */
    public function read(string $model, array $ids, array $fields): array
    {
        if (!$ids) return [];
        return $this->call('object', 'execute_kw', [
            $this->cfg['db'], $this->uid(), $this->cfg['api_key'],
            $model, 'read', [array_values($ids)], ['fields' => $fields],
        ]) ?: [];
    }

    /**
     * Größentabelle zu Marke/Modell: sucht das Produkt "Marke | Modell - …" und dessen Produktdokumente.
     * @return array{name:string,mimetype:string,data:string}|null
     */
    public function sizeChart(string $brand, string $model): ?array
    {
        $products = $this->searchRead('product.template',
            ['|', ['name', '=ilike', "$brand | $model -%"], ['name', '=ilike', "%| $model -%"]],
            ['name', 'product_document_ids'], 10);
        // exakte Marke zuerst
        usort($products, fn($a, $b) => (int)!self::startsWithBrand($a['name'], $brand) <=> (int)!self::startsWithBrand($b['name'], $brand));
        foreach ($products as $p) {
            $docs = $this->read('product.document', $p['product_document_ids'] ?? [], ['id', 'name', 'mimetype', 'ir_attachment_id']);
            $doc = self::pickChart($docs);
            if (!$doc) continue;
            $data = $this->attachmentData((int)$doc['ir_attachment_id'][0], (int)$doc['id']);
            if ($data) return ['name' => (string)$doc['name'], 'mimetype' => (string)$doc['mimetype'], 'data' => $data];
        }
        return null;
    }

    /** Dateiinhalt: Standard ist ir.attachment.datas (Base64), sonst das Feld raw am Produktdokument. */
    private function attachmentData(int $attachmentId, int $documentId): ?string
    {
        try {
            $att = $this->read('ir.attachment', [$attachmentId], ['datas']);
            $data = base64_decode((string)($att[0]['datas'] ?? ''), true);
            if ($data) return $data;
        } catch (RuntimeException $e) {
            // manche Odoo-Versionen geben datas nicht frei; dann raw versuchen
        }
        $doc = $this->read('product.document', [$documentId], ['raw']);
        $raw = (string)($doc[0]['raw'] ?? '');
        if ($raw === '') return null;
        $dec = base64_decode($raw, true);
        return $dec !== false ? $dec : $raw;
    }

    /** Bevorzugt Dokumente, die nach Größentabelle heißen, und Bilder vor PDFs. */
    public static function pickChart(array $docs): ?array
    {
        $docs = array_values(array_filter($docs, fn($d) => !empty($d['ir_attachment_id'])
            && preg_match('#^(image/(jpeg|png|webp)|application/pdf)$#', (string)($d['mimetype'] ?? ''))));
        if (!$docs) return null;
        $score = function ($d) {
            $s = preg_match('/gr(ö|oe|o)(ß|ss)entabelle|size\s*(chart|guide)|ma(ß|ss)tabelle|\bGT\d/iu', (string)$d['name']) ? 0 : 2;
            return $s + (str_starts_with((string)$d['mimetype'], 'image/') ? 0 : 1);
        };
        usort($docs, fn($a, $b) => $score($a) <=> $score($b));
        return $docs[0];
    }

    private static function startsWithBrand(string $name, string $brand): bool
    {
        return mb_strtolower(trim(explode('|', $name)[0])) === mb_strtolower(trim($brand));
    }

    private function uid(): int
    {
        if ($this->uid === null) {
            $uid = $this->call('common', 'authenticate', [$this->cfg['db'], $this->cfg['login'], $this->cfg['api_key'], []]);
            if (!$uid) throw new RuntimeException('Odoo-Anmeldung fehlgeschlagen (Datenbank, Benutzer oder API-Schlüssel prüfen)');
            $this->uid = (int)$uid;
        }
        return $this->uid;
    }

    private function call(string $service, string $method, array $args)
    {
        $payload = json_encode(['jsonrpc' => '2.0', 'method' => 'call', 'id' => 1,
            'params' => ['service' => $service, 'method' => $method, 'args' => $args]]);
        $url = rtrim((string)$this->cfg['url'], '/') . '/jsonrpc';
        $raw = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8]);
            $raw = curl_exec($ch);
            curl_close($ch);
        } else {
            $raw = @file_get_contents($url, false, stream_context_create(['http' => [
                'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $payload, 'timeout' => 20]]));
        }
        if ($raw === false) throw new RuntimeException('Odoo nicht erreichbar');
        $res = json_decode((string)$raw, true);
        if (isset($res['error'])) {
            throw new RuntimeException('Odoo: ' . ($res['error']['data']['message'] ?? $res['error']['message'] ?? 'Fehler'));
        }
        return $res['result'] ?? null;
    }
}
