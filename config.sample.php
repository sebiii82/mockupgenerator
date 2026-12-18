<?php
// Kopiere diese Datei nach config.php und trage die echten Werte ein.
// config.php wird NICHT ins Repository eingecheckt.
return [
    // Passwort für den Zugang zur App (einfacher Schutz für das Team)
    'app_password' => 'bitte-aendern',

    // Positionsregeln (cm). Größen in Reihenfolge; Damen = Herren.
    'rules' => [
        'size_order'     => ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL', '5XL', '6XL'],
        'chest_base_cm'  => 7.5,   // linke/rechte Brust, Größe XS
        'chest_step_cm'  => 0.5,   // pro Größe
        'back_base_cm'   => 7.0,   // Rücken mittig, Größe XS
        'back_step_cm'   => 1.0,   // pro Größe
        // Tiefe eines normalen Rundhalskragens vorne, gemessen vom Schulterpunkt (Kragen trifft Schulternaht).
        // Vorderseite: Abstand wird immer ab Schulterpunkt + diesem Wert gemessen, egal welche Kragenform (laut Sebi ca. 10 cm).
        'reference_collar_depth_cm' => 10.0,
        // Abstand bis 'top' (Logo-Oberkante) oder 'center' (Logomitte)
        'distance_to' => 'top',
        // Vorderseite: Logo-Unterkante mindestens so viele cm über der Achsellinie (Brustlinie), sonst wird es angehoben
        'armpit_clearance_cm' => 2.5,
    ],

    // Corporate Identity für das Freigabe-PDF
    'ci' => [
        'company'   => 'stick.at',
        'address'   => 'Wien',
        'web'       => 'www.stick.at',
        'email'     => 'info@stick.at',
        'color'     => '#1a1a1a',   // Hauptfarbe (bitte durch CI-Farbe ersetzen)
        'accent'    => '#c8102e',   // Akzentfarbe (bitte durch CI-Farbe ersetzen)
        'logo_file' => 'assets/stickat-logo.png', // optional, PNG
    ],

    // Cotton Classics Bilddatenbank (FTP): einzige Quelle für Artikel, Packshots und Größentabellen.
    // Ordner: {base_dir}/{Marke}/{Modell}/Packshot  bzw.  .../Groessentabelle
    // Dateien: "(PS) (02.8010) - Daiber 8010 [black] [Rücken] (1).jpg"
    'ftp' => [
        'host'     => '',
        'port'     => 21,
        'ssl'      => false,
        'user'     => '',
        'password' => '',
        'base_dir' => '/picture_db/LeserlicheDateinamen/Alle_72Dpi',
    ],
];
