# Befunde aus dem Refactoring des Admin-Backends

Beim Aufbau des Mock-Systems und der Tests sind die folgenden Defekte
aufgefallen. Alle sind inzwischen behoben; die Tests in
`tests/e2e/specs/known-defects.spec.js`, `security.spec.js` und
`specs/frontend/` halten fest, dass sie nicht zurückkehren.

B13 bis B22 sind später dazugekommen - B13 und B14 beim Umbau des
Backends, B15 bis B22 durch den Umbau des Frontends. Die beiden letzten
betreffen `index.php` und seine Hilfsdateien, also Code außerhalb des
Refactorings; sie waren Abbrüche und deshalb nicht aufschiebbar.

## Behobene Defekte

### B9 – Ohne Anmeldung wurden Eingaben verarbeitet (kritisch)
`admin.php` rief die POST-Handler auf, bevor irgendeine Rechteprüfung
stattfand. Eine einzige Anfrage ohne jede Anmeldung genügte, um
Sperrungen, Kategorien, Unterkategorien, Inhalte und sogar Benutzerkonten
anzulegen oder zu ändern:

```
curl -d "id=0&ip=203.0.113.99&reason=x&time=5&bans=Speichern" .../admin.php
```

Der Ablauf prüft die Anmeldung jetzt vor jeder Verarbeitung; ohne gültige
Sitzung erscheint nur noch die Anmeldemaske.
Tests: `specs/security.spec.js`.

### B1 – Benutzer anlegen brach mit Fatal Error ab
`admin_actions_admin.php` rechnete `$_POST['id'] * 1`. Das Formular
"Benutzer erstellen" sendete ein leeres Feld, und unter PHP 8 wirft
`"" * 1` einen `TypeError`. Ergebnis: weiße Seite, kein Benutzer angelegt.
Eingaben laufen jetzt über `Request::int()`.

### B2 – Ban ohne Dauer brach mit Fatal Error ab
Gleiches Muster bei `time() + str_replace(...) * 60 * 60 * 24`. Eine
dauerhafte Sperre (leeres Feld) war damit nicht anlegbar.

### B3 – Menüeinträge ließen sich nicht speichern
Der Speicherzweig lief nur, wenn die globale Variable `$post` den Wert 2
hatte. Gesetzt wurde sie ausschließlich von den Handlern der
Inhaltsverwaltung – beim Menü-Formular also nie. Weder Anlegen noch Ändern
eines Menüeintrags hatte eine Wirkung.

### B4 – Löschen ohne Rückfrage per GET
`admin.php?action=user&delete=…` und `…action=item&delete=…` löschten den
Datensatz sofort beim Aufruf des Links – ohne Rückfrage und ohne Token.
Ein eingebettetes `<img src="…admin.php?action=item&delete=5">` genügte,
um Inhalte eines angemeldeten Administrators zu löschen. Alle Bereiche
fragen jetzt nach und prüfen ein Token.

### B5 – JavaScript-Fehler auf der Anmeldemaske
Der Skriptblock der Seitenleiste wurde unabhängig vom Anmeldestatus
ausgegeben und brach ohne Seitenleiste ab. Er liegt jetzt in
`js/admin-sidebar.js` und prüft, ob die Elemente vorhanden sind.

### B8 – SQL-Syntaxfehler im Menü-Formular
`make_sql("subcat", "cat = " . $cat, …)` erzeugte ohne gewählte Kategorie
`… WHERE cat =  ORDER BY sort,name;`. SQLite lehnte die Abfrage ab, die
Auswahllisten blieben leer.

### B10 – Konfigurator speicherte die E-Mail-Benachrichtigungen nie
Die Zuordnungstabelle `$confirmation_dialogs` wurde erst nach den
POST-Handlern aufgebaut. Beim Speichern war sie leer, die Schleife lief
ins Leere.

### B11 – Ereignisseite brach ohne Ereignisse ab
`usort()` lief auf einer nie befüllten Variablen, sobald im gewählten
Zeitraum kein Ereignis lag – Fatal Error statt leerer Liste.

### B12 – Zerstörte Umlaute im Quelltext
In `functions.php`, `functions_ui.php` und `functions_utility.php` standen
Ersatzzeichen statt Umlauten ("Gï¿½stebuch"). Betroffen war auch die
Ersetzungstabelle in `link_name()`, die Umlaute in Dateinamen ersetzen
soll und dafür ebenfalls nur Ersatzzeichen enthielt.

