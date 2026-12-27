<?php
declare(strict_types=1);
/**
 * Platzierungslogik für die Schnittstelle: PHP-Fassung von assets/placement.js.
 *
 * WICHTIG: Beide Fassungen müssen dasselbe rechnen. Wer hier oder in placement.js etwas ändert, zieht die andere
 * Datei nach; tests/PlacementParityTest.php vergleicht beide.
 * Punkte und Seiten (Träger-links = im Bild rechts): siehe Kopf von assets/placement.js.
 */
class Placement
{
    public const POSITIONS = [
        'chest_left'  => ['label' => 'Linke Brust',   'view' => 'front', 'rule' => 'chest'],
        'chest_right' => ['label' => 'Rechte Brust',  'view' => 'front', 'rule' => 'chest'],
        'back_center' => ['label' => 'Rücken mittig', 'view' => 'back',  'rule' => 'back'],
    ];

    public static function normSize(string $s): string
    {
        $s = mb_strtoupper(trim($s));
        if ($s === '2XL') return 'XXL';
        // "Damen L" o. ä.: letzte Größe im Text nehmen
        $sizes = 'XXS|XS|XXL|3XL|4XL|5XL|6XL|XL|S|M|L';
        return preg_match("/($sizes)\\b(?!.*\\b($sizes)\\b)/", $s, $m) ? $m[1] : $s;
    }

    /** Abstand unter dem Kragen in cm für eine Größe (Damen = Herren). */
    public static function distanceCm(string $rule, string $size, array $rules): ?float
    {
        $idx = array_search(self::normSize($size), $rules['size_order'], true);
        if ($idx === false) return null;
        $steps = $idx - (int)array_search('XS', $rules['size_order'], true);
        return self::round1($rules["{$rule}_base_cm"] + $steps * $rules["{$rule}_step_cm"]);
    }

    public static function pxPerCm(array $points, float $halfChestCm): ?float
    {
        if (empty($points['chestA']) || empty($points['chestB']) || $halfChestCm <= 0) return null;
        return abs($points['chestB']['x'] - $points['chestA']['x']) / $halfChestCm;
    }

    /**
     * Rechteck des Logos im Bild.
     * @param array{position:string,size:string,logoWidthCm:float,logoAspect:float,points:array,halfChestCm:float,rules:array} $o
     * @return array<string,mixed> bei Problemen nur ['error' => Text]
     */
    public static function compute(array $o): array
    {
        $pos = self::POSITIONS[$o['position']];
        $p = $o['points'];
        $rules = $o['rules'];
        $ppc = self::pxPerCm($p, $o['halfChestCm']);
        if (!$ppc) return ['error' => 'Maßstab fehlt: Brustlinie oder halbe Brustweite für diese Größe'];
        $dist = self::distanceCm($pos['rule'], $o['size'], $rules);
        if ($dist === null) return ['error' => "Größe \"{$o['size']}\" ist in der Abstandstabelle nicht vorhanden"];
        if (empty($p['hpsA']) || empty($p['hpsB'])) return ['error' => 'Schulterpunkte fehlen'];

        $xs = [$p['hpsA']['x'], $p['hpsB']['x']];
        $anchorX = match ($o['position']) {
            'chest_left'  => max($xs),   // Träger-links = Bild-rechts
            'chest_right' => min($xs),
            default       => array_sum($xs) / 2,
        };
        if ($pos['view'] === 'front') {
            $refY = ($p['hpsA']['y'] + $p['hpsB']['y']) / 2 + $rules['reference_collar_depth_cm'] * $ppc;
        } elseif (!empty($p['collar'])) {
            $refY = $p['collar']['y'];
        } else {
            return ['error' => 'Kragenunterkante fehlt'];
        }

        $w = $o['logoWidthCm'] * $ppc;
        $h = $w / $o['logoAspect'];
        $top = $refY + $dist * $ppc - ($rules['distance_to'] === 'center' ? $h / 2 : 0);

        // Vorderseite: Unterkante höchstens bis armpit_clearance_cm über der Achsellinie, sonst anheben,
        // aber nie über die Referenz-Kragentiefe.
        $raised = 0.0;
        $clearance = $rules['armpit_clearance_cm'] ?? null;
        if ($pos['view'] === 'front' && $clearance !== null) {
            $maxBottom = ($p['chestA']['y'] + $p['chestB']['y']) / 2 - $clearance * $ppc;
            $newTop = max($refY, $maxBottom - $h);
            if ($top + $h > $maxBottom && $newTop < $top) {
                $raised = self::round1(($top - $newTop) / $ppc);
                $top = $newTop;
            }
        }
        return [
            'x' => $anchorX - $w / 2, 'y' => $top, 'w' => $w, 'h' => $h,
            'pxPerCm' => $ppc, 'distanceCm' => $dist, 'raisedCm' => $raised,
            'widthCm' => self::round1($o['logoWidthCm']), 'heightCm' => self::round1($o['logoWidthCm'] / $o['logoAspect']),
            'view' => $pos['view'], 'label' => $pos['label'],
        ];
    }

