# stick.at Mockup-Generator

Web-App, die Logos maßstabsgetreu auf Textil-Packshots aus der Bilddatenbank von Cotton Classics (FTP)
setzt und daraus ein PNG sowie ein Freigabe-PDF im stick.at-Stil erzeugt. Der FTP wird **nur gelesen**.
Vorerst beschränkt auf das Cotton-Classics-Sortiment.

## So funktioniert es

1. Artikel suchen (Modellnummer, Marke oder Name), Farbe und Größe wählen. Der Katalog sind die Ordner
   `{Marke}/{Modell}` auf dem FTP, Farben und Ansichten kommen aus den Packshot-Dateinamen.
2. **Maßtabelle:** Die halbe Brustweite pro Größe kommt aus der Größentabelle des Artikels.
   Sie kommt aus dem FTP-Ordner `Groessentabelle`: PDFs liest der Server (braucht `pdftotext`), Bilder liest
   der Browser per Texterkennung (tesseract.js, liegt in `assets/vendor/tesseract`). Die Werte werden einmal
   pro Artikel gespeichert und sind jederzeit korrigierbar. Die Größenauswahl folgt der Tabelle.
3. **Maßstab:** Breite der Brustlinie im Bild (Pixel) ÷ halbe Brustweite (cm) = Pixel pro cm.
   Die Punkte werden automatisch erkannt und lassen sich unter „Punkte anpassen“ verschieben.
   Ein aufgesetzter Kragen (Polo) zählt nicht: Der Schulterpunkt liegt am Fuß des Kragens auf der Schulterlinie.
   Angepasste Punkte werden pro Bild gespeichert.
4. **Logos** hochladen (PNG/SVG mit transparentem Hintergrund), Breite in cm und Position wählen.
5. **Export:** PNG der aktuellen Ansicht oder Freigabe-PDF mit Bemaßung und Unterschriftsfeld.

## Freigabe-PDF (stick.at-CI)

- **Seite 1:** stick.at-Logo oben links, Titel rechts, Eckdaten (Kunde, Auftrag, Artikel, Farbe/Größe),
  Mockup mit Bemaßung, Tabelle der Veredelungen, Unterschriftsfeld.
- **Seite 2:** Größentabelle des Artikels und die halbe Brustweite pro Größe (gewählte Größe hervorgehoben).
  Die Tabelle kommt aus **Odoo** (Produktdokument am Artikel „Marke | Modell - …“, z. B. „CC Größentabelle GT02.8010“),
  sonst aus dem FTP-Ordner `Groessentabelle`. PDF-Tabellen werden mit `pdftoppm` in ein Bild umgewandelt.
- **Fußzeile** auf jeder Seite wie in den Odoo-Belegen: Kontakt, USt, Adresse, Bank (`ci.footer` in `config.php`).
- **CI wie auf stick.at:** Navy `#0a2d40`, Blau `#4897b9`, helles Aqua `#f4fdfd`; Schriften Plus Jakarta Sans
  (Überschriften) und Inter (Text). Die Schriften liegen unter `assets/fonts/` (SIL Open Font License) und werden
  ins PDF eingebettet. Fehlen CI-Werte in `config.php`, nimmt die App diese Standards.

## Mockup ans Odoo-Angebot hängen

Ist Odoo in `config.php` eingerichtet, erscheint unter „4. Freigabe“ der Knopf **An Odoo-Angebot hängen**.

1. Bei „Angebot / Auftrag“ die Nummer eingeben (z. B. `S01029`, oder nur `1029`). Die App zeigt Kunde und Status
   des Angebots zur Kontrolle und füllt das Feld „Kunde“, wenn es leer ist.
2. Auf **An Odoo-Angebot hängen** klicken. Die App erzeugt das Freigabe-PDF und
   - hängt es (und auf Wunsch die PNGs) als Anhang mit einer Notiz in den Chatter des Angebots,
   - fügt es mit „Als Seite ins Angebots-PDF einfügen“ als Seite **nach dem Angebot** ins Angebots-PDF ein
     (Odoo-Reiter „Angebotsersteller“, Modul `sale_pdf_quote_builder`). Damit geht das Mockup beim
     „Per E-Mail senden“ automatisch mit dem Angebot an den Kunden.
3. Wird dasselbe Mockup (Artikel, Farbe, Größe) erneut angehängt, ersetzt die App die Seite im Angebots-PDF.
   Im Chatter bleibt jede Version als eigener Anhang erhalten.

Hinweise:
- Odoo fügt Zusatzseiten nur in Angebote ein (Status Angebot / Angebot gesendet), nicht in bestätigte Aufträge.
  Bei Aufträgen hängt die App nur im Chatter an.
- Die Seiten sind in Odoo „Kopf- und Fußzeilen“ des Angebotserstellers (Verkauf > Konfiguration > Angebotsersteller)
  mit der Beschreibung `mockup-generator|order:…`. Seiten von bestätigten oder stornierten Angeboten archiviert die App
  automatisch, damit die Auswahl in anderen Angeboten übersichtlich bleibt. Eine Seite lässt sich im Angebot im Reiter
  „Angebotsersteller“ jederzeit abwählen.
- Ohne Seite im PDF: `'quote_pdf' => false` im Abschnitt `odoo`.