### B13 – Die Zuschneide-Schnittstelle lieferte HTML statt JSON
Mit den sprechenden Adressen aus Phase 1 landete `admin.php?action=crop_image_ajax`
in der Zuordnung der Bereiche, fand dort keinen Controller und bekam die
Startseite zurück. Der Zuschneide-Dialog scheiterte an der Antwort, ohne
eine Meldung zu zeigen. `Kernel::ENDPOINTS` beantwortet die Schnittstellen
jetzt auch über die frühere Adresse; `specs/security.spec.js` prüft, dass
`Content-Type: application/json` zurückkommt.

### B14 – `browser()` gab die rohe Kennung zurück
Die Funktion in `functions_utility.php` begann mit `return $a;`, gefolgt von
totem Code für Firefox. Der Website-Status zeigte deshalb mehrere hundert
Zeilen voller `Mozilla/5.0 (…) AppleWebKit/537.36 …`. `Support\UserAgent`
macht daraus "Chrome 120 auf Windows 10/11" und erkennt Suchmaschinen.

### B15 – Das Gästebuch brach mit einem fatalen Fehler ab
`make_mail()` in `functions_mail.php` rechnete mit `date(Y)` statt
`date("Y")`. Unter PHP 8 ist ein Bezeichner ohne Anführungszeichen kein
String mehr, sondern eine unbekannte Konstante - und damit ein Abbruch.
Betroffen war jede Seite mit einer verschlüsselt ausgegebenen Mailadresse,
insbesondere das Gästebuch. Gefunden von den neuen Frontend-Tests.

### B16 – Das Bild des Prüf-Codes wurde nicht ausgeliefert
`image.php` rief `imagejpeg($img, "", 90)` auf. Ein leerer Dateiname ist
seit PHP 8 ein Fehler, die Anfrage brach ab und der Prüf-Code des
Gästebuchs blieb leer. Zusätzlich hängte ein `echo` eine 1 an die
Bilddaten, und der Content-Type fehlte.

### B17 – Die Seite für gesperrte Adressen brach mit einem fatalen Fehler ab
Stand die anfragende Adresse auf der Sperrliste, antwortete `index.php` mit
`Too few arguments to function dynamic_string()` statt mit der dafür
vorgesehenen Spezialseite. Die Schleife, die dort die Platzhalter ersetzt,
ist eine verdorbene Kopie der beiden intakten Stellen: Sie las `$a->replacer`
nie, arbeitete stattdessen mit einer noch undefinierten Variablen und rief
`dynamic_string()` mit zwei statt drei Argumenten. Der Weg war von keinem
Test abgedeckt, weil die Sperrliste im Mock-System keine der Testadressen
enthält. Er hat jetzt einen eigenen Test
(`tests/e2e/specs/frontend/sperrung.spec.js`).

### B18 – Sitemap und Unterkategorie-Listen brachen ab
Vier Stellen riefen `mysqli_num_rows()` mit einem `SQLite3Result` auf. Die
Sitemap (`/action/sitemap.html`) und jede Unterkategorie, deren Inhalte auf
eine Seite passen, endeten deshalb mit einem `TypeError`. Betroffen waren
außerdem das ausklappbare Menü (`menu_mode=1`) und das Referenzsystem.
`pms_db_class::fetchAllObject()` liefert die Zeilen als Feld - `count()`
ersetzt den Aufruf, an einer Stelle stand das Feld sogar zwei Zeilen darüber
schon bereit.

### B19 – Die Website starb, sobald die mysqli-Erweiterung geladen war
`functions_global.php` definierte auf oberster Ebene eine eigene Funktion
`mysqli_fetch_object()` (und ein totes `mysqli_field_name()`). Ist die
mysqli-Erweiterung geladen, bricht PHP das Laden mit
`Cannot redeclare function mysqli_fetch_object()` ab - die gesamte Website
antwortet dann mit einem fatalen Fehler. Im Mock-System fiel das nie auf,
weil der Entwicklungsserver ohne mysqli startet. Beide Nachbauten sind
entfernt; die einzige Aufrufstelle benutzt jetzt `fetchObject()` direkt.

### B20 – Jede verändernde Aktion ließ sich von außen auslösen (kritisch)
Kein Formular des Frontends trug ein Token, und keine Verarbeitung prüfte
eines. Abstimmen, Bewerten, Registrieren, Kommentieren, Anmelden und das
Ändern der eigenen Benutzerdaten ließen sich damit von einer fremden Seite
aus auslösen. Am schwersten wog das **Löschen von Kommentaren**: Es lief
über einen einfachen Verweis (`index.php?comment=delete&id=…`), ohne
Rückfrage und ohne Token - ein eingebettetes Bild auf einer beliebigen
Seite genügte, um einem angemeldeten Moderator Kommentare zu löschen. Das
ist dieselbe Lücke wie B4 im Backend.

