# PMS - die Vereins-Website, die ein Ehrenamt pflegen kann

PMS ist ein schlankes Content-Management-System für Vereine. Es entstand
für einen Männerchor und ist auf das zugeschnitten, was Vereine wirklich
brauchen: aktuelle Termine, die Mitglieder, Bilder von Auftritten und
Festen, Neuigkeiten - gepflegt von Leuten, die das nebenbei machen, oft
vom Handy aus.

## Warum PMS für einen Verein

**Einfach zu betreiben.** Ein einziger Docker-Container, die Daten in einer
SQLite-Datei - kein Datenbankserver, keine Wartung von Nebendiensten. Läuft
auf kleinen Servern und günstigem Speicher; Updates sind ein neues Image.

**Ohne fremde Server.** Alles, was der Browser lädt, liefert PMS selbst aus:
keine CDNs, keine eingebetteten Schriften oder Skripte von Dritten. Das
hält die Website schnell, funktioniert ohne Internetanschluss im Backend
und erspart Besuchern Datenabflüsse an Dritte.

**Fürs Handy gemacht.** Das Backend lässt sich als App auf dem Handy
installieren. Fotos teilt man direkt aus Google Fotos oder WhatsApp in die
Galerie oder in einen Artikel; ein Wochenbericht kommt als
Push-Nachricht. Der Editor ist touch-tauglich.

**Sicher im Alltag.**
- Jede Änderung an Inhalten wird als Fassung gesichert und lässt sich
  wiederherstellen, mit Anzeige der Unterschiede.
- Löschen fragt immer nach, auch beim Löschen mehrerer Einträge.
- Formulare sind gegen fremde Anfragen geschützt.
- Der Backup-Manager sichert Datenbank, Bilder und die Daten der Module.
- Der Editor erkennt Inhalte, die er nicht verlustfrei bearbeiten kann
  (Tabellen, Platzhalter-Blöcke, Skripte), und nimmt dann den passenden.

**Für Vereine, die schon eine Website haben.** Bestehende Inhalte bleiben
erhalten; die Module übernehmen Altdaten (Mitgliederlisten aus Variablen,
Probenpläne aus Artikeln, Termine aus Excel, Fotoalben aus einer alten
Galerie), statt sie neu abtippen zu lassen.

## Was jeder Verein bekommt

- Kategorien, Unterkategorien und Artikel mit eigenem Menü; sprechende
  Adressen, RSS, Suche.
- Kommentare, Bewertungen, Umfragen, Gästebuch, Benutzerkonten mit
  Rechtestufen.
- Platzhalter und Variablen, um wiederkehrende Bausteine (Kontakt, Hinweise,
  Neuigkeiten) einmal zu pflegen und überall zu zeigen.
- Ein eigenes Design über eine HTML-Vorlage.
- Übersicht im Backend: Besucher, meistgelesene Artikel, Ereignisse,
  Wochenbericht.

## Module: was Chöre und andere Vereine zusätzlich brauchen

Module sind optional. Sie werden im Backend unter **System → Module** mit
einem Klick installiert und je Website eingeschaltet; ihre Inhalte
erscheinen über Platzhalter an jeder beliebigen Stelle der Website.
Einzelheiten: [docs/MODULE.md](docs/MODULE.md).

### Termine - Probenplan und Veranstaltungen

Für Chöre der Kern: Wann ist die nächste Singstunde, wo, und was steht
an?

- **Mehrere Gruppen**, etwa je Chor, Ensemble oder Abteilung, jede mit
  eigener Farbe und eigenen Platzhaltern. Eine Gruppe kann die
  Veranstaltungen einer anderen mit anzeigen (der Männerchor die Auftritte
  der Chorgemeinschaft).
- **Standard-Uhrzeit der Singstunde** je Gruppe; Proben ohne eigene Uhrzeit
  zeigen sie.
- **Kurzfassung für die Startseite**: „Die nächste Singstunde ist am
  Freitag, dem 04.12. in Wernshausen um 20 Uhr“.
- **Liste, Monatskalender und Druckansicht** (auch als PDF), auf dem Handy
  als Karten und kompakter Kalender. Vergangene Termine bleiben
  nachschlagbar.
- **Wiederkehrende Proben** in einem Schritt anlegen: jede Woche, alle zwei
  Wochen, jeden 2. Freitag im Monat … - vorher werden alle Termine einzeln
  zur Prüfung angezeigt, Doppelte erkannt.