## Schnittstelle (REST und MCP)

Mockups lassen sich auch von außen anfordern, z. B. aus Lovable: per MCP (`mcp.php`) im Chat und per REST (`/v1/…`)
aus fertigen Apps. Einrichtung und Beschreibung: [docs/SCHNITTSTELLE.md](docs/SCHNITTSTELLE.md).
Ohne Schlüssel in `config.php` (Abschnitt `api`) ist die Schnittstelle abgeschaltet.

Der Server rechnet dabei selbst: `lib/Placement.php` ist die PHP-Fassung von `assets/placement.js`.
Änderungen an den Positionsregeln immer in beiden Dateien machen, `tests/PlacementParityTest.php` vergleicht sie.

## Positionsregeln (in `config.php` einstellbar)

| Position | Waagrecht | Senkrecht |
|---|---|---|
| Linke Brust | Logomitte senkrecht unter dem Punkt, wo Kragen und Schulternaht sich treffen (Träger-links = im Bild rechts) | Schulterpunkt + 10 cm + Abstand: XS 7,5 cm, +0,5 cm pro Größe. Logo-Unterkante mind. 2,5 cm über der Achsellinie, sonst wird es angehoben |
| Rechte Brust | gespiegelt | wie linke Brust |
| Rücken mittig | Mitte zwischen den Schulterpunkten | XS 7 cm unter Kragen, +1 cm pro Größe |

- Damengrößen haben dieselben Abstände wie Herrengrößen.
- **Vorderseite:** Gemessen wird nie vom tatsächlichen Kragen, sondern ab Schulterpunkt + 10 cm
  (Tiefe eines normalen Rundhalsausschnitts). So sitzt das Logo bei Rundhals, V-Ausschnitt und Polo gleich.
- **Rückseite:** gemessen ab der Kragenunterkante hinten in der Mitte.
- Der Abstand wird standardmäßig bis zur **Logo-Oberkante** gemessen (`distance_to` = `top` oder `center`).

## Installation auf all-inkl

Voraussetzung: PHP 8.1 oder neuer mit der Erweiterung `ftp` (bei all-inkl Standard), für die Schnittstelle auch `gd` und `curl`. Optional `pdftotext`
für das Lesen von PDF-Größentabellen.

1. Ordner per FTP/SFTP hochladen, z. B. nach `mockup.stick.at` oder `stick.at/mockup/`.
2. `config.sample.php` nach `config.php` kopieren und ausfüllen:
   - `app_password`: Passwort für das Team
   - `ftp`: Host, Benutzer und Passwort für die Cotton-Classics-Bilddatenbank
   - `ci`: Farben, Kontaktdaten, Fußzeile, Logo-Datei (PNG) für das Freigabe-PDF (optional, Standard ist stick.at)
   - `odoo` (optional): URL, Datenbank, Benutzer und API-Schlüssel, damit die Größentabelle aus Odoo kommt
     und Mockups ans Angebot gehängt werden können. Geschrieben wird nur auf Knopfdruck (siehe oben).
3. Der Ordner `data/` muss für PHP beschreibbar sein (Cache, Maßtabellen, Punkte, Rückenbilder).
   Er ist per `.htaccess` gegen direkten Zugriff gesperrt.
4. HTTPS aktivieren (all-inkl: Let's Encrypt im KAS).

## Aufbau am Cotton-Classics-FTP

```
/picture_db/LeserlicheDateinamen/Alle_72Dpi/{Marke}/{Modell}/Packshot/
    (PS) (02.8010) - Daiber 8010 [white] [Front] (1).jpg
    (PS) (02.8010) - Daiber 8010 [white] [Rücken] (1).jpg
/picture_db/LeserlicheDateinamen/Alle_72Dpi/{Marke}/{Modell}/Groessentabelle/
```

- Der Katalog (alle Marken und Modelle) wird beim ersten Suchen aufgebaut und eine Woche gemerkt.
- Der Artikelname („Daiber 8010“) kommt aus den Dateinamen und ist suchbar, sobald der Artikel einmal geöffnet wurde.
- Fehlt am FTP eine Rückenansicht, kann man unter „Hinten“ ein Bild hochladen.

## Entwicklung und Tests

```bash
php tests/SizeChartTest.php      # Maßtabellen-Erkennung
php tests/CottonClassicsFtpTest.php  # Dateinamen auf dem FTP
php tests/OdooClientTest.php     # Auswahl der Größentabelle aus den Odoo-Produktdokumenten
node tests/placement.test.js     # Positionsregeln und Auto-Erkennung
php tests/PlacementParityTest.php    # PHP- und Browser-Fassung rechnen gleich (braucht node)
php tests/SchnittstelleTest.php      # REST-Logik und MCP
php -S 127.0.0.1:8080            # lokal starten (config.php nötig)
```

Verwendete Bibliotheken (lokal unter `assets/vendor/`): [jsPDF](https://github.com/parallax/jsPDF) 4.2.1 (MIT), [tesseract.js](https://github.com/naptha/tesseract.js) 7.0.0 (Apache-2.0) mit englischen Sprachdaten.
Schriften: [Inter](https://github.com/rsms/inter) und [Plus Jakarta Sans](https://github.com/tokotype/PlusJakartaSans) (SIL OFL 1.1), auf Latin-1 reduziert.
