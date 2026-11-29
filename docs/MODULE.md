# Module

Module erweitern PMS um Funktionen, die nicht jede Website braucht. Sie
liegen im Repository unter `modules/` und werden im Backend unter
**System → Module** aus dem Git geholt. Der Bereich steht nur
Super-Administratoren offen.

## Benutzen

1. **Installieren** holt das Modul vom Repository auf den Server
   (`/var/db/modules`, liegt auf dem Datenbank-Volume und übersteht damit
   ein Update des Containers).
2. **Einschalten** gilt je Website: Das Modul legt seine Tabellen an,
   bekommt einen Punkt in der Navigation, und seine Platzhalter
   funktionieren.
3. Bietet das Repository eine neuere Fassung an, erscheint
   **Aktualisieren**.
4. **Ausschalten** und **Entfernen** lassen die Daten in der Datenbank
   stehen. Die Platzhalter erscheinen dann als Text auf der Website.

Der Server braucht dafür eine ausgehende HTTPS-Verbindung zu
`raw.githubusercontent.com`.

## Mitglieder

Mitglieder mit Bild, Geburtsdatum, Beitrittsjahr, Stimme und Chor. Was sich
als Stimme und Chor wählen lässt, steht unter „Auswahllisten“; ein Chor
trägt zusätzlich die Farbe seiner Karten.

| Platzhalter | Zeigt |
| --- | --- |
| `#mitglieder#` | alle sichtbaren Mitglieder als Karten |
| `#mitglieder_geburtstage#` | die Geburtstage des laufenden Monats, nach Tag geordnet |
| `#mitglieder_anzahl#` | die Zahl der sichtbaren Mitglieder |

**Altdaten übernehmen** liest Mitglieder ein, die bisher als Variablen
`#mitglied_…#` gepflegt wurden (je Zeile: Name, Vorname, Geburtstag,
Hochzeitstag, Beitrittsjahr, Bilddatei, Stimme, Kennzeichen `w` für den
zweiten Chor). Die Bilder kommen aus dem angegebenen Pfad, voreingestellt
`bilder/portraets/pass_`. Die Variablen bleiben unverändert, ein zweiter
Lauf legt nichts doppelt an. Danach können die Variablen und der
`[php]`-Block, der sie bisher ausgab, entfernt werden.

## Termine

Proben und Veranstaltungen mit Datum, Uhrzeit, Ort und der Angabe, ob sie
die Chorgemeinschaft, die Bergfreunde oder beide betreffen. Nur
Veranstaltungen tragen einen Titel. „Duplizieren“ legt denselben Termin
eine Woche später an.

| Platzhalter | Zeigt |
| --- | --- |
| `#termine#` | alles zusammen, mit Schalter „Drucken / Als PDF speichern“ |
| `#termine_naechste#` | die nächste Probe und die nächste Veranstaltung |
| `#termine_liste#` | kommende Termine als Tabelle, vergangene eingeklappt darunter |
| `#termine_kalender#` | einen Monat als Kalender, mit Verweisen auf die Nachbarmonate |
| `#termine_chor#` | die kommenden Termine der Chorgemeinschaft |
| `#termine_bergfreunde#` | die kommenden Termine der Bergfreunde |
| `#probenplan_chor#` | zwei Sätze: nächste Singstunde und nächster Termin der Chorgemeinschaft |
| `#probenplan_bergfreunde#` | dasselbe für die Bergfreunde |

Die beiden `#probenplan_…#`-Platzhalter ersetzen die bisherigen Variablen
`#probenplan_verarbeiten` und `#probenplan_bergfreunde_verarbeiten` mit
demselben Wortlaut („Die nächste Singstunde ist am Freitag, dem 04.12.2026
in Wernshausen“ / „Nächster Termin ist am …: 16 Uhr: …“). Die Orte tragen
eine Klasse wie `termin-ort-wernshausen`, über die das Template sie färben
kann; Wernshausen rot, Möckers blau und andere Orte grün sind voreingestellt.

**Altdaten übernehmen** liest die bisherigen Probenpläne aus zwei
Unterkategorien (voreingestellt Nr. 9 für die Chorgemeinschaft, Nr. 14 für
die Bergfreunde). Format wie bisher: erste Zeile das Jahr, dann je Zeile
eine Singstunde („16.10. Möckers“), nach einer Leerzeile die weiteren
Termine („06.12. 16 Uhr: Seniorenweihnachtsfeier in Möckers“). Springt der
Monat zurück, beginnt ein neues Jahr. Hat ein Plan der Bergfreunde keine
eigenen weiteren Termine, gelten die des gleichnamigen Plans der
Chorgemeinschaft (sonst des Plans mit demselben Jahr); solche Termine
gehören dann beiden Gruppen. Ein zweiter Lauf legt nichts doppelt an.

Gedruckt wird nur die Tabelle der kommenden Termine, mit eigener
Überschrift und dem Stand des Tages.

## Ein Modul schreiben oder ändern

```
modules/<kennung>/
  module.php     Angaben zum Modul (siehe src/lib/Module/Manifest.php)
  schema.sql     Tabellen; nur wiederholbare Anweisungen, {prefix} als Platzhalter
  src/           Klassen im Namensraum Pms\Modules\<Kennung>\
  public/        Stylesheets, Skripte, Bilder für den Browser
```

- Der Controller erbt von `Pms\Backend\Controller\Controller` und folgt den
  Regeln aus `src/backend/README.md`.
- Die Klasse hinter einem Platzhalter liefert fertiges HTML und maskiert
  alles, was aus der Datenbank kommt.
- Nach jeder Änderung: `version` in `module.php` erhöhen,
  `php build/modules-index.php` ausführen und `modules/index.json`
  mitcommitten. Der Installer vergleicht jede Datei mit der Prüfsumme aus
  diesem Verzeichnis; ein Unit-Test schlägt fehl, wenn es nicht stimmt.
- Lokal holt der Mock-Server die Module aus dem Arbeitsverzeichnis und legt
  sie unter `tests/.runtime/modules` ab.
