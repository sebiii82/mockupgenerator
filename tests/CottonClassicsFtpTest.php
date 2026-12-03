<?php
require __DIR__ . '/../lib/CottonClassicsFtp.php';

$fail = 0;
function check($name, $cond) { global $fail; echo ($cond ? "ok   " : "FAIL ") . $name . "\n"; if (!$cond) $fail++; }

$dir = '/picture_db/LeserlicheDateinamen/Alle_72Dpi/James & Nicholson/8010/Packshot';
$files = array_map(fn($f) => "$dir/$f", [
    '(PS) (02.8010) - Daiber  8010 [black heather] [Front] (1).jpg',
    '(PS) (02.8010) - Daiber  8010 [black heather] [Links] (1).jpg',
    '(PS) (02.8010) - Daiber  8010 [black heather] [Rücken] (1).jpg',
    '(PS) (02.8010) - Daiber  8010 [black] [Front] (1).jpg',
    '(PS) (02.8010) - Daiber  8010 [black] [Rücken] (1).jpg',
    "(PS) (02.8010) - Daiber  8010 [white] [R\xfccken] (1).jpg", // Latin-1
    '(PS) (02.8010) - Daiber  8010 [white] [Front] (2).jpg',
    '(PS) (02.8010) - Daiber  8010 [white] [Front] (1).jpg',
]);

check('Modell aus Odoo-Name', CottonClassicsFtp::modelFromName('Daiber | 8010 - Herren Bio Piqué Polo') === '8010');
check('Modell mit Präfix', CottonClassicsFtp::modelFromName('[02801000101] Daiber | 8010 - Herren Bio Piqué Polo (S, white)') === '8010');
check('Modell Stanley', CottonClassicsFtp::modelFromName('Stanley/Stella | Creator 2.0', 'STTU169') === 'STTU169');
check('black Rücken (nicht black heather)', basename((string)CottonClassicsFtp::matchPackshot($files, 'black', 'back')) === '(PS) (02.8010) - Daiber  8010 [black] [Rücken] (1).jpg');
check('Black Heather Front, Groß/klein egal', str_contains((string)CottonClassicsFtp::matchPackshot($files, 'Black Heather', 'front'), '[black heather] [Front]'));
check('Latin-1-Umlaut', str_contains((string)CottonClassicsFtp::matchPackshot($files, 'white', 'back'), '[white]'));
check('(1) vor (2)', str_ends_with((string)CottonClassicsFtp::matchPackshot($files, 'white', 'front'), '(1).jpg'));
check('Unbekannte Farbe', CottonClassicsFtp::matchPackshot($files, 'red', 'back') === null);

exit($fail ? 1 : 0);
