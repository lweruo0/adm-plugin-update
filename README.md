# Update eigene GitHub-Plugins (Admidio 5)

Kleines Admidio-Plugin, das eigene, auf GitHub gehostete Admidio-Plugins direkt aus dem
Admin-Bereich aktualisiert.

## Installation

1. Ordner nach `adm_plugins/update` kopieren.
2. `config_sample.php` nach `config.php` kopieren und `github_owner`, ggf. `github_token`
   sowie die Plugin-Liste anpassen.
3. `adm_plugins/update/update.php` als Administrator aufrufen oder wie unten beschrieben im
   Admidio-Menü verlinken.

### Menüpunkt in Admidio anlegen

1. Als Administrator anmelden und in der Navigation **Administration → Menü** öffnen.
2. Oben rechts auf **Menüpunkt anlegen** klicken.
3. Felder ausfüllen:

   | Feld | Wert |
   |---|---|
   | Name | z. B. `Plugin-Updates` |
   | Beschreibung | optional, z. B. `Eigene GitHub-Plugins aktualisieren` |
   | Übergeordneter Menüpunkt | `Administration` (oder ein eigener Bereich wie `Plugins`) |
   | URL | `/adm_plugins/update/update.php` |
   | Icon | `bi-cloud-download` (beliebiges [Bootstrap Icon](https://icons.getbootstrap.com/)) |
   | Sichtbar für | Rolle `Administrator` |

   Die URL wird relativ zum Admidio-Stammverzeichnis angegeben und beginnt mit `/`. Liegt der
   Plugin-Ordner unter einem anderen Namen, den Pfad entsprechend anpassen.
4. Speichern. Der Menüpunkt erscheint sofort in der Navigation; mit den Pfeilen in der
   Menüübersicht lässt sich seine Position verschieben.

Das Plugin prüft die Administrator-Rechte zusätzlich selbst. Die Einschränkung über
„Sichtbar für" blendet den Eintrag lediglich für andere Rollen aus.

## Ablauf eines Updates

1. Das Repository wird über die GitHub-API als ZIP geladen
   (`/repos/{owner}/{repo}/zipball[/{ref}]`). Ohne `ref` wird der Default-Branch verwendet.
2. Das ZIP wird in ein Temp-Verzeichnis unterhalb von `adm_my_files` entpackt und auf
   Pfadausbrüche geprüft.
3. Die in `preserve_files` gelisteten Dateien (Standard: `config.php`) werden aus dem
   installierten Plugin in den neuen Ordner übernommen.
4. Der bestehende Ordner wird nach `<ordner>-old` verschoben und der neue an seine Stelle
   gesetzt. Schlägt das fehl, wird der alte Ordner zurückgeholt.
5. Nach erfolgreichem Tausch werden Backup und Temp-Verzeichnis gelöscht.

Updates werden ausschließlich per POST mit Admidio-CSRF-Token ausgelöst und sind
Administratoren vorbehalten.

## Versionsanzeige

Die Übersicht zeigt für jedes Plugin den installierten Stand und den Stand auf GitHub
(gleicher Branch bzw. `ref` wie beim Update, ohne `ref` der Default-Branch) und vergleicht beide.

**Versionsnummer:** Gelesen wird die Datei aus `version_file` oder, ohne Angabe, die erste
vorhandene von `system/version.php` (`$plugin_version`, `$plugin_stand`), `version.php` und
`composer.json` (`"version"`). Die Datei auf GitHub wird über
`/repos/{owner}/{repo}/contents/{pfad}` geladen. Beide Dateien werden nur per regulärem
Ausdruck bzw. als JSON ausgewertet und nie ausgeführt.

**Commit-Stand:** Bei jeder Installation schreibt der Updater die Datei `.plugin-update.json`
mit Commit-Hash, Commit-Datum, Version und Installationszeitpunkt in den Plugin-Ordner. Auf
GitHub wird der neueste Commit über `/repos/{owner}/{repo}/commits/{ref}` abgefragt. Plugins,
die noch nie über dieses Plugin installiert wurden, haben die Datei nicht; ihr Commit-Stand ist
bis zum ersten Update „unbekannt“.

| Status | Bedeutung |
|---|---|
| aktuell | Version und (falls bekannt) Commit stimmen überein |
| Update verfügbar | neuere Version oder anderer Commit auf GitHub |
| neuere Commits | gleiche Versionsnummer, aber anderer Commit auf GitHub |
| lokal neuer | installierte Version ist höher als auf GitHub |
| unbekannt | weder Versionsnummern noch Commits auf beiden Seiten bekannt |
| nicht abrufbar | GitHub-Abfrage fehlgeschlagen (Details im Tooltip) |

Die GitHub-Abfragen laufen parallel und werden 10 Minuten in
`adm_my_files/plugin-update-cache.json` zwischengespeichert (fehlgeschlagene Abfragen nicht).
**Jetzt auf GitHub prüfen** übergeht den Zwischenspeicher. Pro Plugin fallen höchstens zwei
API-Aufrufe an; ohne Token erlaubt GitHub 60 Aufrufe pro Stunde, mit Token 5000.

## Voraussetzungen

- Admidio 5, PHP 8.1 oder neuer
- PHP-Erweiterungen `curl` und `zip`
- Schreibrechte des Webservers auf `adm_plugins` und `adm_my_files`
