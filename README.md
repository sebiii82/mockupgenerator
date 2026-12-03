# stick.at Mockup-Generator

Web-App, die Logos maßstabsgetreu auf Textil-Packshots aus Odoo setzt und daraus ein PNG
sowie ein Freigabe-PDF im stick.at-Stil erzeugt. Odoo wird **nur gelesen**.

## So funktioniert es

1. Artikel in Odoo suchen (Name, Artikelnummer, Marke), Farbe und Größe wählen.
   Der Packshot ist das Variantenbild aus Odoo (flache Vorderseite, eins pro Farbe).
2. **Maßtabelle:** Die halbe Brustweite pro Größe kommt aus der Maßtabelle am Artikel.
   PDF-Datenblätter liest der Server (braucht `pdftotext`), Bild-Tabellen (JPG/PNG aus Odoo oder vom
   Cotton-Classics-FTP) liest der Browser per Texterkennung (tesseract.js, liegt in `assets/vendor/tesseract`).
   Die Werte werden einmal pro Artikel gespeichert (in der App, nicht in Odoo) und sind jederzeit korrigierbar.
3. **Maßstab:** Breite der Brustlinie im Bild (Pixel) ÷ halbe Brustweite (cm) = Pixel pro cm.
   Die Punkte werden automatisch erkannt und lassen sich unter „Punkte anpassen“ verschieben.
   Ein aufgesetzter Kragen (Polo) zählt nicht: Der Schulterpunkt liegt am Fuß des Kragens auf der Schulterlinie.
   Angepasste Punkte werden pro Bild gespeichert.
4. **Logos** hochladen (PNG/SVG mit transparentem Hintergrund), Breite in cm und Position wählen.
5. **Export:** PNG der aktuellen Ansicht oder Freigabe-PDF mit Bemaßung und Unterschriftsfeld.

## Positionsregeln (in `config.php` einstellbar)

| Position | Waagrecht | Senkrecht |
|---|---|---|
| Linke Brust | Logomitte senkrecht unter dem Punkt, wo Kragen und Schulternaht sich treffen (Träger-links = im Bild rechts) | Schulterpunkt + 10 cm + Abstand: XS 6,5 cm, +0,5 cm pro Größe |
| Rechte Brust | gespiegelt | wie linke Brust |
| Rücken mittig | Mitte zwischen den Schulterpunkten | XS 7 cm unter Kragen, +1 cm pro Größe |

- Damengrößen haben dieselben Abstände wie Herrengrößen.
- **Vorderseite:** Gemessen wird nie vom tatsächlichen Kragen, sondern ab Schulterpunkt + 10 cm
  (Tiefe eines normalen Rundhalsausschnitts). So sitzt das Logo bei Rundhals, V-Ausschnitt und Polo gleich.
- **Rückseite:** gemessen ab der Kragenunterkante hinten in der Mitte.
- Der Abstand wird standardmäßig bis zur **Logo-Oberkante** gemessen (`distance_to` = `top` oder `center`).

## Installation auf all-inkl

Voraussetzung: PHP 8.1 oder neuer mit `curl` (bei all-inkl Standard). Optional `pdftotext` für das
automatische Lesen der PDF-Maßtabellen und die PHP-Erweiterung `ftp` für Cotton-Classics-Rückenbilder.

1. Ordner per FTP/SFTP hochladen, z. B. nach `mockup.stick.at` oder `stick.at/mockup/`.
2. `config.sample.php` nach `config.php` kopieren und ausfüllen:
   - `app_password`: Passwort für das Team
   - `odoo.db`, `odoo.login`, `odoo.api_key`: In Odoo unter *Mein Profil → Konto-Sicherheit → Neuer API-Schlüssel*.
     Am besten einen eigenen Benutzer mit reinen Leserechten auf Produkte anlegen.
   - `ci`: Farben, Kontaktdaten, Logo-Datei (PNG) für das Freigabe-PDF
3. Der Ordner `data/` muss für PHP beschreibbar sein (Cache, Maßtabellen, Punkte, Rückenbilder).
   Er ist per `.htaccess` gegen direkten Zugriff gesperrt.
4. HTTPS aktivieren (all-inkl: Let's Encrypt im KAS).

## Rückenansichten und Größentabellen vom Cotton-Classics-FTP

Flache Rückenansichten gibt es nicht in Odoo. Mit `ftp.enabled = true` holt die App sie automatisch aus der
Bilddatenbank von Cotton Classics:

```
/picture_db/LeserlicheDateinamen/Alle_72Dpi/{Marke}/{Modell}/Packshot/
    (PS) (02.8010) - Daiber 8010 [white] [Rücken] (1).jpg
```

- **Marke** = Feld „Marke“ (`x_studio_hersteller`) in Odoo, z. B. „James & Nicholson“
- **Modell** = Nummer im Odoo-Namen („Daiber | 8010 - …“ → 8010), sonst Hersteller-Artikelnummer
- **Farbe** = Farbvariante in Odoo, muss mit dem Namen in eckigen Klammern übereinstimmen (Groß-/Kleinschreibung egal)

Zusätzlich liest „Aus PDF lesen“ PDF-Dateien im Ordner `Groessentabelle`. Wird nichts gefunden,
kann man unter „Hinten“ weiterhin ein Rückenbild hochladen.

## Entwicklung und Tests

```bash
php tests/SizeChartTest.php      # Maßtabellen-Erkennung
php tests/CottonClassicsFtpTest.php  # Dateinamen auf dem FTP
node tests/placement.test.js     # Positionsregeln und Auto-Erkennung
php -S 127.0.0.1:8080            # lokal starten (config.php nötig)
```

Verwendete Bibliotheken (lokal unter `assets/vendor/`): [jsPDF](https://github.com/parallax/jsPDF) 4.2.1 (MIT), [tesseract.js](https://github.com/naptha/tesseract.js) 7.0.0 (Apache-2.0) mit englischen Sprachdaten.
