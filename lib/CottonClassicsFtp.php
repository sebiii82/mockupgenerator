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
        // "Rücken" kommt je nach FTP-Server als UTF-8, zerlegtes ü (u + ¨), Latin-1, CP850 oder "R?cken":
        // darum zwischen R und cken beliebige 1–6 Zeichen zulassen
        'back'  => '(r[^\]\s]{1,6}cken|back|hinten)',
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
        return self::matchPackshot($this->packshotFiles($brand, $model), $colour, $view);
    }

    public function packshotFiles(string $brand, string $model): array
    {
        return $this->listDir($this->path($brand, $model, 'Packshot'));
    }

    /** Ordner unter base_dir (Marken) bzw. unter einer Marke (Modelle). */
    public function listBrands(): array
    {
        return self::dirsOnly($this->listDir(rtrim($this->cfg['base_dir'], '/'), 7 * 86400));
    }

    public function listModels(string $brand): array
    {
        return self::dirsOnly($this->listDir(rtrim($this->cfg['base_dir'], '/') . '/' . $brand, 7 * 86400));
    }

    /** Namen ohne Dateiendung = Ordner (ftp_nlist unterscheidet nicht) */
    public static function dirsOnly(array $paths): array
    {
        $out = [];
        foreach ($paths as $p) {
            $b = basename($p);
            if ($b === '.' || $b === '..' || preg_match('/\.[a-z0-9]{2,4}$/i', $b)) continue;
            $out[] = self::utf8($b);
        }
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /**
     * Farben, Ansichten und Artikelname aus den Packshot-Dateinamen.
     * "(PS) (02.8010) - Daiber  8010 [black heather] [Front] (1).jpg"
     * @return array{title:string, colours: array<string, array<string,string>>}
     */
    public static function parsePackshots(array $files): array
    {
        $views = ['front' => '/^(front|vorne)$/i', 'back' => '/^(r[^\]\s]{1,6}cken|back|hinten)$/iu',
                  'left' => '/^links$/i', 'right' => '/^rechts$/i'];
        $title = ''; $colours = [];
        foreach ($files as $f) {
            $b = self::utf8(basename($f));
            if (!preg_match('/^(.*?)\[([^\]]+)\]\s*\[([^\]]+)\]/u', $b, $m)) continue;
            if (!preg_match('/\.(jpe?g|png|webp)$/i', $b)) continue;
            if ($title === '' && preg_match('/\)\s*-\s*(.+?)\s*$/u', trim($m[1]), $t)) $title = preg_replace('/\s+/', ' ', $t[1]);
            $colour = trim($m[2]);
            foreach ($views as $v => $re) {
                if (preg_match($re, trim($m[3]))) {
                    // erste Datei je Farbe/Ansicht gewinnt, "(1)" vor "(2)"
                    if (!isset($colours[$colour][$v]) || strnatcmp($f, $colours[$colour][$v]) < 0) $colours[$colour][$v] = $f;
                }
            }
        }
        uksort($colours, 'strnatcasecmp');
        return ['title' => $title, 'colours' => $colours];
    }

    public static function utf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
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
        $ok = false;
        // Liefert der Server Umlaute als "�" (U+FFFD), ist die Datei unter diesem Namen nicht abrufbar:
        // dann die üblichen Schreibweisen von ü durchprobieren, erst im UTF-8-Modus, dann ohne.
        foreach ([true, false] as $utf8) {
            if (!$utf8) {
                if (!str_contains($remote, "\xEF\xBF\xBD")) break;
                @ftp_raw($c, 'OPTS UTF8 OFF');
            }
            foreach (self::nameVariants($remote) as $name) {
                if ($ok = @ftp_get($c, $tmp, $name, FTP_BINARY)) break 2;
            }
        }
        if ($ok) rename($tmp, $local); else @unlink($tmp);
        return $ok;
    }

    /** Originalname plus Varianten, in denen "�" durch ü in verschiedenen Kodierungen ersetzt ist. */
    public static function nameVariants(string $remote): array
    {
        $out = [$remote];
        if (str_contains($remote, "\xEF\xBF\xBD")) {
            foreach (["\xC3\xBC", "\xFC", "\x81", "u\xCC\x88", 'ue'] as $u) $out[] = str_replace("\xEF\xBF\xBD", $u, $remote);
        }
        return $out;
    }

    private function path(string $brand, string $model, string $sub): string
    {
        return rtrim($this->cfg['base_dir'], '/') . '/' . $brand . '/' . $model . '/' . $sub;
    }

    private function listDir(string $dir, int $ttl = 86400): array
    {
        $cache = $this->cacheDir . '/ftp_' . md5($dir) . '.json';
        if (is_file($cache)) {
            $list = json_decode((string)file_get_contents($cache), true) ?: [];
            // gefüllte Listen einen Tag, leere nur eine Stunde merken (Ordner kann später befüllt werden)
            if (filemtime($cache) > time() - ($list ? $ttl : 3600)) return $list;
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
        @ftp_raw($c, 'OPTS UTF8 ON');
        ftp_pasv($c, true);
        return $this->conn = $c;
    }
}
