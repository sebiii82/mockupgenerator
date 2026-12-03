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

check('black Rücken (nicht black heather)', basename((string)CottonClassicsFtp::matchPackshot($files, 'black', 'back')) === '(PS) (02.8010) - Daiber  8010 [black] [Rücken] (1).jpg');
check('Black Heather Front, Groß/klein egal', str_contains((string)CottonClassicsFtp::matchPackshot($files, 'Black Heather', 'front'), '[black heather] [Front]'));
check('Latin-1-Umlaut', str_contains((string)CottonClassicsFtp::matchPackshot($files, 'white', 'back'), '[white]'));
check('(1) vor (2)', str_ends_with((string)CottonClassicsFtp::matchPackshot($files, 'white', 'front'), '(1).jpg'));
check('Unbekannte Farbe', CottonClassicsFtp::matchPackshot($files, 'red', 'back') === null);

$info = CottonClassicsFtp::parsePackshots($files);
check('Titel aus Dateiname', $info['title'] === 'Daiber 8010');
check('Farben erkannt', array_keys($info['colours']) === ['black', 'black heather', 'white']);
check('Ansichten je Farbe', isset($info['colours']['black heather']['front'], $info['colours']['black heather']['back'], $info['colours']['black heather']['left']));
check('Front (1) vor (2)', str_ends_with($info['colours']['white']['front'], '(1).jpg'));
check('Ordnerliste ohne Dateien', CottonClassicsFtp::dirsOnly(['/x/8010', '/x/8008B', '/x/readme.txt', '/x/..']) === ['8008B', '8010']);

exit($fail ? 1 : 0);
