<?php
// Kopiere diese Datei nach config.php und trage die echten Werte ein.
// config.php wird NICHT ins Repository eingecheckt.
return [
    // Passwort für den Zugang zur App (einfacher Schutz für das Team)
    'app_password' => 'bitte-aendern',

    // Odoo (nur lesender Zugriff)
    'odoo' => [
        'url'      => 'https://stick1.odoo.com',
        'db'       => 'stick1',           // Datenbankname (bei Odoo.com meist die Subdomain)
        'login'    => 'info@stick.at',
        'api_key'  => 'ODOO-API-KEY',      // Odoo: Einstellungen > Benutzer > Konto-Sicherheit > API-Schlüssel
        'company_id' => 2,                // Stick.at
    ],

    // Namen der Varianten-Attribute in Odoo (Kleinbuchstaben, mehrere Schreibweisen möglich)
    'attributes' => [
        'colour' => ['colour', 'color', 'farbe'],
        'size'   => ['size', 'größe', 'groesse'],
    ],

    // Positionsregeln (cm). Größen in Reihenfolge; Damen = Herren.
    'rules' => [
        'size_order'     => ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL', '5XL', '6XL'],
        'chest_base_cm'  => 6.5,   // linke/rechte Brust, Größe XS
        'chest_step_cm'  => 0.5,   // pro Größe
        'back_base_cm'   => 7.0,   // Rücken mittig, Größe XS
        'back_step_cm'   => 1.0,   // pro Größe
        // Tiefe eines normalen Rundhalskragens vorne, gemessen vom Schulterpunkt (Kragen trifft Schulternaht).
        // Vorderseite: Abstand wird immer ab Schulterpunkt + diesem Wert gemessen, egal welche Kragenform (laut Sebi ca. 10 cm).
        'reference_collar_depth_cm' => 10.0,
        // Abstand bis 'top' (Logo-Oberkante) oder 'center' (Logomitte)
        'distance_to' => 'top',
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

    // Cotton Classics Bilddatenbank (FTP): flache Rückenansichten und PDF-Größentabellen.
    // Ordner: {base_dir}/{Marke aus Odoo}/{Modell}/Packshot  bzw.  .../Groessentabelle
    // Dateien: "(PS) (02.8010) - Daiber 8010 [black] [Rücken] (1).jpg"
    'ftp' => [
        'enabled'  => false,
        'host'     => '',
        'port'     => 21,
        'ssl'      => false,
        'user'     => '',
        'password' => '',
        'base_dir' => '/picture_db/LeserlicheDateinamen/Alle_72Dpi',
    ],
];