`form()` hängt das Token jetzt an jedes POST-Formular, und
`Frontend\Http\Forms` koppelt die Prüfung an das Erkennen des Formulars -
wer `submitted()` benutzt, kann sie nicht vergessen. Der Löschverweis trägt
das Token mit.

### B21 – Bearbeiten und Löschen von Kommentaren war unsichtbar
Beide Bedienelemente bestanden aus einem Symbolbild ohne Textersatz
(`make_img()` setzt `alt=""` fest). Die Bilddateien `edit.png` und
`delete.png` liegen weder im Repository noch im Image - im Browser blieb
also eine leere Fläche ohne Ausdehnung. Die Elemente haben jetzt einen
Textersatz; die fehlenden Bilder sind ein eigener Punkt für den Umbau der
Ausgabe.

### B22 – Formulare erkannte index.php an der Beschriftung ihrer Schalter
Neun Stellen verglichen `$_POST['poll'] == language("POLL_VOTE")`. Wer eine
Beschriftung in der Sprachdatei änderte, legte die zugehörige Funktion
still lahm - ohne Fehlermeldung. Außerdem ließ sich an einer solchen
Abfrage kein Token unterbringen. Der Versand wird jetzt am Feldnamen
erkannt; die beiden Schalter der Umfrage haben dafür eigene Namen
(`poll_vote`, `poll_results`) statt eines gemeinsamen mit zwei Werten.

### B23 – Ein Aufruf mit `?action=do` kopierte das Dateisystem in den Webroot (kritisch)
`update.php` stammte aus der Zeit eines Update-Servers, den es nicht mehr
gibt (`get_latest_version()` lieferte nur noch `null`). Bei `?action=do`
rief die Datei `copy_update("", $update_ftp)` auf - `$update_ftp` war nie
definiert, `opendir()` fiel auf `/` zurück, und das gesamte Dateisystem
wurde mit Rechten 0777 in den Webroot kopiert: die Datenbank unter
`/var/db` öffentlich abrufbar, der Webroot rekursiv in sich selbst, bis die
Platte voll war. Auslösen genügte ein Superadmin, der einen Verweis wie
`/admin?action=do` aufrief - `backend/modules.php` band die Datei bei jeder
Backend-Seite ein, ohne Token. `update.php`, das Update-Modul und der
Hinweis auf neue Versionen auf der Startseite sind entfernt.

### B24 – Geschützte Mail-Links endeten in einem fatalen Fehler
`mail.php` rechnete mit `date(Y)` ohne Anführungszeichen - unter PHP 8 ein
fataler Fehler. Mit eingeschalteter Option "safemail" führte damit jeder
Mail-Link der Website auf eine leere Seite. `functions_mail.php` war schon
korrigiert, `mail.php` nicht. Die Datei nimmt jetzt nur noch druckbare
ASCII-Zeichen an und antwortet sonst mit 400.

### B25 – Ein Suchbegriff führte ohne Anmeldung PHP-Code aus (kritisch)
`index.php` schickt den gesamten Inhaltsbereich durch `make_dynamic()`, das
`[php]…[/php]` per `eval()` ausführt - gedacht für Inhalte, die Redakteure
schreiben. Besuchereingaben landeten aber im selben Bereich: Der Aufruf
`index.php?search_query=[php]…[/php]` führte beliebigen Code mit den
Rechten des Webservers aus, ohne jede Anmeldung. Dasselbe galt für
gespeicherte Profilfelder (Signatur, Website, Name) auf der Profilseite.

`Frontend\Http\Input` ersetzt jetzt jedes `[` in GET, POST, Cookies und
`$_REQUEST` durch `&#91;`, bevor `index.php` irgendetwas verarbeitet -
ausgenommen Passwortfelder und angemeldete Redakteure (Typ > 1), die
`[php]` beim Bearbeiten auf der Seite absichtlich verwenden. Der Browser
zeigt weiterhin `[`. Zusätzlich maskieren `clear_comment()` und
`user_out()` das Zeichen bei der Ausgabe, damit auch früher gespeicherte
Einträge nichts mehr ausführen.

