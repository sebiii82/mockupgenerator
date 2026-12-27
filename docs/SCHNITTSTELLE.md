# Schnittstelle: Mockups aus Lovable und anderen Programmen

Zwei Zugänge zum selben Mockup-Generator:

| Zugang | Adresse | Wofür |
|---|---|---|
| MCP | `https://mockup.stick.at/mcp.php` | Im Lovable-Chat (oder in Claude) ein Mockup anfordern |
| REST | `https://mockup.stick.at/v1/…` | Eine fertige App holt sich Mockups selbst, während sie läuft |

Beide rechnen wie die Web-App: gleiche Packshots, Maßtabellen, angepasste Punkte und Positionsregeln.
Das Ergebnis ist ein PNG je Ansicht. Das Freigabe-PDF gibt es nur in der Web-App.

## Einrichten

1. Dateien hochladen, auch die `.htaccess` (sie leitet `/v1/…` weiter und reicht den Schlüssel durch).
2. In `config.php` vor dem Abschnitt `'ftp'` einfügen und einen eigenen Schlüssel eintragen
   (mindestens 32 Zeichen, nur Buchstaben und Ziffern, z. B. aus einem Passwortmanager):

   ```php
   'api' => [
       'keys' => ['Lovable' => 'HIER-DER-SCHLÜSSEL'],
       'keep_days' => 90,        // so lange bleiben die Bild-Links gültig
       'max_per_minute' => 30,
   ],
   ```
3. Prüfen: `https://mockup.stick.at/v1/status` im Browser öffnen. Richtig ist die Meldung
   „API-Schlüssel fehlt oder ist falsch“. Kommt „404“, fehlt die neue `.htaccess`.

Pro Programm einen eigenen Schlüssel anlegen. Wird eine Zeile gelöscht, ist dieser Schlüssel sofort gesperrt.

### Lovable: MCP für den Chat

Connectors → **Add custom** → **MCP server**: Name „Mockup Generator“, Server URL `https://mockup.stick.at/mcp.php`,
Authentifizierung **Bearer token or API key**, Schlüssel eintragen, **Add server**.
Danach im Chat zum Beispiel: „Erstelle ein Mockup: Modell 8010 in navy, Größe M, unser Logo 9 cm auf der linken Brust.“

### Lovable: REST für fertige Apps

Connectors → **Add custom** → **Custom connector** (Rolle Admin oder Owner):

- Authentifizierung: **API key in a custom header**, Header name `X-Api-Key`
- API base URL: `https://mockup.stick.at`
- Test request: `GET /v1/status`
- Agent knowledge: diese Datei hochladen

Der Schlüssel darf nie in den Browser-Code einer App. Der Aufruf läuft immer über den Server (Connector oder Edge Function).

## MCP-Werkzeuge

| Werkzeug | Zweck |
|---|---|
| `artikel_suchen` | Marke und Modell finden |
| `artikel_details` | Farben, Ansichten, halbe Brustweite pro Größe |
| `groessentabelle_ansehen` | Größentabelle als Bild, falls keine Werte gespeichert sind |
| `mockup_erstellen` | Mockup als PNG mit Link |

## REST-API

Schlüssel in jedem Aufruf als `X-Api-Key: …` oder `Authorization: Bearer …`.

### `GET /v1/status`
`{"ok": true, "schluessel": "Lovable"}`

### `GET /v1/artikel?suche=8010`
`{"artikel": [{"marke": "James & Nicholson", "modell": "8010", "name": "Daiber 8010"}]}` (höchstens 50 Treffer)

### `GET /v1/artikel/details?modell=8010&marke=James%20%26%20Nicholson`
`marke` darf fehlen, wenn das Modell eindeutig ist.

```json
{
  "marke": "James & Nicholson", "modell": "8010", "name": "Daiber 8010",
  "farben": [{"name": "navy", "vorne": true, "hinten": true}],
  "halbe_brustweite_cm": {"S": 48, "M": 52, "L": 56},
  "hinweis": null
}
```

### `GET /v1/artikel/groessentabelle?modell=8010`
Liefert die Größentabelle des Herstellers als Bild.

### `POST /v1/mockups`

```json
{
  "marke": "James & Nicholson",
  "modell": "8010",
  "farbe": "navy",
  "groesse": "M",
  "logos": [
    {"position": "linke_brust", "breite_cm": 9, "url": "https://example.com/logo.png"},
    {"position": "ruecken_mittig", "breite_cm": 28, "url": "https://example.com/logo-gross.png"}
  ]
}
```

- `position`: `linke_brust`, `rechte_brust` (vom Träger aus gesehen) oder `ruecken_mittig`
- `breite_cm`: 1 bis 45. Die Höhe ergibt sich aus dem Logo.
- `url` (öffentliche https-Adresse) oder `base64`. PNG mit transparentem Hintergrund, JPG oder WebP, höchstens 10 MB. **Kein SVG.**
- `groesse`: ohne Angabe M
- `halbe_brustweite_cm`: nur nötig, wenn für den Artikel keine Maßtabelle gespeichert ist

Antwort (Status 201):

```json
{
  "artikel": {"marke": "James & Nicholson", "modell": "8010", "name": "Daiber 8010", "farbe": "navy", "groesse": "M"},
  "halbe_brustweite_cm": 52,
  "bilder": [{"ansicht": "vorne", "punkte": "automatisch", "breite_px": 800, "hoehe_px": 1025,
              "id": "735a…", "url": "https://mockup.stick.at/v1/mockups/735a….png", "gueltig_bis": "2027-03-27"}],
  "logos": [{"position": "linke_brust", "ansicht": "vorne", "breite_cm": 9, "hoehe_cm": 3, "abstand_cm": 8.5, "angehoben_cm": 0}],
  "hinweise": []
}
```

- Der Bild-Link funktioniert ohne Schlüssel und läuft nach `gueltig_bis` ab. Für dauerhafte Verwendung das Bild selbst speichern.
- `punkte`: `gespeichert` (in der App angepasst), `automatisch` (erkannt) oder `geschätzt` (Textil nicht erkannt, bitte in der App prüfen).

### Fehler

`{"fehler": {"code": "farbe_unbekannt", "text": "…", "farben": ["navy", "white"]}}`

| Status | `code` |
|---|---|
| 401 | `nicht_angemeldet` |
| 404 | `artikel_nicht_gefunden`, `bild_fehlt`, `groessentabelle_fehlt`, `nicht_gefunden` |
| 422 | `eingabe_ungueltig`, `artikel_mehrdeutig` (mit `marken`), `farbe_unbekannt` (mit `farben`), `groesse_unbekannt`, `masstabelle_fehlt`, `position_unbekannt`, `logo_ungueltig`, `logo_svg`, `logo_nicht_erreichbar` |
| 429 | `zu_viele_anfragen` |
| 503 | `nicht_eingerichtet` |

`masstabelle_fehlt`: Den Artikel einmal in der Web-App öffnen. Sie liest die Tabelle per Texterkennung und speichert sie für alle weiteren Aufrufe.
