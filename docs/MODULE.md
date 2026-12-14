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

## Modulrechte für Moderatoren

Ein Moderator kann einzelne Module pflegen, ohne sonst etwas im Backend zu
sehen: In der Benutzerverwaltung stehen unter „Module“ die eingeschalteten
Module zum Ankreuzen („Darf „Termine“ pflegen“). Mit mindestens einem
Häkchen kommt er ins Backend und landet direkt in seinem Modul; Inhalte,
Benutzer, Einstellungen und die übrigen Module bleiben ihm verschlossen,
Aufrufe dorthin führen zurück in sein Modul. Mit Galerie-Recht teilt er
Fotos vom Handy in die Galerie (nicht in Inhalte) und sieht interne Alben.

- Nur für Moderatoren: Administratoren sehen ohnehin alle Module, bei
  anderen Benutzertypen werden keine Rechte gespeichert.
- Nur eingeschaltete Module: Wird ein Modul ausgeschaltet, gilt das Recht
  nicht mehr; ohne verbleibendes Recht lehnt die Anmeldung ab.
- Ohne Modulrecht kommt ein Moderator wie bisher nicht ins Backend.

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

**Wiederholen:** Beim Anlegen lässt sich ein Termin wiederholen: alle
N Wochen oder Tage, monatlich am selben Tag (der 31. wird in kürzeren
Monaten zum Monatsletzten) oder monatlich am selben Wochentag (z. B. jeden
2. Freitag; ein 5. Wochentag gilt als der letzte), jeweils bis zu einem
Enddatum (höchstens 200 Termine und 5 Jahre). Vor dem Speichern zeigt eine
Liste jeden einzelnen Termin; was es schon gibt (gleicher Tag, Typ und Ort
bzw. Titel), ist nicht angehakt. Angelegt wird nur, was angehakt ist, und
zwar als eigenständige Termine - eine Regel bleibt nicht gespeichert.

In der Liste lassen sich Termine markieren („Alle“/„Keine“) und gemeinsam
löschen; vorher werden sie noch einmal aufgezählt.

Die Liste im Backend filtert nach Zeitraum, Typ und Gruppe; unter Gruppe
findet „– ohne Gruppe –“ auch Termine, deren Gruppe gelöscht wurde. Unter
„Fehlende Angabe“ stehen Termine ohne Gruppe, ohne Ort, ohne Uhrzeit (auch
keine Standard-Uhrzeit ihrer Gruppe) und Veranstaltungen ohne Titel.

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
| `#termine_erinnerung#` | Aufklappmenü „Erinnerungen aufs Handy“ (steckt auch in `#termine#`; leer, solange die Erinnerungen ausgeschaltet sind) |

Mit den Kennungen `chor` und `bergfreunde` ersetzen `#probenplan_chor#`
und `#probenplan_bergfreunde#` die bisherigen Variablen
`#probenplan_verarbeiten` und `#probenplan_bergfreunde_verarbeiten` mit
demselben Wortlaut („Die nächste Singstunde ist am Freitag, dem 04.12.2026
in Wernshausen“ / „Nächster Termin ist am …: 16 Uhr: …“). Ein Platzhalter
mit unbekannter Kennung zeigt einen Hinweis und steht im Protokoll. Die
Kennungen `naechste`, `liste`, `kalender` und `erinnerung` sind vergeben, ebenso alles,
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

### Erinnerungen aufs Handy

**Ausgeschaltet, bis Du sie einschaltest:** im Backend unter Termine, Reiter
„Erinnerungen“, „Erinnerungen auf der Website anbieten“. Ausgeschaltet gibt
es kein Menü, keine Schnittstelle und keinen Versand. Schon gespeicherte
Abos bleiben dann liegen; „Alle Abos löschen …“ entfernt sie (mit Rückfrage).
Weil die Erinnerungen die Adresse des Browsers speichern, gehört vorher ein
Hinweis in die Datenschutzerklärung (siehe unten).

Mitglieder können sich vor Proben und Veranstaltungen per Push-Nachricht
erinnern lassen, ohne App und ohne Anmeldung. Im Menü „Erinnerungen aufs
Handy“ (`#termine_erinnerung#`, auch Teil von `#termine#`) wählt jeder
getrennt für Proben und Veranstaltungen, wie lange vorher (1, 2, 3, 12
Stunden, 1, 2, 3 Tage, 1 Woche oder keine Erinnerung), bei mehreren Gruppen
auch für welche. „Erinnerungen aktivieren“ fragt den Browser nach der
Erlaubnis. Auf Android geht das im normalen Browser; das iPhone kennt Push
nur für Seiten, die zum Home-Bildschirm hinzugefügt wurden. Ein Browser
ohne Push-Unterstützung sieht das Menü gar nicht.

