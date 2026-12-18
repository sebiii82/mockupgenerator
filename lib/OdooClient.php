<?php
/**
 * Schlanker Odoo-Zugriff über JSON-RPC, Anmeldung mit API-Schlüssel.
 * Lesend: Größentabelle des Artikels (Produktdokument am Produkt).
 * Schreibend (nur auf Knopfdruck): Mockup ans Angebot hängen (Anhang im Chatter, optional Seite im Angebots-PDF).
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

    /** Beliebige Modellmethode aufrufen (create, write, message_post …). */
    public function execute(string $model, string $method, array $args, array $kwargs = [])
    {
        return $this->call('object', 'execute_kw', [
            $this->cfg['db'], $this->uid(), $this->cfg['api_key'], $model, $method, $args, (object)$kwargs,
        ]);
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

    /** Kennzeichen in der Beschreibung der Angebotsseiten, die der Mockup-Generator angelegt hat. */
    public const QUOTE_DOC_MARK = 'mockup-generator';

    /** Angebot/Auftrag über die Nummer (z. B. S01029) finden. */
    public function findOrder(string $ref): ?array
    {
        $ref = trim($ref);
        if ($ref === '') return null;
        $fields = ['name', 'partner_id', 'state', 'company_id'];
        $rows = $this->searchRead('sale.order', [['name', '=ilike', $ref]], $fields, 1);
        if (!$rows && preg_match('/^\d+$/', $ref)) {
            // nur die Zahl eingegeben: S0 + Nummer
            $rows = $this->searchRead('sale.order', [['name', '=ilike', 'S' . str_pad($ref, 5, '0', STR_PAD_LEFT)]], $fields, 1);
        }
        if (!$rows) return null;
        $o = $rows[0];
        return [
            'id' => (int)$o['id'],
            'name' => (string)$o['name'],
            'partner' => is_array($o['partner_id']) ? (string)$o['partner_id'][1] : '',
            'state' => (string)$o['state'],
            'company_id' => is_array($o['company_id']) ? (int)$o['company_id'][0] : null,
        ];
    }

    /**
     * Dateien als Anhang ans Angebot hängen und im Chatter als Notiz vermerken.
     * Optional wird das Freigabe-PDF als Seite „Nach dem Angebot“ ins Angebots-PDF übernommen (Odoo-Modul
     * sale_pdf_quote_builder). Eine frühere Version desselben Mockups (gleicher Schlüssel) wird dabei ersetzt.
     *
     * @param array<int,array{name:string,mimetype:string,data:string}> $files
     * @param array{name:string,data:string,key:string}|null $quotePdf
     * @return array{attachments:int[],quote_document:?int,quote_document_replaced:bool,message:?int}
     */
    public function attachToOrder(array $order, array $files, string $note, ?array $quotePdf = null): array
    {
        $orderId = (int)$order['id'];
        $attIds = [];
        foreach ($files as $f) {
            $attIds[] = (int)$this->execute('ir.attachment', 'create', [[
                'name' => $f['name'],
                'datas' => base64_encode($f['data']),
                'mimetype' => $f['mimetype'],
                'res_model' => 'sale.order',
                'res_id' => $orderId,
            ]]);
        }

        $docId = null;
        $replaced = false;
        if ($quotePdf) {
            $mark = self::quoteDocMark($orderId, $quotePdf['key']);
            $old = $this->searchRead('quotation.document', [['description', '=', $mark]], ['id'], 1);
            $vals = ['name' => $quotePdf['name'], 'datas' => base64_encode($quotePdf['data']), 'mimetype' => 'application/pdf'];
            if ($old) {
                $docId = (int)$old[0]['id'];
                $replaced = true;
                $this->execute('quotation.document', 'write', [[$docId], $vals]);
            } else {
                $docId = (int)$this->execute('quotation.document', 'create', [$vals + [
                    'document_type' => 'footer',
                    'description' => $mark,
                    'sequence' => 100,
                    'company_id' => $order['company_id'] ?? false,
                ]]);
            }
            $this->execute('sale.order', 'write', [[$orderId], ['quotation_document_ids' => [[4, $docId]]]]);
        }

        $msgId = $this->execute('sale.order', 'message_post', [[$orderId]], [
            'body' => $note,
            'message_type' => 'comment',
            'subtype_xmlid' => 'mail.mt_note',
            'attachment_ids' => $attIds,
        ]);
        return [
            'attachments' => $attIds,
            'quote_document' => $docId,
            'quote_document_replaced' => $replaced,
            'message' => is_array($msgId) ? (int)($msgId[0] ?? 0) : (int)$msgId,
        ];
    }

    /**
     * Angebotsseiten des Mockup-Generators archivieren, deren Angebot bestätigt oder storniert ist.
     * Odoo übernimmt Zusatzseiten nur ins PDF eines Angebots; so bleibt die Auswahl im Reiter
     * „Angebotsersteller“ der anderen Angebote kurz.
     */
    public function archiveOldQuoteDocs(): int
    {
        $docs = $this->searchRead('quotation.document', [['description', '=like', self::QUOTE_DOC_MARK . '|order:%']], ['id', 'description'], 500);
        $byOrder = [];
        foreach ($docs as $d) {
            if (preg_match('/\|order:(\d+)\|/', (string)$d['description'], $m)) $byOrder[(int)$m[1]][] = (int)$d['id'];
        }
        if (!$byOrder) return 0;
        $open = array_column($this->searchRead('sale.order',
            [['id', 'in', array_keys($byOrder)], ['state', 'in', ['draft', 'sent']]], ['id'], 0), 'id');
        $done = [];
        foreach ($byOrder as $oid => $ids) if (!in_array($oid, $open, true)) array_push($done, ...$ids);
        if ($done) $this->execute('quotation.document', 'write', [$done, ['active' => false]]);
        return count($done);
    }

    public static function quoteDocMark(int $orderId, string $key): string
    {
        return self::QUOTE_DOC_MARK . '|order:' . $orderId . '|' . $key;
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
