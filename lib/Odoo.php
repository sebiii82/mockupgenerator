<?php
/**
 * Minimaler, nur lesender Odoo-Client über JSON-RPC.
 * Schreibende Methoden sind bewusst gesperrt.
 */
class Odoo
{
    private const READ_METHODS = ['search_read', 'read', 'search_count', 'search', 'fields_get'];

    private string $url;
    private string $db;
    private string $login;
    private string $key;
    private ?int $companyId;
    private ?int $uid = null;

    public function __construct(array $cfg)
    {
        $this->url = rtrim($cfg['url'], '/');
        $this->db = $cfg['db'];
        $this->login = $cfg['login'];
        $this->key = $cfg['api_key'];
        $this->companyId = $cfg['company_id'] ?? null;
    }

    private function rpc(string $service, string $method, array $args)
    {
        $payload = json_encode([
            'jsonrpc' => '2.0',
            'method'  => 'call',
            'params'  => ['service' => $service, 'method' => $method, 'args' => $args],
            'id'      => random_int(1, 1 << 30),
        ]);
        $ch = curl_init($this->url . '/jsonrpc');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            throw new RuntimeException('Odoo nicht erreichbar: ' . curl_error($ch));
        }
        curl_close($ch);
        $res = json_decode($raw, true);
        if (!is_array($res)) {
            throw new RuntimeException('Ungültige Antwort von Odoo');
        }
        if (isset($res['error'])) {
            $msg = $res['error']['data']['message'] ?? $res['error']['message'] ?? 'Odoo-Fehler';
            throw new RuntimeException($msg);
        }
        return $res['result'];
    }

    private function uid(): int
    {
        if ($this->uid === null) {
            $uid = $this->rpc('common', 'login', [$this->db, $this->login, $this->key]);
            if (!$uid) {
                throw new RuntimeException('Odoo-Anmeldung fehlgeschlagen (Datenbank, Login oder API-Key prüfen)');
            }
            $this->uid = (int)$uid;
        }
        return $this->uid;
    }

    public function call(string $model, string $method, array $args = [], array $kwargs = [])
    {
        if (!in_array($method, self::READ_METHODS, true)) {
            throw new RuntimeException("Methode $method ist gesperrt (nur Lesezugriff)");
        }
        if ($this->companyId) {
            $kwargs['context'] = ($kwargs['context'] ?? []) + ['allowed_company_ids' => [$this->companyId]];
        }
        return $this->rpc('object', 'execute_kw', [$this->db, $this->uid(), $this->key, $model, $method, $args, (object)$kwargs]);
    }

    public function searchRead(string $model, array $domain, array $fields, int $limit = 0, string $order = ''): array
    {
        $kw = ['fields' => $fields];
        if ($limit) $kw['limit'] = $limit;
        if ($order) $kw['order'] = $order;
        return $this->call($model, 'search_read', [$domain], $kw);
    }

    public function read(string $model, array $ids, array $fields): array
    {
        if (!$ids) return [];
        return $this->call($model, 'read', [$ids], ['fields' => $fields]);
    }
}