### B26 – Die Abstimmung erlaubte SQL-Injection (kritisch)
Beim Abstimmen landete `poll_id` aus dem Formular ungeprüft in einer
`UPDATE`-Abfrage (`... WHERE id = '$poll_id'`). Ein Besucher konnte damit
ohne Anmeldung eigenes SQL einschleusen. `poll_id` ist eine Datensatz-ID
und wird jetzt mit `(int)` gelesen. Die Antwortnummer war bereits auf eine
Ganzzahl gezwungen und bildet nur den Spaltennamen `answers<n>`.

### B27 – Der RSS-Feed brach mit einem fatalen Fehler ab
`rss.php` rief `mysql_query()` und `mysql_fetch_object()` - Funktionen der
alten `mysql`-Erweiterung, die es unter PHP 8 nicht mehr gibt und die
nirgends ersetzt wurden. Jeder Aufruf eines Feeds endete deshalb in
`Call to undefined function mysql_query()`. Die Aufrufe gehen jetzt über
`$pms_db_connection->query()` und `pms_fetch_object()` wie im übrigen Code.

### B28 – Passwort-Zuruecksetzen war fuer jedes Konto ausloesbar (kritisch)
Der Bestaetigungslink zum Zuruecksetzen nutzte `md5(Benutzername)` als
Schluessel (`?action=password_recover&user=<id>&id=<md5>`). Benutzernamen
sind oeffentlich (Inhalte, Kommentare, Profile), der Schluessel also frei
berechenbar - ein Gast konnte fuer jedes Konto, auch das eines Admins, ein
neues Zufallspasswort setzen lassen. Der Vergleich lief zudem ueber `==`
(Type-Juggling). Der Schluessel ist jetzt ein HMAC ueber die ID und den
aktuellen Passwort-Hash, mit dem Site-Geheimnis `$website_key` signiert
(`password_recover_token()`), und wird mit `hash_equals()` geprueft. Er ist
aus oeffentlichen Daten nicht ableitbar und verliert nach dem Wechsel seine
Gueltigkeit.

### B29 – Konto-Freischaltung ohne Bestaetigungsmail (behoben)
Der Freischaltlink benutzte `user.register` - einen `time()`-Zeitstempel -
als Schluessel, mit `==` verglichen. Wer sich registrierte, kannte diesen
Zeitpunkt auf Sekunden genau und konnte das eigene Konto ohne die
Bestaetigungsmail freischalten (Umgehung der E-Mail-Pruefung). Der
Schluessel ist jetzt ein HMAC ueber Zeitstempel und Passwort-Hash
(`activation_token()`), mit `hash_equals()` geprueft.

### B30 – Profilfelder und Gastnamen wurden als HTML ausgegeben
`user_out()` gab Name, Website und Signatur eines Benutzers ungefiltert aus;
die Website landete zudem ungeschützt in einem `href`. Wer sich
registrierte, konnte so Skripte in sein Profil legen, die bei jedem
Betrachter liefen - auch bei einem angemeldeten Administrator. Der Block
"Neueste Kommentare" gab außerdem den frei wählbaren Namen eines Gastes roh
aus, ebenso mehrere Stellen den Benutzernamen (Verfasser, Geburtstage,
Seitentitel des Profils). Alle Stellen maskieren jetzt; neue Namen dürfen
`<`, `>` und den Gravis nicht mehr enthalten.

### B31 – Die Besucherzahlen waren ohne Passwort abrufbar
`stats_xml.php` verglich das eingestellte Statistik-Passwort mit `==`. War
keines eingestellt, galt ein Aufruf ohne `?pw` als richtig (`null == ""`)
und lieferte die Zahlen an jeden. Ohne eingestelltes Passwort bleibt der
Zugriff jetzt zu; verglichen wird mit `hash_equals()`.

### Dateimanager auf eine feste Version gelegt
Das Dockerfile holte `tinyfilemanager` bei jedem Bau vom aktuellen Stand
des fremden Repositorys, schaltete dessen Anmeldung ab und legte die Datei
in den Webroot. Eine Änderung dort wäre ungeprüft im Image gelandet. Der
Bau nimmt jetzt den Commit der Version 2.6 und bricht ab, wenn die Stelle
fehlt, an der die Anmeldung umgestellt wird.

### B32 – Das eigene Profil erlaubte SQL-Injection (kritisch)
`make_user()` setzte die Felder `top` und `showmail` aus dem
Profil-Formular ungeprüft in ein `UPDATE` der Benutzertabelle. Jeder
angemeldete Benutzer - bei offener Registrierung also jeder Besucher -
konnte dort eigenes SQL einschleusen; in derselben Abfrage steht auch der
Benutzertyp. Die Zeile, die das Geburtsdatum maskieren sollte, schrieb in
eine falsch benannte Variable (`$dbay`) und bewirkte nichts. Alle
Zahlenfelder (`id`, `typ`, `bday`, `top`, `active`, `showmail`) werden
jetzt auf Ganzzahlen gezwungen.

