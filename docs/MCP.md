# KI-Zugang (MCP)

Das Modul „KI-Zugang (MCP)“ lässt Claude Code Inhalte der Website lesen
und bearbeiten. Es spricht MCP (Model Context Protocol) über HTTP und
braucht keinen zusätzlichen Dienst.

## Einrichten

1. Backend, **Module**: „KI-Zugang (MCP)“ installieren und einschalten.
   Das Modul braucht ein PMS-Image, das `ItemWriter` enthält; sonst lehnt
   der Installer ab und verlangt zuerst das Image-Update.
2. Im Bereich des Moduls ein **Token** erstellen und kopieren. Es wird nur
   einmal angezeigt.
3. Im Terminal:

   ```bash
   claude mcp add --transport http pms "https://example.org/module.php?m=mcp&e=rpc" \
     --header "Authorization: Bearer pms_…"
   ```

   (Die genaue Adresse zeigt die Backend-Seite.)

Für Claude Code in der Cloud (oder jedes andere Projekt-Setup) liegt im
Repository eine `.mcp.json`; das Token kommt aus der Umgebungsvariable
`PMS_MCP_TOKEN` (in der Cloud als Geheimnis der Umgebung speichern, nicht
ins Repository schreiben). Dort muss die Website außerdem in der
Netzwerk-Freigabe stehen. MCP-Server werden beim Start einer Sitzung
geladen, nach der Einrichtung also eine neue Sitzung beginnen. Bei einer
anderen Adresse die URL in `.mcp.json` anpassen.

Die Schnittstelle nimmt nur HTTPS an (außer unter `localhost`). Hinter einem
Proxy muss dieser `X-Forwarded-Proto: https` weitergeben. Der Webserver muss
den Header `Authorization` an PHP geben; mit `mod_php` im Docker-Image ist
das der Fall.

## Rechte eines Tokens

| Recht | darf |
|---|---|
| Lesen | Struktur, Inhalte, Verlauf und Aufrufzahlen lesen |
| Schreiben | zusätzlich Inhalte anlegen, ändern, veröffentlichen und frühere Fassungen wiederherstellen |
| Schreiben mit Code | zusätzlich Inhalte mit `[php]`/`[code]`-Blöcken ändern oder anlegen |

Ein Token handelt im Namen des Administrators, der es erstellt hat, und hat
nie mehr Rechte als dieser. Wird der Benutzer herabgestuft oder gelöscht,
hört das Token sofort auf zu funktionieren. „Schreiben mit Code“ kann nur ein
Super-Administrator vergeben: wer `[php]` schreiben kann, führt Code auf dem
Server aus, ein verlorenes solches Token wäre ein Zugriff auf den ganzen
Server. Ohne dieses Recht sind Inhalte mit Code-Blöcken für das Token
gesperrt, auch für unverfängliche Änderungen wie den Titel, damit nichts
versehentlich beschädigt wird.

Tokens werden nur als SHA-256 gespeichert und lassen sich einzeln sperren.

## Werkzeuge

| Werkzeug | Recht | Zweck |
|---|---|---|
| `list_structure` | Lesen | Kategorien und Unterkategorien |
| `list_items` | Lesen | Inhalte filtern (Kategorie, Titel, Status) |
| `get_item` | Lesen | ein Inhalt mit Text und Einstellungen |
| `top_items` | Lesen | meistgelesene Inhalte der letzten Tage |
| `item_history` | Lesen | Änderungen und gesicherte Fassungen |
| `create_item` | Schreiben | neuer Inhalt, zunächst **nicht veröffentlicht** |
| `update_item` | Schreiben | Felder ändern, auch bei veröffentlichten Inhalten |
| `publish_item` | Schreiben | veröffentlichen oder verbergen |
| `restore_item` | Schreiben | frühere Fassung wiederherstellen |
| `list_images` | Lesen | hochgeladene Bilder (`images/uploads`) |
| `upload_image` | Schreiben | Bild als Base64 hochladen |
| `set_item_image` | Schreiben | hochgeladenes Bild als Titelbild setzen |

Es gibt kein Löschen und keine Benutzer- oder Konfigurationsverwaltung.

## Bilder

`upload_image` nimmt JPEG, PNG, GIF oder WebP bis 8 MB (als Base64, auch als
`data:`-Adresse). Das Bild wird dekodiert und neu als JPEG gespeichert, auf
höchstens 1600 Pixel Kantenlänge verkleinert; EXIF-Daten und eingebettete
Inhalte gehen dabei verloren, bei Transparenz wird der Hintergrund weiß, ein
animiertes GIF wird zum Standbild. Der Name wird aus dem Dateinamen gebildet,
ein vorhandenes Bild wird nie überschrieben.

Ins Textfeld kommt das Bild als `<img src="images/uploads/NAME" alt="…">`;
die Antwort von `upload_image` liefert das fertige HTML. Als Titelbild setzt es
`set_item_image` (Vorschaubild 256 px, große Fassung 640 px, wie im Backend).
Ein ersetztes Titelbild ist nicht wiederherstellbar; hochgeladene Bilder lassen
sich über die Schnittstelle nicht löschen.

## Sicherung und Protokoll

Vor jeder Änderung wird der Inhalt als JSON in `mod_mcp_log` gesichert
(ein Jahr lang). `restore_item` stellt eine Fassung wieder her und sichert
dabei den bisherigen Stand, die Wiederherstellung ist also selbst
rücknehmbar. Das Backend zeigt die letzten 50 Einträge, auch abgelehnte
Versuche. Inhalte mit Code-Blöcken sind dort besonders markiert.

## Hinweise für Claude

Inhalte sind HTML. Die Antwort von `get_item` nennt den Editor des Backends
(`editor`): Quill verwirft, was es nicht kennt, Inhalte mit Tabellen, Skripten
oder `[php]` öffnen deshalb in TinyMCE. Blöcke `[php]…[/php]` und
`[code]…[/code]` werden unverändert gespeichert und gelesen; sie nicht
umformatieren.
