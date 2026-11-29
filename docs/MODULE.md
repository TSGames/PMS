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
| `#mitglieder#` | alle sichtbaren Mitglieder als Karten, darüber Filter nach Chor und Stimme |
| `#mitglieder_geburtstage#` | die Geburtstage des laufenden Monats, nach Tag geordnet |
| `#mitglieder_anzahl#` | die Zahl der sichtbaren Mitglieder |

Die Filter über `#mitglieder#` bieten nur Chöre und Stimmen an, die
vorkommen, und erscheinen erst, wenn es mindestens zwei zur Auswahl gibt.
Ohne JavaScript bleiben sie aus und alle Mitglieder stehen da.

In der Liste im Backend finden die Filter auch Mitglieder ohne Chor oder
ohne Stimme (dazu zählt ein Wert, der inzwischen gelöscht ist) sowie unter
„Fehlende Angabe“ Mitglieder ohne Bild, ohne Geburtsdatum, ohne
Beitrittsjahr oder die nicht auf der Website stehen.

**Altdaten übernehmen** liest Mitglieder ein, die bisher als Variablen
`#mitglied_…#` gepflegt wurden (je Zeile: Name, Vorname, Geburtstag,
Hochzeitstag, Beitrittsjahr, Bilddatei, Stimme, Kennzeichen `w` für den
zweiten Chor). Die Bilder kommen aus dem angegebenen Pfad, voreingestellt
`bilder/portraets/pass_`. Die Variablen bleiben unverändert, ein zweiter
Lauf legt nichts doppelt an. Danach können die Variablen und der
`[php]`-Block, der sie bisher ausgab, entfernt werden.

## Termine

Proben und Veranstaltungen mit Datum, Uhrzeit (optional), Ort und den
Gruppen, die sie betreffen. Nur Veranstaltungen tragen einen Titel.
„Duplizieren“ legt denselben Termin eine Woche später an.

**Gruppen** legen Sie unter „Gruppen“ an, beliebig viele (etwa je eine für
jeden Chor). Jede Gruppe hat eine Kennung, aus der ihre Platzhalter
entstehen, und optional eine Farbe. Unter „Veranstaltungen von“ lässt sich
eine andere Gruppe wählen: Deren Veranstaltungen (nicht ihre Proben)
erscheinen dann zusätzlich in Liste, Kalender und Kurzfassung der Gruppe.

Unter „Uhrzeit der Singstunden“ bekommt eine Gruppe eine Standard-Uhrzeit:
Proben ohne eigene Uhrzeit zeigen dann diese, auch in der Kurzfassung
(„… in Wernshausen um 20 Uhr“).

**Orte** unter „Orte“ erscheinen als Vorschlag im Formular; ein Ort mit
Farbe erscheint auf der Website in dieser Farbe (etwa Wernshausen rot,
Möckers blau). Sobald Orte angelegt sind, schlägt das Formular nur noch
diese vor. Darunter stehen alle benutzten Ortsangaben: „Uhrzeiten
herauslösen“ macht aus „Schmalkalden, 19 Uhr!“ den Ort „Schmalkalden“ mit
der Uhrzeit 19:00, „Ersetzen“ führt Schreibweisen zusammen, „Als Ort
anlegen“ übernimmt eine Angabe in die gepflegten Orte.

| Platzhalter | Zeigt |
| --- | --- |
| `#termine#` | alles zusammen, mit Schalter „Drucken / Als PDF speichern“ |
| `#termine_naechste#` | die nächste Probe und die nächste Veranstaltung aller Gruppen |
| `#termine_liste#` | kommende Termine als Tabelle, vergangene eingeklappt darunter |
| `#termine_kalender#` | einen Monat als Kalender, mit Verweisen auf die Nachbarmonate |
| `#termine_<kennung>#` | die kommenden Termine einer Gruppe, vergangene eingeklappt darunter |
| `#termine_kalender_<kennung>#` | der Kalender einer Gruppe; Einträge zeigen bis zu zwei Zeilen, Antippen öffnet alle Angaben |
| `#probenplan_<kennung>#` | zwei Sätze: nächste Singstunde und nächster Termin einer Gruppe |