### B33 – Der grafische Editor zerstörte Inhalte mit [php]-Blöcken
Beide Editoren lesen den gespeicherten Text als HTML ein. Steht in einem
`[php]`-Block etwas wie `$i<count($a)`, hält der Browser `<count(...` für
ein Element; beim Speichern fehlte dann alles dahinter - der Rest des
Blocks und der Rest der Seite. Seit Quill die Voreinstellung ist, genügte
es, eine solche Seite im Backend zu öffnen und zu speichern. Auf einer
laufenden Website verschwanden so Probenplan und Neuigkeiten von der
Startseite. Enthält ein Inhalt `[php]` oder `[code]`, startet jetzt immer
TinyMCE, im Backend wie beim Bearbeiten auf der Seite: Dessen Einstellung
`protect` reicht die Blöcke unverändert durch. Im Bild sind sie nicht zu
sehen, in der Quelltext-Ansicht stehen sie. Quill selbst startet auf einem
solchen Text nicht mehr und lässt das Textfeld stehen.

### B34 – Ein fehlerhafter [php]-Block brachte die ganze Seite zum Absturz
`make_dynamic()` fing beim Ausführen eines `[php]`-Blocks nur `ParseError`
und `Exception` ab. Unter PHP 8 werfen viele Fehler aber `Error` oder
`TypeError` - etwa `count(null)` oder der Aufruf einer Funktion, deren
Definition fehlt. Die Seite endete dann mit einem 500er. Auf einer
laufenden Website traf das die Mitgliederliste, deren Code die Variablen
`#mitglied_…#` las. Außerdem gab der Fang die vollständige Ausnahme samt
Pfaden und Aufrufkette mit `print_r()` an jeden Besucher aus. Jetzt fällt
nur der Block weg, der Fehler steht im Protokoll, und nur Redakteure sehen
eine kurze Meldung.

### B6 – Die Variablen-Seite lud den Editor von einem CDN
Die Seite band den Monaco-Editor von `cdn.jsdelivr.net` ein - rund fünf
Megabyte, bei jeder Bearbeitung eine Anfrage an einen Dritt-Server, und
ohne Internetzugang blieb das Eingabefeld leer. Das Skript griff außerdem
**alle** Textfelder der Seite, nicht nur die beiden gemeinten, und stellte
die Sprache auf PHP, obwohl dort HTML steht.

Ersetzt durch eine schlanke Zusammenstellung von CodeMirror, die das
Projekt selbst ausliefert (`src/js/vendor/editor.js`, etwa ein Elftel der
Größe). Die Versionen stehen in `package.json`, gebaut wird mit
`npm run vendor`. Den Editor bekommen nur noch Felder mit `data-editor`.

### Weitere Kleinigkeiten
* Die Benutzerliste erzeugte eine mehrdeutige Abfrage
  (`ambiguous column name: id`).
* Die Bildvorschau der Bildauswahl hing an einer Mausverfolgung, die es
  seit einem früheren Umbau nicht mehr gab.
* Tippfehler in der Oberfläche ("eingeloogt", "Gelöschen Inhalt").

## Offene Punkte

### Passwörter als ungesalzenes MD5
`do_login()` und `make_user()` speichern Passwörter als MD5-Hash ohne
Salt. Eine Umstellung auf `password_hash()` betrifft auch die
Benutzeranmeldung im Frontend und die Cookie-Anmeldung und wurde deshalb
nicht in diesem Refactoring erledigt.

### `TRUNCATE TABLE` in counter.php
SQLite kennt kein `TRUNCATE`; die Tabelle `visitors` wird beim Tageswechsel
deshalb nie geleert (Meldung `near "TRUNCATE": syntax error` im Log).
Betrifft den Besucherzähler, nicht das Backend.

### Formulare über Tabellengrenzen
Mehrere Formulare öffnen vor einer Tabelle und schließen innerhalb davon -
das Suchfeld etwa öffnet vor `<table class="search">` und schließt vor
`</table>`. Der Browser verschiebt die Grenze beim Einlesen, weshalb im DOM
Felder im falschen Formular landen. Ausgeliefert wird gültiges HTML, die
Wirkung zeigt sich erst im Browser. Gehört zum Umbau der Ausgabe.