Gespeichert wird kein Name, nur die Adresse des Browsers beim
Benachrichtigungsdienst (Google, Mozilla, Apple, Microsoft) und die Auswahl.
„Ausschalten“ löscht sie. Der Server verschickt alle 15 Minuten, was fällig
ist, je Termin und Gerät einmal; ein neu eingestelltes Gerät bekommt keine
Erinnerung nachgereicht, deren Zeitpunkt schon vorbei ist. Termine ohne
Uhrzeit zählen als 12 Uhr und werden nur mit mindestens einem Tag Vorlauf
erinnert. Wird ein Termin verschoben, kommt die Erinnerung neu.

Im Reiter „Erinnerungen“ des Backends stehen die Zahl der Geräte und ein
Formular „Nachricht an alle senden“ (zum Beispiel „Probe heute fällt aus“).

Gegen Missbrauch gilt: höchstens 20 schreibende Anfragen je Adresse und
Stunde (gezählt wird nur ein Hash der IP mit dem Schlüssel der Website,
eine Stunde lang), höchstens 3000 Abos, und als Ziel nur die Dienste der
Browser. In die Datenschutzerklärung gehört ein Satz dazu: Erinnerungen sind
freiwillig, anonym und jederzeit abstellbar.

Version 1.0 kannte nur die festen Gruppen Chorgemeinschaft und
Bergfreunde. Beim Aktualisieren werden daraus die Gruppen `chor` und
`bergfreunde`; die Termine behalten ihre Zuordnung.

## Galerie

Fotoalben, je Album **öffentlich** oder **intern**. Bilder werden beim
Hochladen auf höchstens **75 KB** und **3 Megapixel** verkleinert
(WebP), dazu ein Vorschaubild mit 250 Pixeln (Ziel 3 KB, höchstens 5 KB).
Detailreiche Fotos werden dabei eher kleiner als 3 Megapixel, damit die
Qualität nicht absackt. Die Größe je Bild lässt sich unter „Zugang &
Einstellungen“ zwischen 20 und 500 KB einstellen; weniger kostet
Auflösung, nicht Qualität (ein detailreiches Handyfoto: 30 KB ≈ 670,
50 KB ≈ 940, 75 KB ≈ 1230, 100 KB ≈ 1670 Pixel breit). Die Einstellung gilt
für neue Bilder. Die Dateien liegen außerhalb des Webroots unter
`/var/db/files/<website>/galerie` (Datenbank-Volume) und kommen nur über
`module.php?m=galerie&e=bild` zum Browser, der die Sichtbarkeit prüft.

| Platzhalter | Zeigt |
| --- | --- |
| `#galerie#` | die Alben eines Jahres, das neueste zuerst; darüber die Jahre zum Umschalten (`?jahr=2016`), darunter Verweise auf das Jahr davor und danach; ein Tipp öffnet das Album auf derselben Seite (`?album=<kennung>`) |
| `#galerie_<kennung>#` | ein einzelnes Album; die Kennung steht im Backend über dem Album |

Auf der Website öffnet ein Bild eine Lightbox, die sich auf dem Handy wie
eine Foto-App bedient: wischen zum Blättern, nach unten wischen zum
Schließen, zwei Finger oder Doppeltipp zum Zoomen, die Zurück-Taste
schließt sie. Am Rechner gehen Pfeiltasten und Esc. Leere Alben erscheinen
nicht.

**Hochladen:** Im Album Bilder wählen oder hineinziehen. Der Browser
verkleinert jedes Bild selbst und schickt es einzeln; der Server codiert es
noch einmal mit denselben Grenzen. Mit „Personen gleich mit erkennen“
(Standard an, das Gerät merkt sich die Wahl) zählt der Browser vor dem
Hochladen auch die Gesichter, das Bild ist danach sofort bewertet; ohne
Häkchen bewertet „Jetzt bewerten“ später. HEIC-Bilder kann der Browser nicht
lesen, sie werden mit einem Hinweis abgelehnt.

**Herunterladen:** Im Album lädt „Album als ZIP (JPG)“ alle Bilder,
„Markierte als ZIP“ nur die angehakten - jeweils als JPG in einer
ZIP-Datei, nur für angemeldete Benutzer. Die Originale bewahrt die Galerie
nicht auf; die JPGs entstehen aus den gespeicherten Bildern mit Qualität
80 und sind etwas größer als diese.

**Interne Alben** erscheinen ohne Zugang nirgends, auch nicht in Anzahl
oder Jahresliste; ihre Bildadressen liefern 404. Unter „Zugang & Einstellungen“ wird ein
gemeinsamer Code festgelegt (eigener oder zufälliger). Daneben stehen der
Link und ein QR-Code zum Drucken: Wer ihn öffnet, sieht die internen Alben
auf diesem Gerät ein Jahr lang, die Adresse enthält danach keinen Code
mehr. Unter der Galerie gibt es zusätzlich ein Feld „Zugangscode
eingeben“. Ein neuer Code beendet alle bisherigen Zugänge. Nach zehn
falschen Codes in einer Stunde wird die Adresse eine Stunde gesperrt.
Angemeldete Backend-Benutzer sehen interne Alben immer.