    /** Punkte auf einem freigestellten Packshot erkennen (heller, gleichmäßiger Hintergrund). */
    public static function autoDetect(GdImage $im): ?array
    {
        $w = imagesx($im);
        $h = imagesy($im);
        // [r, g, b]; ganz durchsichtige Pixel sind wie im Browser-Canvas schwarz
        $rgb = static function (int $x, int $y) use ($im): array {
            $c = imagecolorat($im, $x, $y);
            return (($c >> 24) & 127) === 127 ? [0, 0, 0] : [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
        };
        $corners = [$rgb(2, 2), $rgb($w - 3, 2), $rgb(2, $h - 3), $rgb($w - 3, $h - 3)];
        $bg = array_map(static fn($c) => array_sum(array_column($corners, $c)) / 4, [0, 1, 2]);

        // Hintergrund per Flutfüllung vom Bildrand aus: ein Byte pro Pixel, "0" = Textil, "1" = hintergrundfarben,
        // "2" = mit dem Rand verbunden, also wirklich Hintergrund
        $tol = 7;
        $mask = str_repeat('0', $w * $h);
        [$bgR, $bgG, $bgB] = $bg;
        for ($y = 0, $k = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++, $k++) {
                $c = imagecolorat($im, $x, $y);
                if ((($c >> 24) & 127) > 63 || (abs((($c >> 16) & 255) - $bgR) <= $tol
                    && abs((($c >> 8) & 255) - $bgG) <= $tol && abs(($c & 255) - $bgB) <= $tol)) $mask[$k] = '1';
            }
        }
        // zeilenweise füllen: auf dem Stapel liegt nur ein Startpunkt pro Lauf, das hält den Speicherbedarf klein
        $stack = [];
        for ($x = 0; $x < $w; $x++) { $stack[] = $x; $stack[] = ($h - 1) * $w + $x; }
        for ($y = 0; $y < $h; $y++) { $stack[] = $y * $w; $stack[] = $y * $w + $w - 1; }
        while ($stack) {
            $k = array_pop($stack);
            if ($mask[$k] !== '1') continue;
            $row = intdiv($k, $w) * $w;
            $a = $k;
            while ($a > $row && $mask[$a - 1] === '1') $a--;
            $b = $k;
            while ($b < $row + $w - 1 && $mask[$b + 1] === '1') $b++;
            for ($i = $a; $i <= $b; $i++) $mask[$i] = '2';
            foreach ([-$w, $w] as $d) {
                if ($a + $d < 0 || $a + $d >= $w * $h) continue;
                for ($i = $a + $d, $open = false; $i <= $b + $d; $i++) {
                    $free = $mask[$i] === '1';
                    if ($free && !$open) $stack[] = $i;
                    $open = $free;
                }
            }
        }
        $isG = static fn(int $x, int $y): bool => $mask[$y * $w + $x] !== '2';
        $runsAt = static function (int $y) use ($mask, $w): array {
            $runs = [];
            $start = -1;
            for ($x = 0, $k = $y * $w; $x < $w; $x++, $k++) {
                $g = $mask[$k] !== '2';
                if ($g && $start < 0) $start = $x;
                if ((!$g || $x === $w - 1) && $start >= 0) {
                    $end = $g ? $x : $x - 1;
                    if ($end - $start > 2) $runs[] = [$start, $end];
                    $start = -1;
                }
            }
            return $runs;
        };
        $midRun = static function (array $runs, int $cx): ?array {
            foreach ($runs as $r) if ($r[0] <= $cx && $r[1] >= $cx) return $r;
            return null;
        };

        // Umriss
        $top = $bottom = -1; $minX = $w; $maxX = 0;
        for ($y = 0; $y < $h; $y++) {
            $r = $runsAt($y);
            if (!$r) continue;
            $last = $r[count($r) - 1][1];
            if ($last - $r[0][0] < $w * 0.03) continue;
            if ($top < 0) $top = $y;
            $bottom = $y;
            $minX = min($minX, $r[0][0]);
            $maxX = max($maxX, $last);
        }
        if ($top < 0) return null;
        $cx = self::jsRound(($minX + $maxX) / 2);
        $gh = $bottom - $top;

        // Oberkante pro Spalte; Schulterpunkte = höchste Stellen links/rechts der Mitte (äußerster Punkt)
        $topY = array_fill(0, $w, INF);
        for ($x = $minX; $x <= $maxX; $x++) {
            for ($y = $top; $y < $top + $gh * 0.3; $y++) if ($isG($x, $y)) { $topY[$x] = $y; break; }
        }
        $hps = static function (int $from, int $to, int $dir) use ($topY): ?array {
            $best = INF;
            for ($x = $from; $x !== $to; $x += $dir) $best = min($best, $topY[$x]);
            if ($best === INF) return null;
            $pick = $from;
            for ($x = $from; $x !== $to; $x += $dir) if ($topY[$x] <= $best + 2) $pick = $x;
            return ['x' => $pick, 'y' => $topY[$pick]];
        };
        $halfW = $maxX - $minX;
        $topL = $hps($cx, max($minX, self::jsRound($cx - $halfW * 0.35)), -1);
        $topR = $hps($cx, min($maxX, self::jsRound($cx + $halfW * 0.35)), 1);

        // Aufgesetzter Kragen (Polo): Schulterpunkt am Fuß der Kragenstufe, siehe placement.js
        $shoulder = static function (int $dir, ?array $t) use ($topY, $cx, $minX, $maxX): ?array {
            if (!$t) return null;
            $half = $dir > 0 ? $maxX - $cx : $cx - $minX;
            $step = max(2, self::jsRound($half * 0.015));
            $rise = max(4, $half * 0.03);
            for ($x = self::jsRound($cx + $dir * $half * 0.6); ($x - $t['x']) * $dir > 0; $x -= $dir) {
                $inner = $topY[$x - $dir * $step];
                if ($topY[$x] === INF || $inner === INF) continue;
                if ($topY[$x] - $inner > $rise) {
                    $stepH = max(0, $topY[$x] - $t['y']);
                    return ['x' => self::jsRound($x + $dir * $stepH * 0.35), 'y' => self::jsRound($topY[$x] + $stepH * 0.75), 'step' => true];
                }
            }
            return $t;
        };
        $hL = $shoulder(-1, $topL);
        $hR = $shoulder(1, $topR);
        if ($hL && $hR && isset($hL['step']) !== isset($hR['step'])) {
            $s = isset($hL['step']) ? $hL : $hR;
            $m = ['x' => self::jsRound(2 * $cx - $s['x']), 'y' => $s['y']];
            if (isset($hL['step'])) $hR = $m; else $hL = $m;
        }
        unset($hL['step'], $hR['step']);

        // Achsel: erste Zeile unter den Schultern, in der der Rumpf schmaler ist als die Gesamtbreite
        $chestRow = null; $chestRun = null;
        $endY = self::jsRound($top + $gh * 0.6);
        for ($y = self::jsRound($top + $gh * 0.12); $y < $endY; $y++) {
            $r = $runsAt($y);
            $mid = $midRun($r, $cx);
            if (!$mid) continue;
            if (count($r) >= 2 && ($mid[1] - $mid[0]) < ($r[count($r) - 1][1] - $r[0][0]) * 0.92) {
                $chestRow = min($endY, $y + self::jsRound($gh * 0.03)); // knapp unter der Achsel
                $chestRun = $midRun($runsAt($chestRow), $cx) ?? $mid;
                break;
            }
        }
        if (!$chestRow) {
            $chestRow = self::jsRound($top + $gh * 0.3);
            $chestRun = $midRun($runsAt($chestRow), $cx) ?? [$minX, $maxX];
        }

        // Kragenunterkante: stärkster Helligkeitssprung auf der Mittellinie unterhalb der Schulterpunkte
        $lum = static function (int $x, int $y) use ($rgb, $w, $h): float {
            [$r, $g, $b] = $rgb(max(0, min($w - 1, $x)), max(0, min($h - 1, $y)));
            return 0.299 * $r + 0.587 * $g + 0.114 * $b;
        };
        $hpsY = $hL && $hR ? ($hL['y'] + $hR['y']) / 2 : $top;
        $span = $chestRow - $hpsY;
        $collarY = null; $bestG = 0;
        for ($y = self::jsRound($hpsY + $span * 0.08), $to = self::jsRound($hpsY + $span * 0.6); $y < $to; $y++) {
            $g = 0;
            for ($dx = -3; $dx <= 3; $dx++) $g += abs($lum($cx + $dx, $y + 2) - $lum($cx + $dx, $y - 2));
            if ($g > $bestG) { $bestG = $g; $collarY = $y; }
        }

        return [
            'hpsA' => $hL ?: null, 'hpsB' => $hR ?: null,
            'collar' => ['x' => $cx, 'y' => $collarY ?? self::jsRound($hpsY + $span * 0.35)],
            'chestA' => ['x' => $chestRun[0], 'y' => $chestRow], 'chestB' => ['x' => $chestRun[1], 'y' => $chestRow],
        ];
    }

    /** Notlösung wie in app.js, wenn auf dem Bild nichts erkannt wird. */
    public static function fallbackPoints(int $w, int $h): array
    {
        return [
            'hpsA' => ['x' => $w * .42, 'y' => $h * .08], 'hpsB' => ['x' => $w * .58, 'y' => $h * .08],
            'collar' => ['x' => $w * .5, 'y' => $h * .16],
            'chestA' => ['x' => $w * .25, 'y' => $h * .35], 'chestB' => ['x' => $w * .75, 'y' => $h * .35],
        ];
    }

    /** Math.round() aus JavaScript (…,5 immer nach oben) */
    private static function jsRound(float|int $v): int { return (int)floor($v + 0.5); }

    private static function round1(float $v): float { return floor($v * 10 + 0.5) / 10; }
}
