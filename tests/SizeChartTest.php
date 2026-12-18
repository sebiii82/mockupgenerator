<?php
require __DIR__ . '/../lib/SizeChart.php';

$fail = 0;
function check($name, $cond) { global $fail; echo ($cond ? "ok   " : "FAIL ") . $name . "\n"; if (!$cond) $fail++; }

// Auszug aus dem Stanley/Stella Datenblatt STTU169 (Text, wie Odoo ihn extrahiert)
$sttu169 = "Size Guide\n\nMeasurement in cm\n\nXXS\n\nXS\n\nS\n\nM\n\nL\n\nXL\n\nXXL\n\n3XL\n\n4XL\n\n5XL\n\nA - Half Chest\n\n45.5\n\n47.5\n\n49.5\n\n53.5\n\n56.5\n\n59.5\n\n63.5\n\n67.5\n\n72.5\n\n77.5\n\nB - Body Length\n\n62\n\n65";
$r = SizeChart::parseHalfChest($sttu169);
check('STTU169: 10 Größen', count($r) === 10);
check('STTU169: M = 53.5', ($r['M'] ?? null) === 53.5);
check('STTU169: 5XL = 77.5', ($r['5XL'] ?? null) === 77.5);

$de = "Größe S M L XL 2XL 1/2 Brustweite 48 51 54 57 60 Länge 70 72 74 76 78";
$r = SizeChart::parseHalfChest($de);
check('Deutsch: XXL aus 2XL', ($r['XXL'] ?? null) === 60.0);
check('Deutsch: S = 48', ($r['S'] ?? null) === 48.0);

check('Kein Treffer ohne Brust-Zeile', SizeChart::parseHalfChest("XS S M L Länge 60 62 64 66") === []);

// Texterkennung einer J&N/Daiber-Größentabelle (Bild vom Cotton-Classics-FTP)
$ocr = "measurements in S M L XL XXL 3XL\ncm\n1/2 chest: 48,00 cm 52,00 cm 56,00 cm 60,00 cm 64,00 cm 68,00 cm\n1/2 bottom width: 48,00 cm 52,00 cm 56,00 cm 60,00 cm 64,00 cm 68,00 cm\nlength from 70,00 cm 72,00 cm 74,00 cm 76,00 cm 78,00 cm 84,00 cm\nshoulder:\nsleeve length: 22,00 cm 23,00 cm 24,00 cm 25,00 cm 26,00 cm 28,00 cm";
$r = SizeChart::parseHalfChest($ocr);
check('OCR Daiber 8010: 6 Größen', count($r) === 6);
check('OCR Daiber 8010: M = 52', ($r['M'] ?? null) === 52.0);
check('OCR Daiber 8010: 3XL = 68', ($r['3XL'] ?? null) === 68.0);
check('Komma mit zwei Stellen: 52,50', (SizeChart::parseHalfChest("S M 1/2 chest: 48,25 cm 52,50 cm")['M'] ?? null) === 52.5);

$real = "measurements in Ss Mm L XL XXL 3XL\ncm\n\n1/2 chest: 48,00 cm 52,00 em 56,00 cm 60,00 cm 64,00 cm 68,00 cm\n1/2 bottom width: 48,00 cm 52,00 cm";
check('Echte OCR-Ausgabe ("Ss Mm", "em")', (SizeChart::parseHalfChest($real)['S'] ?? null) === 48.0 && (SizeChart::parseHalfChest($real)['3XL'] ?? null) === 68.0);

exit($fail ? 1 : 0);
