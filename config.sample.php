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

    // Corporate Identity für das Freigabe-PDF (stick.at-CI wie auf der Homepage).
    // Alles optional: Fehlende Werte nimmt die App aus dem stick.at-Standard (siehe ciConfig() in api.php).
    'ci' => [
        'company'   => 'stick.at',
        'web'       => 'https://stick.at',
        'email'     => 'info@stick.at',
        'phone'     => '+43 1 803 80 55',
        'color'     => '#0a2d40',   // Navy (Logo-Schriftzug "stick")
        'accent'    => '#4897b9',   // stick.at-Blau (Homepage, ".at")
        'muted'     => '#f4fdfd',   // helles Aqua für Flächen
        'logo_file' => 'assets/stickat-logo.png',
        // Fußzeile wie in den Odoo-Belegen: vier Spalten, je eine Liste von Zeilen
        'footer' => [
            ['info@stick.at', 'https://stick.at', '+43 1 803 80 55'],
            ['USt: ATU43365309'],
            ['Dirmhirngasse 106-108, Top2', '1230 Wien', 'Österreich'],
            ['Oberbank AG', 'IBAN: AT85 1500 0041 1101 5139', 'BIC: OBKLAT2L'],
        ],
    ],

    // Odoo (optional):
    //  - lesend: Größentabelle des Artikels für das Freigabe-PDF (Produktdokument "CC Größentabelle GT02.8010" am Produkt
    //    "Marke | Modell - …"). Ohne Odoo-Zugang nimmt die App die Größentabelle vom Cotton-Classics-FTP.
    //  - schreibend, nur auf Knopfdruck "An Odoo-Angebot hängen": Freigabe-PDF und PNGs als Anhang mit Notiz im Chatter
    //    des Angebots, und (quote_pdf) das Freigabe-PDF als Seite "Nach dem Angebot" im Angebots-PDF.
    // API-Schlüssel: in Odoo unter Mein Profil > Kontosicherheit > Neuer API-Schlüssel.
    // Der Benutzer braucht Verkaufsrechte (Angebote bearbeiten) und für quote_pdf das Recht, Kopf-/Fußseiten anzulegen.
    'odoo' => [
        'url'     => 'https://stick1.odoo.com',
        'db'      => '',   // Datenbankname (bei Odoo Online meist wie die Subdomain, z. B. stick1)
        'login'   => '',   // Benutzer, z. B. info@stick.at
        'api_key' => '',
        // Freigabe-PDF als Seite ins Angebots-PDF einfügen (Odoo-Modul "Angebotsersteller" / sale_pdf_quote_builder)
        'quote_pdf' => true,
    ],

    // Schnittstelle für Lovable und andere Programme (REST unter /v1/, MCP unter /mcp.php), siehe docs/SCHNITTSTELLE.md.
    // Je Programm ein eigener Schlüssel: Name => zufällige Zeichenfolge mit mindestens 32 Zeichen (Buchstaben und Ziffern).
    // Ohne Schlüssel ist die Schnittstelle abgeschaltet. Einen Schlüssel sperren: Zeile löschen.
    'api' => [
        'keys' => [
            'Lovable' => '',
        ],
        'keep_days' => 90,        // so lange bleiben die Bild-Links gültig
        'max_per_minute' => 30,   // höchstens so viele Mockups pro Minute und Schlüssel
        'base_url' => '',         // z. B. https://mockup.stick.at, leer = aus der Anfrage ermitteln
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
