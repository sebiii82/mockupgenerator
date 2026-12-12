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

Voraussetzung: PHP 8.1 oder neuer mit der Erweiterung `ftp` (bei all-inkl Standard). Optional `pdftotext`
für das Lesen von PDF-Größentabellen.

1. Ordner per FTP/SFTP hochladen, z. B. nach `mockup.stick.at` oder `stick.at/mockup/`.
2. `config.sample.php` nach `config.php` kopieren und ausfüllen:
   - `app_password`: Passwort für das Team
   - `ftp`: Host, Benutzer und Passwort für die Cotton-Classics-Bilddatenbank
   - `ci`: Farben, Kontaktdaten, Fußzeile, Logo-Datei (PNG) für das Freigabe-PDF (optional, Standard ist stick.at)
   - `odoo` (optional): URL, Datenbank, Benutzer und API-Schlüssel, damit die Größentabelle aus Odoo kommt.
     Der Zugang wird nur lesend verwendet.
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
php -S 127.0.0.1:8080            # lokal starten (config.php nötig)
```

Verwendete Bibliotheken (lokal unter `assets/vendor/`): [jsPDF](https://github.com/parallax/jsPDF) 4.2.1 (MIT), [tesseract.js](https://github.com/naptha/tesseract.js) 7.0.0 (Apache-2.0) mit englischen Sprachdaten.
Schriften: [Inter](https://github.com/rsms/inter) und [Plus Jakarta Sans](https://github.com/tokotype/PlusJakartaSans) (SIL OFL 1.1), auf Latin-1 reduziert.