**Highlights:** Jedes Bild bekommt einen Punktwert (0-100) aus Schärfe,
Belichtung und der Zahl der Gesichter. Schärfe und Belichtung misst der
Server beim Hochladen; die Gesichter zählt der Browser im Backend mit
einem mitgelieferten Erkennungsmodell (rund 7 MB, lädt nur dort, kein
Bild verlässt die Website, gespeichert wird nur die Anzahl). Neue Bilder
werden auf der Albumseite gleich danach bewertet, den Altbestand bewertet
„Jetzt bewerten“ im Reiter „Highlights“. Gruppenfotos zählen am meisten,
Porträts mit ein, zwei Gesichtern liegen knapp dahinter.

Je Jahr werden daraus die besten Bilder gewählt (Standard 12, unter
„Zugang & Einstellungen“), verteilt über die Termine: Runde für Runde
bietet jeder Tag sein nächstbestes Bild an, so füllt kein einzelnes Fest
das Jahr; fast gleiche Serienbilder kommen nur einmal, bei Gleichstand
gewinnt ein anderer Monat. An jedem Bild lässt sich „Highlight: immer“
oder „nie“ einstellen. Der Reiter „Highlights“ zeigt die Auswahl und
filtert nach Jahr, Punkten und Merkmalen (Gruppen, ohne Gesichter,
unscharf, dunkel, überbelichtet, noch nicht bewertet). Interne Bilder
erscheinen nur bei Zugang.

| Platzhalter | Zeigt |
| --- | --- |
| `#galerie_highlights#` | die Highlights des neuesten Jahres als wischbare Reihe |
| `#galerie_highlights_<jahr>#` | die Highlights eines Jahres |

In der Albenübersicht `#galerie#` steht die Reihe über den Alben jedes
Jahres. Album-Kennungen, die mit `highlights` beginnen, sind vergeben.

**Altbestand übernehmen** liest die bisherige Galerie (`bilder/index.php`)
vom Server, Standard `bilder/galleries`: je Ordner ein Album, Unterordner
werden eigene Alben. Aus `2013-11-02-Gero-70` wird „Gero 70“ vom
02.11.2013; die Datei `info` liefert Beschreibung und Titelbild. Ordner
mit „Trauer“ im Namen sind als intern vorgeschlagen. Die Übernahme läuft
in Schritten von 15 Sekunden und setzt von selbst fort; ein zweiter Lauf
setzt fort und legt nichts doppelt an. Die Originale bleiben liegen und
können danach samt `bilder/index.php` gelöscht werden.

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
- Eine regelmäßige Aufgabe meldet `cron` an (`[Klasse::class, 'methode']`,
  bekommt die aktuelle Zeit). `cron.php` ruft sie alle 15 Minuten auf, sie
  entscheidet selbst, ob etwas fällig ist, und muss beliebig oft laufen dürfen.
- Eigene Adressen ohne Seitenrahmen (ein Bild, JSON) meldet `endpoints`
  an: öffentlich unter `module.php?m=<kennung>&e=<name>`, der Endpunkt
  prüft den Zugang selbst. `admin_endpoints` antworten unter
  `/admin/modul/<kennung>/<name>` nur angemeldeten Benutzern mit Zugriff
  auf den Bereich des Moduls, bei POST nur mit gültigem Token.
- Dateien einer Website gehören nach `Registry::filesDirectory('<kennung>')`
  (außerhalb des Webroots), nicht nach `images/`.
- Hochgeladene Bilder laufen durch `Pms\Support\ImageShrink`: neu codiert,
  unter einer Byte- und Pixelgrenze.
- Module kommen aus git, der Kern mit dem Docker-Image: beides kann
  verschieden alt sein. Was ein Modul aus dem Kern braucht, steht unter
  `requires` (`'Pms\\Support\\Auth::mayUseModule'` oder nur ein
  Klassenname). Fehlt davon etwas, verweigert der Installer das Update mit
  dem Hinweis, zuerst das Docker-Image zu aktualisieren; die bisherige
  Fassung bleibt. Neue Kernfunktionen also dort eintragen, und wo es geht
  im Modul mit `method_exists()` auf den alten Weg zurückfallen.
- Nach jeder Änderung: `version` in `module.php` erhöhen,
  `php build/modules-index.php` ausführen und `modules/index.json`
  mitcommitten. Der Installer vergleicht jede Datei mit der Prüfsumme aus
  diesem Verzeichnis; ein Unit-Test schlägt fehl, wenn es nicht stimmt.
- Lokal holt der Mock-Server die Module aus dem Arbeitsverzeichnis und legt
  sie unter `tests/.runtime/modules` ab.
