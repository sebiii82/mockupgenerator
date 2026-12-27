<?php
// php tests/PlacementParityTest.php [Bild …]   (braucht node)
// Vergleicht lib/Placement.php mit assets/placement.js auf gezeichneten Textilien und auf Wunsch auf echten Packshots.
declare(strict_types=1);
require __DIR__ . '/../lib/Placement.php';

$rules = ['size_order' => ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL', '5XL', '6XL'],
    'chest_base_cm' => 7.5, 'chest_step_cm' => 0.5, 'back_base_cm' => 7, 'back_step_cm' => 1,
    'reference_collar_depth_cm' => 10, 'distance_to' => 'top', 'armpit_clearance_cm' => 2.5];

/** Shirt als Vieleck; $collar = Höhe eines aufgesetzten Kragens, $skew = rechte Schulter tiefer */
function shirt(int $w, int $h, array $rgb, array $bg, int $collar = 0, int $skew = 0, bool $outline = false): GdImage
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$bg));
    $c = imagecolorallocate($im, ...$rgb);
    $pt = static fn(array $p) => array_merge(...array_map(static fn($q) => [(int)($q[0] * $w), (int)($q[1] * $h)], $p));
    $s = $skew / $h;
    $body = $pt([[.38, .1], [.12, .17], [.02, .4], [.16, .44], [.21, .3], [.2, .95], [.8, .95], [.79, .3], [.84, .44], [.98, .4], [.88, .17 + $s], [.62, .1 + $s]]);
    imagefilledpolygon($im, $body, $c);
    if ($outline) imagepolygon($im, $body, imagecolorallocate($im, 200, 200, 205));
    if ($collar) imagefilledrectangle($im, (int)(.36 * $w), (int)(.1 * $h) - $collar, (int)(.64 * $w), (int)(.13 * $h), $c);
    else imagefilledellipse($im, (int)(.5 * $w), (int)(.1 * $h), (int)(.2 * $w), (int)(.12 * $h), imagecolorallocate($im, 90, 90, 95));
    return $im;
}

$images = [
    'dunkel' => shirt(410, 512, [30, 40, 70], [255, 255, 255]),
    'weiß auf weiß mit Kontur' => shirt(410, 512, [252, 252, 252], [255, 255, 255], 0, 0, true),
    'Polo' => shirt(800, 1025, [180, 20, 40], [255, 255, 255], 40),
    'Polo schief' => shirt(601, 777, [20, 120, 60], [244, 245, 246], 25, 14),
    'leer' => shirt(300, 300, [255, 255, 255], [255, 255, 255]),
];
imagefill($images['leer'], 0, 0, 0xFFFFFF);
imagefilledrectangle($images['leer'], 0, 0, 299, 299, 0xFFFFFF);
foreach (array_slice($argv, 1) as $f) {
    $images[basename($f)] = imagecreatefromstring(file_get_contents($f));
    imagepalettetotruecolor($images[basename($f)]);
}

$compute = [];
foreach (array_keys(Placement::POSITIONS) as $pos) foreach ([['XS', 8, 2.0], ['L', 12, .8], ['2XL', 28, 1.37], ['128', 8, 1]] as [$size, $cm, $aspect]) {
    foreach (['top', 'center'] as $to) $compute[] = ['position' => $pos, 'size' => $size, 'logoWidthCm' => $cm, 'logoAspect' => $aspect, 'halfChestCm' => 53.5, 'rules' => ['distance_to' => $to] + $rules];
}
$jobs = [];
foreach ($images as $im) {
    $w = imagesx($im); $h = imagesy($im); $raw = '';
    for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) {
        $c = imagecolorat($im, $x, $y);
        $a = ($c >> 24) & 127;
        $raw .= $a === 127 ? "\0\0\0\0" : pack('C4', ($c >> 16) & 255, ($c >> 8) & 255, $c & 255, 255 - $a * 2);
    }
    file_put_contents($f = tempnam(sys_get_temp_dir(), 'parity'), $raw);
    $jobs[] = ['raw' => $f, 'w' => $w, 'h' => $h, 'compute' => $compute];
}
$p = proc_open(['node', __DIR__ . '/parity.js'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
fwrite($pipes[0], json_encode($jobs));
fclose($pipes[0]);
$js = json_decode(stream_get_contents($pipes[1]), true);
proc_close($p);
array_map(static fn($j) => unlink($j['raw']), $jobs);

/** Alle Werte aus $php müssen in $js gleich sein (Toleranz für Gleitkomma). */
function same(mixed $php, mixed $js): bool
{
    if (is_array($php)) {
        if (!is_array($js)) return false;
        foreach ($php as $k => $v) if (!same($v, $js[$k] ?? null)) return false;
        return true;
    }
    return is_numeric($php) && is_numeric($js) ? abs($php - $js) < 1e-6 : $php === $js;
}
$fail = 0;
foreach (array_keys($images) as $i => $name) {
    $d = Placement::autoDetect($images[$name]);
    $ok = isset($js[$i]) && same($d, $js[$i]['detect']) && ($d === null) === ($js[$i]['detect'] === null);
    echo ($ok ? 'ok   ' : 'FAIL ') . "Erkennung: $name\n";
    if (!$ok) { $fail++; echo json_encode($d), "\n", json_encode($js[$i]['detect'] ?? null), "\n"; }
    if (!$d) continue;
    $bad = 0;
    foreach ($compute as $k => $c) if (!same(Placement::compute($c + ['points' => $d]), $js[$i]['compute'][$k])) $bad++;
    echo ($bad ? 'FAIL ' : 'ok   ') . "Platzierung: $name (" . count($compute) . " Fälle)\n";
    $fail += $bad;
}
exit($fail ? 1 : 0);
