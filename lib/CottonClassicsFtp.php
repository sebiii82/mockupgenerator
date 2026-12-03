<?php
/**
 * Zugriff auf die Bilddatenbank von Cotton Classics (FTP), nur lesend.
 *
 * Aufbau (Stand 12/2026):
 *   /picture_db/LeserlicheDateinamen/Alle_72Dpi/{Marke}/{Modell}/Packshot/
 *       (PS) (02.8010) - Daiber 8010 [black heather] [Front] (1).jpg
 *       ... [Links] / [Rechts] / [Rücken]
 *   /picture_db/LeserlicheDateinamen/Alle_72Dpi/{Marke}/{Modell}/Groessentabelle/
 */
class CottonClassicsFtp
{
    public const VIEW_PATTERNS = [
        'front' => '(front|vorne)',
        'back'  => '(r(ü|ue|\x{00fc}|\xfc|u)cken|back|hinten)',
    ];

    private array $cfg;
    private string $cacheDir;
    /** @var resource|\FTP\Connection|null */
    private $conn = null;

    public function __construct(array $cfg, string $cacheDir)
    {
        $this->cfg = $cfg + ['port' => 21, 'base_dir' => '/picture_db/LeserlicheDateinamen/Alle_72Dpi', 'ssl' => false];
        $this->cacheDir = $cacheDir;
    }

    public function __destruct()
    {
        if ($this->conn) @ftp_close($this->conn);
    }

    /** Modellnummer aus dem Odoo-Namen ("Daiber | 8010 - Herren ..." -> "8010"), sonst Hersteller-Artikelnummer. */
    public static function modelFromName(string $name, string $sku = ''): string
    {
        $name = preg_replace('/^\[[^\]]*\]\s*/', '', $name);
        if (preg_match('/\|\s*([A-Za-z0-9.\-\/]+?)\s+-\s/u', $name, $m)) return $m[1];
        return $sku;
    }

    /** Passende Datei für Farbe und Ansicht aus einer Dateiliste wählen. */
    public static function matchPackshot(array $files, string $colour, string $view): ?string
    {
        $viewRe = self::VIEW_PATTERNS[$view] ?? null;
        if (!$viewRe) return null;
        $c = preg_quote(mb_strtolower(trim($colour)), '/');
        $re = '/\[\s*' . $c . '\s*\]\s*\[\s*' . $viewRe . '\s*\]/iu';
        $hits = [];
        foreach ($files as $f) {
            $base = basename($f);
            if (!preg_match('/\.(jpe?g|png|webp)$/i', $base)) continue;
            // Umlaute können je nach Server als UTF-8 oder Latin-1 kommen
            $utf = mb_check_encoding($base, 'UTF-8') ? $base : mb_convert_encoding($base, 'UTF-8', 'ISO-8859-1');
            if (preg_match($re, mb_strtolower($utf))) $hits[] = $f;
        }
        if (!$hits) return null;
        sort($hits, SORT_NATURAL); // "(1)" vor "(2)"
        return $hits[0];
    }

    public function findPackshot(string $brand, string $model, string $colour, string $view): ?string
    {
        if ($brand === '' || $model === '') return null;
        $dir = $this->path($brand, $model, 'Packshot');
        return self::matchPackshot($this->listDir($dir), $colour, $view);
    }

    /** Dateien im Ordner Groessentabelle */
    public function sizeChartFiles(string $brand, string $model): array
    {
        if ($brand === '' || $model === '') return [];
        return $this->listDir($this->path($brand, $model, 'Groessentabelle'));
    }

    public function download(string $remote, string $local): bool
    {
        $c = $this->connect();
        if (!$c) return false;
        $tmp = $local . '.part';
        $ok = @ftp_get($c, $tmp, $remote, FTP_BINARY);
        if ($ok) rename($tmp, $local); else @unlink($tmp);
        return $ok;
    }

    private function path(string $brand, string $model, string $sub): string
    {
        return rtrim($this->cfg['base_dir'], '/') . '/' . $brand . '/' . $model . '/' . $sub;
    }

    private function listDir(string $dir): array
    {
        $cache = $this->cacheDir . '/ftp_' . md5($dir) . '.json';
        if (is_file($cache)) {
            $list = json_decode((string)file_get_contents($cache), true) ?: [];
            // gefüllte Listen einen Tag, leere nur eine Stunde merken (Ordner kann später befüllt werden)
            if (filemtime($cache) > time() - ($list ? 86400 : 3600)) return $list;
        }
        $c = $this->connect();
        if (!$c) return [];
        $list = @ftp_nlist($c, $dir);
        $list = is_array($list) ? array_map(fn($f) => str_contains($f, '/') ? $f : $dir . '/' . $f, $list) : [];
        file_put_contents($cache, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        return $list;
    }

    private function connect()
    {
        if ($this->conn) return $this->conn;
        if (!function_exists('ftp_connect')) return null;
        $c = $this->cfg['ssl'] && function_exists('ftp_ssl_connect')
            ? @ftp_ssl_connect($this->cfg['host'], (int)$this->cfg['port'], 20)
            : @ftp_connect($this->cfg['host'], (int)$this->cfg['port'], 20);
        if (!$c) return null;
        if (!@ftp_login($c, $this->cfg['user'], $this->cfg['password'])) { @ftp_close($c); return null; }
        ftp_pasv($c, true);
        return $this->conn = $c;
    }
}