Mit den Kennungen `chor` und `bergfreunde` ersetzen `#probenplan_chor#`
und `#probenplan_bergfreunde#` die bisherigen Variablen
`#probenplan_verarbeiten` und `#probenplan_bergfreunde_verarbeiten` mit
demselben Wortlaut („Die nächste Singstunde ist am Freitag, dem 04.12.2026
in Wernshausen“ / „Nächster Termin ist am …: 16 Uhr: …“). Ein Platzhalter
mit unbekannter Kennung zeigt einen Hinweis und steht im Protokoll. Die
Kennungen `naechste`, `liste` und `kalender` sind vergeben, ebenso alles,
was mit `kalender_` beginnt.

Auf dem Handy (bis 600 Pixel Breite) erscheinen Listen als Karten mit
Datumsblock statt als Tabelle; der Kalender zeigt ein kompaktes Raster mit
einem Punkt an Tagen mit Terminen und darunter die Termine des Monats als
Liste, ein Tipp auf den Tag springt dorthin. Viele Templates lösen Tabellen
im Inhalt auf dem Handy in einzelne Blöcke auf; das Modul schirmt seine
eigenen Tabellen davon ab. Gedruckt wird immer die Tabelle.

**XLSX-Import** übernimmt Termine aus einer Excel-Tabelle (.xlsx, ein
Termin je Zeile) in drei Schritten:

1. Datei wählen.
2. Spalten zuordnen: Datum (Pflicht), Uhrzeit, Ort, Titel, Typ und Gruppen.
   Überschriften wie „Datum“ oder „Ort“ werden erkannt und vorbelegt.
   Daten dürfen als Excel-Datum, als „04.12.2026“ oder ohne Jahr („04.12.“,
   „Freitag, 04.12.“) dastehen; ohne Jahr gilt das angegebene, und springt
   der Monat zurück, das nächste. Ohne Typspalte gelten Zeilen mit Titel als
   Veranstaltung. Eine Uhrzeit vorn im Titel („17:30 Uhr Weihnachtsfeier“)
   oder hinten im Ort wird herausgelöst.
3. Prüfen: Jede Zeile zeigt, was übernommen würde. Was es schon gibt
   (gleicher Tag, gleicher Typ, gleicher Ort bzw. Titel) und was in der
   Datei doppelt steht, ist nicht angehakt; fehlerhafte Zeilen lassen sich
   nicht importieren; „Ähnlich“ weist auf einen anderen Eintrag am selben
   Tag hin. Importiert wird, was angehakt ist.

**Altdaten übernehmen** liest die bisherigen Probenpläne: Für jede Gruppe
wählen Sie die Unterkategorie, deren Inhalte ihre Pläne sind. Format wie
bisher: erste Zeile das Jahr, dann je Zeile eine Singstunde („16.10.
Möckers“), nach einer Leerzeile die weiteren Termine („06.12. 16 Uhr:
Seniorenweihnachtsfeier in Möckers“). Springt der Monat zurück, beginnt ein
neues Jahr. Ein Termin, den zwei Pläne enthalten, gehört danach beiden
Gruppen; ein zweiter Lauf legt nichts doppelt an. Die bisherige Regel
„Plan ohne eigene weitere Termine übernimmt die der Chorgemeinschaft“ ist
die Einstellung „Veranstaltungen von“ der Gruppe.

Version 1.0 kannte nur die festen Gruppen Chorgemeinschaft und
Bergfreunde. Beim Aktualisieren werden daraus die Gruppen `chor` und
`bergfreunde`; die Termine behalten ihre Zuordnung.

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
- Platzhalter mit variablem Teil meldet `placeholder_patterns` an:
  `'probenplan_' => [View::class, 'summary']` ruft für `#probenplan_chor#`
  `View::summary('chor')` auf. Gibt die Methode `null` zurück, bleibt der
  Platzhalter als Text stehen. Feste Platzhalter werden zuerst ersetzt.
- Nach jeder Änderung: `version` in `module.php` erhöhen,
  `php build/modules-index.php` ausführen und `modules/index.json`
  mitcommitten. Der Installer vergleicht jede Datei mit der Prüfsumme aus
  diesem Verzeichnis; ein Unit-Test schlägt fehl, wenn es nicht stimmt.
- Lokal holt der Mock-Server die Module aus dem Arbeitsverzeichnis und legt
  sie unter `tests/.runtime/modules` ab.