- **Excel-Import** des Jahresplans mit Assistent: Spalten zuordnen,
  Zeilen prüfen, Doppeltes überspringen.
- Filter nach Gruppe, Zeitraum und fehlenden Angaben; mehrere Termine auf
  einmal löschen.

### Mitglieder - wer singt mit

- Mitglieder mit Bild, Geburtstag, Beitrittsjahr, **Stimme** (1. Tenor,
  2. Bass …) und **Chor** - beides frei konfigurierbar.
- Auf der Website als Karten, mit Filtern nach Chor und Stimme; die
  **Geburtstage des Monats** für die Startseite.
- Im Backend finden Filter, wo Angaben fehlen (ohne Bild, ohne Stimme …).
- Bilder werden beim Hochladen verkleinert; Hochzeitstage bleiben intern.

### Galerie - Fotos von Auftritten und Festen

- Alben nach Jahren, auf dem Handy wie eine Foto-App: wischen, zoomen, nach
  unten wischen zum Schließen, Zurück-Taste schließt.
- **Interne Alben** (etwa von einer Trauerfeier oder einer
  Vereinsfeier) sind ohne Zugang unsichtbar. Ein gemeinsamer Code öffnet
  sie, auch als **QR-Code** zum Aushängen oder Weitergeben; ein neuer Code
  sperrt alle bisherigen Zugänge.
- **Vom Handy teilen**: mehrere Fotos aus Google Fotos direkt in ein Album.
- **Wenig Speicher**: Jedes Bild wird als WebP auf eine einstellbare Größe
  verkleinert (Standard 75 KB) - rund 13.000 Bilder je Gigabyte.
- Übernahme einer bestehenden Ordner-Galerie samt Beschreibungen und
  Titelbildern.
- **Highlights des Jahres** automatisch: Jedes Foto wird nach Schärfe,
  Belichtung und Zahl der Gesichter bewertet - Gruppenfotos vom Auftritt
  vorn, verwackelte hinten. Die Auswahl verteilt sich über die Termine des
  Jahres, statt nur ein Fest zu zeigen; von Hand übersteuerbar. Die
  Gesichtserkennung läuft im Browser, kein Foto geht an Dritte.

### KI-Zugang - Claude Code pflegt Inhalte mit

Das Modul „KI-Zugang (MCP)“ macht die Website zu einem MCP-Server: Claude
Code liest Kategorien und Inhalte, schreibt Texte um, legt Entwürfe an und
veröffentlicht sie. Der Zugang läuft über Tokens, die im Backend erstellt
und einzeln gesperrt werden (Lesen, Schreiben, Schreiben mit Code). Vor
jeder Änderung bleibt die alte Fassung gesichert und lässt sich
zurückholen; gelöscht wird über die Schnittstelle nichts. Einrichtung und
Sicherheitsregeln: [docs/MCP.md](docs/MCP.md).

### Rechte nach Aufgabe

Der Chorleiter pflegt nur die Termine, der Schriftführer nur die
Mitglieder, der Fotograf nur die Galerie: Moderatoren lassen sich einzelne
Module freigeben. Sie sehen im Backend nichts anderes - keine Inhalte,
Benutzer oder Einstellungen.

## Starten

```bash
docker compose up -d
```

Danach ist die Website unter `http://localhost:8080` erreichbar, das
Backend unter `/admin`. Beim ersten Start legt PMS die Datenbank und den
Benutzer `admin` an; sein Passwort steht im Container-Protokoll und in
`/var/db/.init_password`.
Die Daten liegen auf dem Volume `/var/db`; dieses Volume gehört in die
regelmäßige Sicherung außerhalb des Servers.

## Weiterlesen

- [docs/anleitung](docs/anleitung/README.md) - Handbuch für Redakteure
- [docs/MODULE.md](docs/MODULE.md) - die Module im Einzelnen
- [docs/REFERENZ.md](docs/REFERENZ.md) - Platzhalter, CSS-Klassen, Skripte
- [CLAUDE.md](CLAUDE.md) - Aufbau des Codes für Entwickler
- [tests/README.md](tests/README.md) - Testsystem

Lizenz: Apache 2.0, siehe [LICENSE](LICENSE).
