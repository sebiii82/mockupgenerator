<?php
declare(strict_types=1);

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/Placement.php';
require_once __DIR__ . '/LogoLoader.php';

/**
 * Fachlogik der Schnittstelle, gemeinsam für REST (rest.php) und MCP (mcp.php).
 * Rechnet wie die Web-App: gleiche Packshots, Maßtabellen, gespeicherte Punkte und Positionsregeln.
 */
class MockupService
{
    public const POSITIONEN = ['linke_brust' => 'chest_left', 'rechte_brust' => 'chest_right', 'ruecken_mittig' => 'back_center'];
    private const ANSICHTEN = ['front' => 'vorne', 'back' => 'hinten'];
    private const MAX_LOGOS = 6;

    private CottonClassicsFtp $ftp;

    /** @param string $baseUrl öffentliche Adresse der App ohne Schrägstrich am Ende */
    public function __construct(private array $cfg, private string $baseUrl)
    {
        $this->ftp = new CottonClassicsFtp($cfg['ftp'], DATA . '/cache');
    }

    // --- Zugang ----------------------------------------------------------------

    /** Prüft den API-Schlüssel aus dem Request und gibt seinen Namen zurück. */
    public static function authenticate(array $cfg, array $server): string
    {
        // Kurze Schlüssel und der Platzhalter aus config.sample.php zählen nicht
        $keys = array_filter($cfg['api']['keys'] ?? [], static fn($k) => is_string($k) && strlen($k) >= 32);
        if (!$keys) {
            throw new HttpError(503, 'Die Schnittstelle ist nicht eingerichtet: In config.php fehlt unter api > keys ein Schlüssel mit mindestens 32 Zeichen.', 'nicht_eingerichtet');
        }
        $auth = (string)($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $given = preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m) ? $m[1] : trim((string)($server['HTTP_X_API_KEY'] ?? ''));
        foreach ($keys as $name => $key) {
            if (hash_equals($key, $given)) return (string)$name;
        }
        throw new HttpError(401, 'API-Schlüssel fehlt oder ist falsch', 'nicht_angemeldet');
    }

    /** Höchstens so viele Mockups pro Minute und Schlüssel (config: api > max_per_minute). */
    public function rateLimit(string $keyName): void
    {
        $max = (int)($this->cfg['api']['max_per_minute'] ?? 30);
        $minute = intdiv(time(), 60);
        $count = 0;
        updateJson('api_usage.json', static function (array $all) use ($keyName, $minute, &$count): array {
            $count = ($all[$keyName]['minute'] ?? 0) === $minute ? $all[$keyName]['count'] + 1 : 1;
            $all[$keyName] = ['minute' => $minute, 'count' => $count];
            return $all;
        });
        if ($count > $max) throw new HttpError(429, "Zu viele Anfragen: höchstens $max Mockups pro Minute", 'zu_viele_anfragen');
    }

    // --- Artikel ---------------------------------------------------------------

