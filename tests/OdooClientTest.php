<?php
require __DIR__ . '/../lib/OdooClient.php';

$fail = 0;
function check($name, $cond) { global $fail; echo ($cond ? "ok   " : "FAIL ") . $name . "\n"; if (!$cond) $fail++; }

// Produktdokumente wie in Odoo am Artikel "Daiber | 8010 - Herren Bio Piqué Polo"
$docs = [
    ['id' => 1, 'name' => 'Datenblatt 8010.pdf', 'mimetype' => 'application/pdf', 'ir_attachment_id' => [11, 'x']],
    ['id' => 2, 'name' => 'CC Größentabelle GT02.8010_NV_1.pdf', 'mimetype' => 'application/pdf', 'ir_attachment_id' => [12, 'x']],
    ['id' => 3, 'name' => 'CC Größentabelle GT02.8010_NV_1.jpg', 'mimetype' => 'image/jpeg', 'ir_attachment_id' => [13, 'x']],
    ['id' => 4, 'name' => 'Lifestyle.jpg', 'mimetype' => 'image/jpeg', 'ir_attachment_id' => [14, 'x']],
];
check('Größentabelle als Bild bevorzugt', OdooClient::pickChart($docs)['id'] === 3);
check('ohne Bild: Größentabelle als PDF', OdooClient::pickChart(array_slice($docs, 0, 2))['id'] === 2);
check('Stanley/Stella "Size Guide" erkannt', OdooClient::pickChart([
    ['id' => 5, 'name' => 'Foto.png', 'mimetype' => 'image/png', 'ir_attachment_id' => [15, 'x']],
    ['id' => 6, 'name' => 'STTU169 Size Guide.jpg', 'mimetype' => 'image/jpeg', 'ir_attachment_id' => [16, 'x']],
])['id'] === 6);
check('keine Dokumente: null', OdooClient::pickChart([]) === null);
check('andere Dateitypen ignoriert', OdooClient::pickChart([['id' => 7, 'name' => 'Größentabelle.xlsx', 'mimetype' => 'application/vnd.ms-excel', 'ir_attachment_id' => [17, 'x']]]) === null);
check('ohne Zugangsdaten nicht konfiguriert', !OdooClient::configured(['url' => 'https://stick1.odoo.com', 'db' => '', 'login' => '', 'api_key' => '']));

exit($fail ? 1 : 0);