    public function searchArticles(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) throw new HttpError(422, 'Der Suchbegriff braucht mindestens 2 Zeichen', 'eingabe_ungueltig');
        return ['artikel' => array_map(static fn($h) => [
            'marke' => $h['b'], 'modell' => $h['m'], 'name' => $h['name'] ?: "{$h['b']} {$h['m']}",
        ], searchCatalog(catalog($this->ftp, false), $q))];
    }

    public function article(array $in): array
    {
        [$b, $m] = $this->resolveArticle($in);
        $info = $this->packshots($b, $m);
        $sizes = $this->sizes($b, $m);
        return [
            'marke' => $b,
            'modell' => $m,
            'name' => $info['title'] ?: "$b $m",
            'farben' => array_map(static fn($name, $v) => [
                'name' => (string)$name,
                'vorne' => isset($v['front']),
                'hinten' => isset($v['back']) || is_file(DATA . '/backs/' . slug("$b|$m|$name") . '.img'),
            ], array_keys($info['colours']), $info['colours']),
            'halbe_brustweite_cm' => (object)$sizes,
            'hinweis' => $sizes ? null : self::NO_CHART,
        ];
    }

    private const NO_CHART = 'Für diesen Artikel ist noch keine Maßtabelle gespeichert. Entweder den Artikel einmal in der '
        . 'Mockup-App öffnen (sie liest die Tabelle ein), oder die halbe Brustweite der Größe aus der Größentabelle '
        . 'ablesen und als halbe_brustweite_cm mitschicken.';

    /** @return array{file:string,name:string,mime:string} */
    public function sizeChart(array $in): array
    {
        [$b, $m] = $this->resolveArticle($in);
        $chart = sizeChartImage($this->ftp, $this->cfg, $b, $m, false);
        if (empty($chart['file']) || !is_file($chart['file'])) {
            throw new HttpError(404, 'Keine Größentabelle für diesen Artikel vorhanden', 'groessentabelle_fehlt');
        }
        return ['file' => $chart['file'], 'name' => (string)$chart['name'], 'mime' => detectMime($chart['file'])];
    }

    /** Marke darf fehlen, wenn das Modell nur bei einer Marke vorkommt. */
    private function resolveArticle(array $in): array
    {
        $b = self::text($in, 'marke');
        $m = self::text($in, 'modell');
        if ($m === '') throw new HttpError(422, 'Das Feld "modell" fehlt (z. B. 8010)', 'eingabe_ungueltig');
        $same = static fn(string $x, string $y) => mb_strtolower($x) === mb_strtolower($y);
        $hits = array_values(array_filter(catalog($this->ftp, false)['items'],
            static fn($it) => $same((string)$it['m'], $m) && ($b === '' || $same($it['b'], $b))));
        if (!$hits) throw new HttpError(404, 'Artikel nicht gefunden: ' . trim("$b $m") . '. Bitte zuerst suchen.', 'artikel_nicht_gefunden');
        if (count($hits) > 1) {
            $brands = array_column($hits, 'b');
            throw new HttpError(422, "Modell $m gibt es bei mehreren Marken, bitte \"marke\" angeben: " . implode(', ', $brands), 'artikel_mehrdeutig', ['marken' => $brands]);
        }
        return productKey(['b' => $hits[0]['b'], 'm' => $hits[0]['m']]);
    }

    private function packshots(string $b, string $m): array
    {
        $info = CottonClassicsFtp::parsePackshots($this->ftp->packshotFiles($b, $m));
        if (!$info['colours']) throw new HttpError(404, 'Keine Packshots für diesen Artikel gefunden', 'bild_fehlt');
        return $info;
    }

    /** Gespeicherte Maßtabelle, sonst aus der PDF-Größentabelle. @return array<string,float> */
    private function sizes(string $b, string $m): array
    {
        return (readJson('sizecharts.json')["$b|$m"] ?? null) ?: sizesFromPdf($this->ftp, $b, $m);
    }

    // --- Mockup ----------------------------------------------------------------

    /** Erstellt je benutzter Ansicht ein PNG und gibt Links und Maße zurück. */
    public function createMockup(array $in): array
    {
        self::ensureMemory();
        $logos = $in['logos'] ?? null;
        if (!is_array($logos) || !$logos || !array_is_list($logos)) {
            throw new HttpError(422, 'Das Feld "logos" fehlt: eine Liste mit mindestens einem Logo', 'eingabe_ungueltig');
        }
        if (count($logos) > self::MAX_LOGOS) throw new HttpError(422, 'Höchstens ' . self::MAX_LOGOS . ' Logos pro Mockup', 'eingabe_ungueltig');
        foreach ($logos as $i => $l) $logos[$i] = self::checkLogo($l, $i + 1);

        [$b, $m] = $this->resolveArticle($in);
        $info = $this->packshots($b, $m);
        $colour = $this->pickColour(self::text($in, 'farbe'), array_map('strval', array_keys($info['colours'])));
        $rules = placementRules($this->cfg);
        $size = Placement::normSize(self::text($in, 'groesse') ?: 'M');
        if (!in_array($size, $rules['size_order'], true)) {
            throw new HttpError(422, "Unbekannte Größe \"$size\". Möglich: " . implode(', ', $rules['size_order']), 'groesse_unbekannt');
        }
        $halfChest = $this->halfChest($in, $b, $m, $size);

        $byView = [];
        foreach ($logos as $l) $byView[Placement::POSITIONS[$l['pos']]['view']][] = $l;
        $images = $placed = $notes = [];
        foreach (self::ANSICHTEN as $view => $viewName) {
            if (empty($byView[$view])) continue;
            $im = self::openPackshot(packshotFile($this->ftp, $b, $m, $colour, $view));
            [$points, $source] = $this->points($im, $b, $m, $colour, $view);
            if ($source === 'geschätzt') {
                $notes[] = "Ansicht $viewName: Das Textil wurde auf dem Bild nicht erkannt, die Position ist nur geschätzt. Bitte die Punkte in der Mockup-App anpassen.";
            }
            foreach ($byView[$view] as $l) {
                $logo = LogoLoader::load($l);
                $r = Placement::compute([
                    'position' => $l['pos'], 'size' => $size, 'logoWidthCm' => $l['breite_cm'],
                    'logoAspect' => imagesx($logo) / imagesy($logo), 'points' => $points, 'halfChestCm' => $halfChest, 'rules' => $rules,
                ]);
                if (isset($r['error'])) throw new HttpError(422, $r['error'], 'position_nicht_berechenbar');
                self::drawLogo($im, $logo, $r);
                $placed[] = [
                    'position' => $l['position'], 'ansicht' => $viewName,
                    'breite_cm' => $r['widthCm'], 'hoehe_cm' => $r['heightCm'],
                    'abstand_cm' => round($r['distanceCm'] - $r['raisedCm'], 1), 'angehoben_cm' => $r['raisedCm'],
                ];
            }
            $images[] = ['ansicht' => $viewName, 'punkte' => $source, 'breite_px' => imagesx($im), 'hoehe_px' => imagesy($im)] + $this->store($im);
        }
        return [
            'artikel' => ['marke' => $b, 'modell' => $m, 'name' => $info['title'] ?: "$b $m", 'farbe' => $colour, 'groesse' => $size],
            'halbe_brustweite_cm' => $halfChest,
            'bilder' => $images,
            'logos' => $placed,
            'hinweise' => $notes,
        ];
    }

    private static function checkLogo(mixed $l, int $n): array
    {
        if (!is_array($l)) throw new HttpError(422, "Logo $n ist kein Objekt", 'eingabe_ungueltig');
        $position = self::text($l, 'position') ?: 'linke_brust';
        if (!isset(self::POSITIONEN[$position])) {
            throw new HttpError(422, "Logo $n: Position \"$position\" gibt es nicht. Möglich: " . implode(', ', array_keys(self::POSITIONEN)), 'position_unbekannt');
        }
        $width = $l['breite_cm'] ?? null;
        if (!is_numeric($width) || $width < 1 || $width > 45) throw new HttpError(422, "Logo $n: \"breite_cm\" muss zwischen 1 und 45 liegen", 'eingabe_ungueltig');
        return ['position' => $position, 'pos' => self::POSITIONEN[$position], 'breite_cm' => (float)$width,
            'url' => self::text($l, 'url'), 'base64' => self::text($l, 'base64')];
    }

    private function pickColour(string $wanted, array $colours): string
    {
        foreach ($colours as $c) if ($wanted !== '' && mb_strtolower($c) === mb_strtolower($wanted)) return $c;
        throw new HttpError(422, ($wanted === '' ? 'Das Feld "farbe" fehlt.' : "Farbe \"$wanted\" gibt es bei diesem Artikel nicht.")
            . ' Möglich: ' . implode(', ', $colours), 'farbe_unbekannt', ['farben' => $colours]);
    }

    private function halfChest(array $in, string $b, string $m, string $size): float
    {
        if (isset($in['halbe_brustweite_cm'])) {
            $v = $in['halbe_brustweite_cm'];
            if (!is_numeric($v) || $v < 20 || $v > 95) throw new HttpError(422, '"halbe_brustweite_cm" muss zwischen 20 und 95 liegen', 'eingabe_ungueltig');
            return (float)$v;
        }
        $sizes = $this->sizes($b, $m);
        if (!$sizes) throw new HttpError(422, self::NO_CHART, 'masstabelle_fehlt');
        if (empty($sizes[$size])) {
            throw new HttpError(422, "Größe $size steht nicht in der Maßtabelle. Vorhanden: " . implode(', ', array_keys($sizes)), 'groesse_unbekannt', ['groessen' => array_keys($sizes)]);
        }
        return (float)$sizes[$size];
    }

    private static function openPackshot(string $file): GdImage
    {
        $info = @getimagesize($file);
        $im = $info && $info[0] * $info[1] <= LogoLoader::MAX_PIXELS ? @imagecreatefromstring((string)file_get_contents($file)) : false;
        if (!$im || imagesx($im) < 20 || imagesy($im) < 20) throw new HttpError(502, 'Packshot konnte nicht gelesen werden', 'bild_fehlt');
        imagepalettetotruecolor($im);
        imagesavealpha($im, true);
        return $im;
    }

    /** In der App angepasste Punkte haben Vorrang vor der automatischen Erkennung. @return array{array,string} */
    private function points(GdImage $im, string $b, string $m, string $colour, string $view): array
    {
        $saved = readJson('calibration.json')[slug("$b|$m") . ':' . slug($colour) . ':' . $view] ?? null;
        if ($saved) return [$saved, 'gespeichert'];
        $p = Placement::autoDetect($im);
        return $p && $p['hpsA'] && $p['hpsB'] ? [$p, 'automatisch'] : [Placement::fallbackPoints(imagesx($im), imagesy($im)), 'geschätzt'];
    }

    private static function drawLogo(GdImage $im, GdImage $logo, array $r): void
    {
        $w = max(1, (int)round($r['w']));
        $h = max(1, (int)round($r['h']));
        // erst mit Transparenz verkleinern, dann aufs Textil legen
        $small = imagecreatetruecolor($w, $h);
        imagealphablending($small, false);
        imagecopyresampled($small, $logo, 0, 0, 0, 0, $w, $h, imagesx($logo), imagesy($logo));
        imagealphablending($im, true);
        imagecopy($im, $small, (int)round($r['x']), (int)round($r['y']), 0, 0, $w, $h);
    }

    // --- Ablage ----------------------------------------------------------------

    /** Speichert das PNG unter einem nicht erratbaren Namen und räumt abgelaufene Bilder weg. */
    private function store(GdImage $im): array
    {
        $dir = DATA . '/mockups';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $days = $this->keepDays();
        foreach (glob("$dir/*.png") ?: [] as $f) if (@filemtime($f) < time() - $days * 86400) @unlink($f);
        $id = bin2hex(random_bytes(16));
        if (!@imagepng($im, "$dir/$id.png")) throw new HttpError(500, 'Mockup konnte nicht gespeichert werden (Ordner data/ beschreibbar?)', 'speicherfehler');
        return ['id' => $id, 'url' => "$this->baseUrl/v1/mockups/$id.png", 'gueltig_bis' => date('Y-m-d', time() + $days * 86400)];
    }

    public function keepDays(): int
    {
        return max(1, (int)($this->cfg['api']['keep_days'] ?? 90));
    }

    public static function mockupFile(string $id): string
    {
        $f = DATA . "/mockups/$id.png";
        if (!preg_match('/^[a-f0-9]{32}$/', $id) || !is_file($f)) throw new HttpError(404, 'Mockup nicht gefunden oder abgelaufen', 'nicht_gefunden');
        return $f;
    }

    /** Große Logos brauchen mehr Speicher als der übliche Standard von 128 MB. */
    private static function ensureMemory(): void
    {
        $v = (string)ini_get('memory_limit');
        $mb = (int)$v * (['g' => 1024, 'm' => 1, 'k' => 1 / 1024][strtolower(substr($v, -1))] ?? 1 / 1048576);
        if ($mb > 0 && $mb < 512) @ini_set('memory_limit', '512M');
    }

    private static function text(array $in, string $key): string
    {
        $v = $in[$key] ?? '';
        return is_scalar($v) ? trim((string)$v) : '';
    }
}
