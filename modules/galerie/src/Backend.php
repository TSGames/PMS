<?php

namespace Pms\Modules\Galerie;

use Pms\Backend\Controller\Controller;
use Pms\Backend\View\Components;
use Pms\Backend\View\Form;
use Pms\Data\Db;
use Pms\Module\Registry;
use Pms\Support\Csrf;
use Pms\Support\Errors;
use Pms\Support\Flash;
use Pms\Support\Html;
use Pms\Support\Request;

/**
 * Backend area of the gallery: albums with their pictures, the access code.
 *
 * Follows the pattern of every backend controller (process input, ask
 * before deleting, render); see src/backend/README.md. Pictures are
 * uploaded one by one through the admin endpoint "upload" (Api), after the
 * browser shrank them (public/galerie-admin.js).
 */
final class Backend extends Controller
{
    private const TABS = ['albums' => 'Alben', 'highlights' => 'Highlights', 'access' => 'Zugang & Einstellungen', 'import' => 'Altbestand übernehmen'];

    /** Highlight setting of a picture. */
    private const HIGHLIGHT = [0 => 'Highlight: automatisch', 1 => 'Highlight: immer', -1 => 'Highlight: nie'];

    /** Filter of the highlights tab: key => [label, SQL condition on p.* (fixed text)]. */
    private const FEATURES = [
        'auswahl' => ['Ausgewählte Highlights', ''],
        'immer' => ['Highlight: immer', 'p.highlight = 1'],
        'nie' => ['Highlight: nie', 'p.highlight = -1'],
        'gruppen' => ['Gruppen (ab 10 Gesichtern)', 'p.faces >= 10'],
        'personen' => ['1 bis 9 Gesichter', 'p.faces BETWEEN 1 AND 9'],
        'ohne' => ['Ohne Gesichter', 'p.faces = 0'],
        'unscharf' => ['Unscharf', 'p.sharpness BETWEEN 0 AND 399'],
        'dunkel' => ['Dunkel', 'p.brightness BETWEEN 0 AND 59'],
        'hell' => ['Überbelichtet', '(p.brightness > 200 OR p.clipped > 250)'],
        'offen' => ['Noch nicht bewertet', 'p.faces = -1'],
    ];

    /** Seconds per step of the import; the progress shows between steps. */
    private const IMPORT_STEP_SECONDS = 5.0;

    /** Session key: folder and selection of a running import. */
    private const IMPORT_SESSION = 'mod_galerie_import';

    #[\Override]
    public function action(): string
    {
        return 'mod_galerie';
    }

    #[\Override]
    public function handle(): string
    {
        if (Request::submitted('album')) {
            $entered = $this->saveAlbum();
            if ($entered !== null) {
                return $this->albumForm($entered);
            }
        }
        if (Request::submitted('pictures') || Request::string('move') !== '') {
            $this->savePictures();
        }
        if (Request::submitted('pictures_delete')) {
            $page = $this->confirmPictures();
            if ($page !== null) {
                return $page;
            }
        }
        if (Request::submitted('access_code')) {
            $this->saveCode();
        }
        if (Request::submitted('repair_thumbs')) {
            $this->repairThumbs();
        }
        if (Request::submitted('repair_rows')) {
            return $this->confirmRemoveRows();
        }
        if (Request::submitted('rate_retry')) {
            $this->retryRating();
        }
        if (Request::submitted('highlights_save')) {
            $this->saveHighlights();
        }
        if (Request::submitted('access_settings')) {
            $this->saveSettings();
        }
        if (Request::submitted('legacy_import') || Request::submitted('legacy_continue')) {
            return $this->runImport();
        }
        if (Request::submitted('confirm_delete') && $this->checkToken()) {
            $this->delete(Request::string('delete_kind'), Request::int('delete_id'));
        }

        if (($id = Request::queryInt('delete')) > 0 && ($album = Albums::find($id)) !== null) {
            $count = count(Albums::pictures($id));
            return $this->confirm('album', $id, 'Album löschen: ' . (string)$album->title,
                $count > 0 ? 'Die ' . $count . ' Bilder darin werden ebenfalls gelöscht.' : '');
        }

        if (Request::string('new') !== '') {
            return $this->albumForm(null);
        }
        if (($id = Request::queryInt('edit')) > 0 && ($album = Albums::find($id)) !== null) {
            return $this->albumPage($album);
        }

        return match (Request::string('tab')) {
            'access' => $this->accessPage(),
            'highlights' => $this->highlightsPage(),
            'import' => $this->importPage(),
            default => $this->albumsOverview(),
        };
    }

    // -----------------------------------------------------------------
    // Albums
    // -----------------------------------------------------------------

    /** @return object|null The entered values if nothing was saved */
    private function saveAlbum(): ?object
    {
        if (!$this->checkToken()) {
            return null;
        }

        $id = Request::int('id');
        $date = Request::string('date');
        $data = [
            'title' => Request::string('title'),
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : '',
            'description' => Request::text('description'),
            'intern' => Request::checkbox('intern'),
        ];
        $entered = (object)($data + ['id' => $id]);

        if ($data['title'] === '') {
            Errors::add('title', 'Bitte geben Sie einen Titel an.');
        }
        if ($date !== '' && $data['date'] === '') {
            Errors::add('date', 'Das Datum ist ungültig.');
        }
        if (Errors::has()) {
            return $entered;
        }

        $saved = Albums::save($id, $data);
        if ($saved === 0) {
            Flash::error('Das Album konnte nicht gespeichert werden.');
            return $entered;
        }

        Flash::success($id > 0 ? 'Album gespeichert.' : 'Album angelegt. Jetzt Bilder hinzufügen.');
        $this->redirect(['edit' => $saved]);
    }

    private function albumFields(?object $album): string
    {
        $value = static fn(string $key): string => $album !== null ? (string)($album->$key ?? '') : '';

        return Form::field('Titel', Html::input('title', $value('title'), ['id' => 'title', 'maxlength' => 120]), ['name' => 'title', 'required' => true])
            . Form::field('Datum', Html::input('date', $value('date'), ['id' => 'date', 'type' => 'date']), [
                'name' => 'date',
                'hint' => 'Ordnet das Album dem Jahr zu; neueste stehen oben.',
            ])
            . Form::field('Beschreibung', Html::textarea('description', $value('description'), 3, 60, ['id' => 'description']), ['name' => 'description'])
            . Form::check(
                Html::checkbox('intern', $album !== null && (int)$album->intern === 1),
                'Intern: nur mit Zugangscode sichtbar',
                ['hint' => 'Ohne Code erscheint das Album nirgends auf der Website.']
            );
    }

    private function albumForm(?object $album): string
    {
        $isEdit = $album !== null && (int)$album->id > 0;

        return Components::pageHeader($isEdit ? 'Album bearbeiten' : 'Neues Album')
            . Html::formOpen($this->action())
            . Html::hidden('id', $isEdit ? (int)$album->id : 0)
            . Form::card(Form::section('', $this->albumFields($album)), Form::actions('album', $isEdit ? 'Speichern' : 'Anlegen', $this->url()))
            . Html::formClose();
    }

    /** One album: its details, the upload and the pictures. */
    private function albumPage(object $album): string
    {
        $id = (int)$album->id;
        $pictures = Albums::pictures($id);
        $bytes = 0;
        foreach ($pictures as $picture) {
            $bytes += (int)$picture->bytes + (int)$picture->thumb_bytes;
        }

        $html = Components::pageHeader(
            (string)$album->title,
            'Auf der Website: #galerie_' . (string)$album->slug . '# bettet nur dieses Album ein. '
            . count($pictures) . ' Bilder, ' . self::size($bytes) . '.',
            Components::secondary('Alle Alben', $this->url(), 'chevron-left')
            . ($pictures === [] ? '' : ' ' . Components::secondary('Album als ZIP (JPG)', Registry::adminEndpointUrl('galerie', 'zip') . '?album=' . $id, 'archive'))
        )
            . $this->assets()
            . Html::formOpen($this->action())
            . Html::hidden('id', $id)
            . Form::card(Form::section('Angaben', $this->albumFields($album)), Form::actions('album', 'Speichern', ''))
            . Html::formClose();

        // Upload: galerie-admin.js shrinks each picture in the browser and
        // sends it alone, so twenty phone photos never hit post_max_size
        $html .= '<div class="form-card"><div class="form-section"><h3 class="form-section-title">Bilder hinzufügen</h3>'
            . '<div class="galerie-upload" data-galerie-upload'
            . ' data-url="' . Html::e(Registry::adminEndpointUrl('galerie', 'upload')) . '"'
            . ' data-album="' . $id . '" data-token="' . Html::e(Csrf::token()) . '"'
            . ' data-max-bytes="' . Albums::maxBytes() . '" data-max-pixels="' . Albums::MAX_PIXELS . '"'
            . self::detectorAttributes() . '>'
            . '<label class="galerie-drop"><input type="file" accept="image/*" multiple data-no-buffer>'
            . '<span>Bilder wählen oder hierher ziehen</span>'
            . '<small>Jedes Bild wird auf höchstens ' . Albums::maxKilobytes() . ' KB und 3 Megapixel verkleinert.</small></label>'
            . self::detectCheckbox()
            . '<ol class="galerie-progress" aria-live="polite"></ol>'
            . '</div></div></div>';

        if ($pictures === []) {
            return $html . Components::emptyState('Noch keine Bilder', 'Wählen Sie oben Bilder aus; sie erscheinen danach hier.');
        }

        $cover = (int)$album->cover > 0 ? (int)$album->cover : (int)$pictures[0]->id;
        $chosen = $this->chosenIds(substr((string)$album->date, 0, 4));
        $html .= $this->ratingBox($id);
        $grid = '';
        foreach ($pictures as $index => $picture) {
            $pid = (int)$picture->id;
            $grid .= '<figure class="galerie-admin-item">'
                . '<a href="' . Html::e(View::imageUrl($picture, false)) . '" target="_blank" rel="noopener" style="background-color:' . Html::e((string)$picture->color) . '">'
                . '<img src="' . Html::e(View::imageUrl($picture, true)) . '" alt="" loading="lazy" width="' . (int)$picture->thumb_width . '" height="' . (int)$picture->thumb_height . '"></a>'
                . '<figcaption>'
                . '<input type="text" name="caption[' . $pid . ']" value="' . Html::e((string)$picture->caption) . '" placeholder="Bildunterschrift" maxlength="300" aria-label="Bildunterschrift">'
                . '<span class="galerie-admin-row">'
                . '<label title="Titelbild des Albums"><input type="radio" name="cover" value="' . $pid . '"' . ($pid === $cover ? ' checked' : '') . '> Titelbild</label>'
                . '<label><input type="checkbox" name="select[]" value="' . $pid . '"> Markieren</label>'
                . '</span><span class="galerie-admin-row">'
                . '<button type="submit" name="move" value="' . $pid . ':-1" class="btn btn-secondary btn-sm"' . ($index === 0 ? ' disabled' : '') . ' title="Nach vorn">&#8249;</button>'
                . '<small>' . (int)$picture->width . '×' . (int)$picture->height . ', ' . self::size((int)$picture->bytes) . '</small>'
                . '<button type="submit" name="move" value="' . $pid . ':1" class="btn btn-secondary btn-sm"' . ($index === count($pictures) - 1 ? ' disabled' : '') . ' title="Nach hinten">&#8250;</button>'
                . '</span>'
                . self::rating($picture, isset($chosen[$pid]))
                . Html::select('highlight[' . $pid . ']', self::HIGHLIGHT, (int)$picture->highlight, ['aria-label' => 'Highlight'])
                . '</figcaption></figure>';
        }

        return $html
            . Html::formOpen($this->action())
            . Html::hidden('album_id', $id)
            . '<div class="form-card"><div class="form-section"><h3 class="form-section-title">Bilder</h3>'
            . '<div class="galerie-admin-grid">' . $grid . '</div></div>'
            . '<div class="form-actions"><input type="submit" name="pictures" value="Speichern">'
            . '<button type="submit" formaction="' . Html::e(Registry::adminEndpointUrl('galerie', 'zip')) . '" class="btn btn-secondary" title="Als JPG in einer ZIP-Datei">Markierte als ZIP</button>'
            . '<span class="form-actions-end"><input type="submit" name="pictures_delete" class="danger" value="Markierte löschen"></span></div></div>'
            . Html::formClose();
    }

    /** Captions, cover and order of an album's pictures. */
    private function savePictures(): never
    {
        $album = Albums::find(Request::int('album_id'));
        if ($album === null || !$this->checkToken()) {
            $this->redirect();
        }
        $id = (int)$album->id;
        $pictures = [];
        foreach (Albums::pictures($id) as $picture) {
            $pictures[(int)$picture->id] = $picture;
        }

        $captions = $_POST['caption'] ?? [];
        if (is_array($captions)) {
            foreach ($captions as $pid => $caption) {
                $pid = (int)$pid;
                if (isset($pictures[$pid]) && is_string($caption) && trim($caption) !== (string)$pictures[$pid]->caption) {
                    Db::update(Albums::PICTURE, $pid, ['caption' => mb_substr(trim($caption), 0, 300)]);
                }
            }
        }

        $this->storeHighlightChoices($pictures);

        $cover = Request::int('cover');
        if (isset($pictures[$cover])) {
            Db::update(Albums::ALBUM, $id, ['cover' => $cover]);
        }

        if (preg_match('/^(\d+):(-1|1)$/', Request::string('move'), $m) === 1 && isset($pictures[(int)$m[1]])) {
            Albums::move($pictures[(int)$m[1]], (int)$m[2]);
        } else {
            Flash::success('Bilder gespeichert.');
        }
        $this->redirect(['edit' => $id]);
    }

    /** Asks before deleting the marked pictures. */
    private function confirmPictures(): ?string
    {
        $album = Albums::find(Request::int('album_id'));
        if ($album === null || !$this->checkToken()) {
            return null;
        }
        $ids = array_values(array_filter(Request::intList('select'), static fn(int $pid): bool => ($p = Albums::picture($pid)) !== null && (int)$p->album === (int)$album->id));
        if ($ids === []) {
            Flash::error('Bitte markieren Sie zuerst die Bilder, die gelöscht werden sollen.');
            $this->redirect(['edit' => (int)$album->id]);
        }

        return Components::pageHeader('Löschen bestätigen')
            . Html::formOpen($this->action())
            . Html::hidden('delete_kind', 'pictures')
            . Html::hidden('delete_id', (int)$album->id)
            . implode('', array_map(static fn(int $pid): string => Html::hidden('delete_pictures[]', $pid), $ids))
            . '<div class="form-card"><div class="form-section"><p>'
            . Html::e(count($ids) === 1 ? '1 Bild aus „' . $album->title . '“ löschen?' : count($ids) . ' Bilder aus „' . $album->title . '“ löschen?')
            . '</p></div><div class="form-actions">'
            . '<input type="submit" name="confirm_delete" class="danger" value="Löschen">'
            . Html::button('Abbrechen', $this->url(['edit' => (int)$album->id]), 'btn btn-secondary')
            . '</div></div>'
            . Html::formClose();
    }

    private function albumsOverview(): string
    {
        $years = [];
        $all = Albums::all(true);
        foreach ($all as $album) {
            $year = substr((string)$album->date, 0, 4);
            if ($year !== '') {
                $years[$year] = $year;
            }
        }
        $year = Request::string('jahr');
        $search = mb_strtolower(Request::string('q'));

        $rows = [];
        foreach ($all as $album) {
            if (($year !== '' && !str_starts_with((string)$album->date, $year))
                || ($search !== '' && !str_contains(mb_strtolower((string)$album->title), $search))) {
                continue;
            }
            $cover = $album->cover_picture;
            $rows[] = [
                $cover === null ? '' : '<img class="galerie-admin-thumb" src="' . Html::e(View::imageUrl($cover, true)) . '" alt="" width="48" height="36" loading="lazy">',
                '<a href="' . Html::e($this->url(['edit' => (int)$album->id])) . '">' . Html::e((string)$album->title) . '</a>',
                Html::e(Albums::germanDate((string)$album->date)),
                (int)$album->intern === 1 ? Components::chip('Intern', 'warn') : Components::chip('Öffentlich', 'success'),
                (string)(int)$album->pictures,
                self::size((int)$album->size),
                Components::actions(
                    Components::action('edit', $this->url(['edit' => (int)$album->id]), 'Bearbeiten'),
                    Components::action('trash', $this->url(['delete' => (int)$album->id]), 'Löschen', 'danger')
                ),
            ];
        }

        $total = Albums::totalBytes();
        $quota = Albums::quotaMb() * 1024 * 1024;
        $html = $this->filesNotice();
        $usage = $html . '<div class="notice' . ($total > $quota ? ' notice-warn' : '') . '">Speicher: ' . self::size($total)
            . ' von ' . self::size($quota) . ' (Warnschwelle, unter „Zugang & Einstellungen“ einstellbar)'
            . ($total > $quota ? ' - die Warnschwelle ist überschritten.' : '') . '</div>';

        $filter = '<form class="galerie-admin-filter" method="get" action="' . Html::e($this->url()) . '">'
            . Html::input('q', Request::string('q'), ['type' => 'search', 'placeholder' => 'Album suchen', 'aria-label' => 'Album suchen'])
            . Html::select('jahr', ['' => 'Alle Jahre'] + $years, $year, ['aria-label' => 'Jahr'])
            . '<button type="submit" class="btn btn-secondary">Filtern</button></form>';

        return Components::pageHeader(
            'Galerie',
            'Auf der Website: #galerie# zeigt alle Alben nach Jahren, #galerie_<kennung># ein einzelnes Album.',
            Components::primary('Neues Album', $this->url(['new' => 'yes']))
        )
            . $this->assets()
            . $this->tabs('albums')
            . $usage
            . $filter
            . Components::table(
                [
                    ['label' => 'Bild'],
                    ['label' => 'Titel', 'class' => 'cell-title'],
                    ['label' => 'Datum'],
                    ['label' => 'Sichtbar'],
                    ['label' => 'Bilder'],
                    ['label' => 'Speicher'],
                    ['label' => 'Aktionen', 'class' => 'cell-actions'],
                ],
                $rows,
                $this->action(),
                null,
                $all === [] ? 'Es gibt noch keine Alben.' : 'Kein Album passt zum Filter.'
            );
    }

    // -----------------------------------------------------------------
    // Access code
    // -----------------------------------------------------------------

    private function saveCode(): never
    {
        if (!$this->checkToken()) {
            $this->redirect(['tab' => 'access']);
        }

        $mode = Request::string('access_code');
        if ($mode === 'remove') {
            Access::setCode('');
            Flash::success('Zugangscode entfernt. Interne Alben sieht jetzt nur noch, wer im Backend angemeldet ist.');
            $this->redirect(['tab' => 'access']);
        }

        $code = $mode === 'generate' ? Access::generate() : Access::normalize(Request::string('code'));
        if (preg_match('/^[a-z0-9-]{6,40}$/', $code) !== 1) {
            Flash::error('Der Code braucht 6 bis 40 Zeichen: Buchstaben a-z, Ziffern, Bindestrich.');
            $this->redirect(['tab' => 'access']);
        }

        Access::setCode($code);
        Flash::success('Neuer Zugangscode gesetzt. Bisherige Zugänge gelten nicht mehr.');
        $this->redirect(['tab' => 'access']);
    }

    private function saveSettings(): never
    {
        if ($this->checkToken()) {
            Albums::setSetting('page', (string)max(0, Request::int('page')));
            Albums::setSetting('quota_mb', (string)max(0, Request::int('quota_mb')));
            Albums::setSetting('highlights_per_year', (string)max(0, min(48, Request::int('highlights_per_year', Highlights::DEFAULT_PER_YEAR))));
            $kb = Request::int('max_kb');
            Albums::setSetting('max_kb', (string)max(Albums::MIN_KB, min(Albums::MAX_KB, $kb > 0 ? $kb : Albums::DEFAULT_MAX_KB)));
            Flash::success('Einstellungen gespeichert.');
        }
        $this->redirect(['tab' => 'access']);
    }

    private function accessPage(): string
    {
        $code = Access::code();
        $html = Components::pageHeader('Galerie', 'Ein gemeinsamer Code öffnet alle internen Alben, auch als QR-Link. Ein neuer Code beendet alle bisherigen Zugänge.')
            . $this->assets()
            . $this->tabs('access');

        if ($code !== '') {
            $link = Access::link($code);
            $html .= '<div class="form-card galerie-access-card"><div class="form-section">'
                . '<h3 class="form-section-title">Aktueller Zugang</h3>'
                . '<p>Code: <strong class="galerie-code">' . Html::e($code) . '</strong></p>'
                . '<p>Link: <a href="' . Html::e($link) . '" target="_blank" rel="noopener">' . Html::e($link) . '</a></p>'
                . '<div class="galerie-qr" data-galerie-qr="' . Html::e($link) . '" role="img" aria-label="QR-Code des Links"></div>'
                . '<p class="field-hint">Wer den QR-Code scannt oder den Link öffnet, sieht die internen Alben auf diesem Gerät ein Jahr lang. '
                . 'Ohne den Code bleiben sie unsichtbar; ein Feld „Zugangscode eingeben“ unter der Galerie hilft Mitgliedern ohne QR-Code.</p>'
                . '</div><div class="form-actions"><button type="button" class="btn btn-secondary" data-galerie-print>Drucken</button></div></div>';
        } else {
            $html .= '<div class="notice">Es ist kein Zugangscode gesetzt. Interne Alben sehen nur Benutzer, die im Backend angemeldet sind.</div>';
        }

        $html .= Html::formOpen($this->action(), ['tab' => 'access'])
            . Form::card(
                Form::section($code === '' ? 'Code festlegen' : 'Code ändern',
                    Form::field('Eigener Code', Html::input('code', '', ['id' => 'code', 'maxlength' => 40, 'autocomplete' => 'off']), [
                        'name' => 'code',
                        'hint' => '6 bis 40 Zeichen: Buchstaben, Ziffern, Bindestrich. Groß- und Kleinschreibung zählt nicht.',
                    ])),
                '<div class="form-actions">'
                . '<button type="submit" name="access_code" value="own">Diesen Code setzen</button>'
                . '<button type="submit" name="access_code" value="generate" class="btn btn-secondary">Zufälligen Code erzeugen</button>'
                . ($code === '' ? '' : '<span class="form-actions-end"><button type="submit" name="access_code" value="remove" class="danger">Code entfernen</button></span>')
                . '</div>'
            )
            . Html::formClose();

        $pages = ['0' => '– automatisch: Inhalt mit #galerie# –'];
        foreach (Db::select('SELECT id, name FROM ' . Db::table('item') . " WHERE content LIKE '%#galerie%' ORDER BY name") as $item) {
            $pages[(string)(int)$item->id] = (string)$item->name . ' (Nr. ' . (int)$item->id . ')';
        }

        return $html
            . Html::formOpen($this->action(), ['tab' => 'access'])
            . Form::card(
                Form::section('Einstellungen',
                    Form::field('Seite der Galerie', Html::select('page', $pages, Albums::setting('page') === '' ? '0' : Albums::setting('page'), ['id' => 'page']), [
                        'name' => 'page',
                        'hint' => 'Dorthin führt der QR-Link nach dem Freischalten.',
                    ])
                    . Form::field('Größe je Bild (KB)', Html::input('max_kb', Albums::maxKilobytes(), ['id' => 'max_kb', 'type' => 'number', 'min' => Albums::MIN_KB, 'max' => Albums::MAX_KB])
                        . self::sizeTable(), [
                        'name' => 'max_kb',
                        'hint' => Albums::MIN_KB . ' bis ' . Albums::MAX_KB . ' KB, Standard ' . Albums::DEFAULT_MAX_KB . '. Weniger kostet Auflösung, nicht Qualität. '
                            . 'Gilt für neue Bilder und den Import; vorhandene bleiben, wie sie sind.',
                    ])
                    . Form::field('Highlights je Jahr', Html::input('highlights_per_year', Highlights::perYear(), ['id' => 'highlights_per_year', 'type' => 'number', 'min' => 0, 'max' => 48]), [
                        'name' => 'highlights_per_year',
                        'hint' => '0 schaltet die Highlights ab. Verteilt über die Termine des Jahres, siehe Reiter „Highlights“.',
                    ])
                    . Form::field('Warnschwelle Speicher (MB)', Html::input('quota_mb', Albums::quotaMb(), ['id' => 'quota_mb', 'type' => 'number', 'min' => 1]), [
                        'name' => 'quota_mb',
                        'hint' => 'Darüber erscheint in der Albenliste ein Hinweis. Hochladen bleibt möglich.',
                    ])),
                Form::actions('access_settings', 'Speichern', '')
            )
            . Html::formClose();
    }

    // -----------------------------------------------------------------
    // Import of the former gallery
    // -----------------------------------------------------------------

    private function importPage(): string
    {
        $path = Request::string('pfad', LegacyImport::DEFAULT_PATH);
        $html = Components::pageHeader('Galerie', 'Übernimmt die Alben der bisherigen Galerie (bilder/index.php). Jedes Bild wird dabei auf höchstens ' . Albums::maxKilobytes() . ' KB verkleinert; die Originale bleiben unverändert liegen.')
            . $this->assets()
            . $this->tabs('import')
            . '<form class="galerie-admin-filter" method="get" action="' . Html::e($this->url()) . '">'
            . Html::hidden('tab', 'import')
            . Html::input('pfad', $path, ['aria-label' => 'Ordner der bisherigen Galerie'])
            . '<button type="submit" class="btn btn-secondary">Ordner lesen</button></form>';

        $base = LegacyImport::resolve($path);
        if ($base === null) {
            return $html . Components::emptyState('Ordner nicht gefunden', 'Der Pfad muss ein Ordner unterhalb des Webroots sein, etwa bilder/galleries.');
        }
        $galleries = LegacyImport::scan($base);
        if ($galleries === []) {
            return $html . Components::emptyState('Keine Alben gefunden', 'In diesem Ordner liegen keine Unterordner mit Bildern.');
        }

        $albums = LegacyImport::albums();
        $rows = [];
        $total = 0;
        $open = 0;
        foreach ($galleries as $index => $gallery) {
            $done = isset($albums[$gallery['key']]) ? count(LegacyImport::importedFiles($albums[$gallery['key']])) : 0;
            $count = count($gallery['files']);
            $complete = $done >= $count;
            $total += $count;
            $open += $complete ? 0 : $count - $done;
            $rows[] = [
                '<input type="checkbox" name="import[' . $index . ']" value="' . Html::e($gallery['key']) . '"' . ($complete ? '' : ' checked') . ' aria-label="Übernehmen">',
                '<input type="checkbox" name="intern[' . $index . ']" value="1"' . ($gallery['intern'] ? ' checked' : '') . ' aria-label="Intern"'
                . (isset($albums[$gallery['key']]) ? ' disabled title="Album existiert schon; intern/öffentlich dort ändern"' : '') . '>',
                Html::e($gallery['title']) . '<br><small>' . Html::e($gallery['key']) . '</small>',
                Html::e(Albums::germanDate($gallery['date'])),
                (string)$count,
                $done === 0 ? '' : ($complete ? Components::chip('Fertig', 'success') : $done . ' von ' . $count),
            ];
        }

        return $html
            . '<div class="notice">' . count($galleries) . ' Alben mit ' . $total . ' Bildern gefunden, ' . $open . ' Bilder sind noch nicht übernommen. '
            . 'Ein zweiter Lauf setzt fort und legt nichts doppelt an. Vorgeschlagen als intern: Ordner mit „Trauer“ im Namen.</div>'
            . Html::formOpen($this->action(), ['tab' => 'import'])
            . Html::hidden('pfad', $path)
            // Shown by galerie-admin.js; without JavaScript each box is ticked by hand
            . '<div class="galerie-admin-checks" data-galerie-checks hidden>'
            . '<span>Übernehmen:</span>'
            . '<button type="button" class="btn btn-secondary btn-sm" data-check="import" data-value="1">Alle</button>'
            . '<button type="button" class="btn btn-secondary btn-sm" data-check="import" data-value="0">Keine</button>'
            . '<span>Intern:</span>'
            . '<button type="button" class="btn btn-secondary btn-sm" data-check="intern" data-value="1">Alle</button>'
            . '<button type="button" class="btn btn-secondary btn-sm" data-check="intern" data-value="0">Keine</button>'
            . '<span class="field-hint" data-check-count aria-live="polite"></span>'
            . '</div>'
            . Components::table(
                [
                    ['label' => 'Übernehmen'],
                    ['label' => 'Intern'],
                    ['label' => 'Album', 'class' => 'cell-title'],
                    ['label' => 'Datum'],
                    ['label' => 'Bilder'],
                    ['label' => 'Stand'],
                ],
                $rows,
                $this->action()
            )
            . '<div class="form-actions"><input type="submit" name="legacy_import" value="Markierte übernehmen"' . ($open === 0 ? ' disabled' : '') . '></div>'
            . Html::formClose();
    }

    /**
     * Imports in steps of about 15 seconds; the progress page continues by
     * itself until everything is done.
     */
    private function runImport(): string
    {
        if (!$this->checkToken()) {
            $this->redirect(['tab' => 'import']);
        }

        if (Request::submitted('legacy_import')) {
            $base = LegacyImport::resolve(Request::string('pfad'));
            $keys = $_POST['import'] ?? [];
            $intern = $_POST['intern'] ?? [];
            $selected = [];
            if (is_array($keys)) {
                foreach ($keys as $index => $key) {
                    if (is_string($key)) {
                        $selected[$key] = is_array($intern) && isset($intern[$index]);
                    }
                }
            }
            if ($base === null || $selected === []) {
                Flash::error('Bitte mindestens ein Album markieren.');
                // Back to the same folder, not to the default one
                $this->redirect(['tab' => 'import', 'pfad' => Request::string('pfad', LegacyImport::DEFAULT_PATH)]);
            }
            $_SESSION[self::IMPORT_SESSION] = ['base' => $base, 'selected' => $selected, 'pictures' => 0, 'albums' => 0, 'errors' => []];
        }

        $state = $_SESSION[self::IMPORT_SESSION] ?? null;
        if (!is_array($state) || !is_string($state['base'] ?? null) || !is_array($state['selected'] ?? null)) {
            $this->redirect(['tab' => 'import']);
        }

        /** @var array<string, bool> $selected */
        $selected = $state['selected'];
        // Short steps: the page only changes between two of them
        $result = LegacyImport::run($state['base'], $selected, self::IMPORT_STEP_SECONDS);
        $state['pictures'] = (int)$state['pictures'] + $result['pictures'];
        $state['albums'] = (int)$state['albums'] + $result['albums'];
        $state['errors'] = array_slice(array_merge((array)$state['errors'], $result['errors']), -50);
        $_SESSION[self::IMPORT_SESSION] = $state;

        if ($result['done']) {
            unset($_SESSION[self::IMPORT_SESSION]);
            $errors = (array)$state['errors'];
            Flash::success($state['albums'] . ' Alben angelegt, ' . $state['pictures'] . ' Bilder übernommen.'
                . ($errors === [] ? '' : ' ' . count($errors) . ' Bilder ließen sich nicht lesen: ' . implode('; ', array_map('strval', array_slice($errors, 0, 5)))));
            $this->redirect(['tab' => 'import', 'pfad' => Request::string('pfad', LegacyImport::DEFAULT_PATH)]);
        }

        $done = (int)$state['pictures'];
        $total = $done + $result['remaining'];
        $percent = $total > 0 ? (int)floor(100 * $done / $total) : 0;

        return Components::pageHeader('Altbestand wird übernommen')
            . $this->assets()
            . Html::formOpen($this->action(), ['tab' => 'import'])
            . Html::hidden('pfad', Request::string('pfad'))
            . '<div class="form-card"><div class="form-section galerie-import-progress">'
            . '<progress value="' . $done . '" max="' . max(1, $total) . '">' . $percent . ' %</progress>'
            . '<p><strong>' . $percent . ' %</strong> - ' . $done . ' von ' . $total . ' Bildern übernommen, '
            . (int)$state['albums'] . ' Alben angelegt.</p>'
            . '<p class="galerie-import-running" data-galerie-running hidden>Läuft … nächster Schritt wird übernommen.</p>'
            . '<p class="field-hint">Die Seite setzt alle paar Sekunden von selbst fort. Das Fenster bitte offen und im Vordergrund lassen: '
            . 'Handys halten Seiten im Hintergrund an. Steht die Anzeige länger als eine Minute, „Weiter“ antippen - es geht dort weiter, wo es aufgehört hat.</p>'
            . '</div><div class="form-actions"><input type="submit" name="legacy_continue" value="Weiter" data-galerie-autosubmit>'
            . Html::button('Anhalten', $this->url(['tab' => 'import']), 'btn btn-secondary') . '</div></div>'
            . Html::formClose()
            . '<script>setTimeout(function () {'
            . ' var b = document.querySelector("[data-galerie-autosubmit]"), r = document.querySelector("[data-galerie-running]");'
            . ' if (!b) { return; } if (r) { r.hidden = false; } b.click(); b.disabled = true; b.value = "Läuft …";'
            . ' }, 300);</script>';
    }

    // -----------------------------------------------------------------
    // Shared
    // -----------------------------------------------------------------

    private function delete(string $kind, int $id): never
    {
        if ($kind === 'album' && Albums::find($id) !== null) {
            Albums::delete($id);
            Flash::success('Album gelöscht.');
            $this->redirect();
        }

        if ($kind === 'rows') {
            $count = 0;
            foreach (Albums::missingFiles()['files'] as $picture) {
                Albums::deletePicture($picture);
                $count++;
            }
            Flash::success($count === 1 ? '1 Eintrag ohne Bilddatei gelöscht.' : $count . ' Einträge ohne Bilddatei gelöscht.');
            $this->redirect();
        }

        if ($kind === 'pictures' && Albums::find($id) !== null) {
            $count = 0;
            foreach (Request::intList('delete_pictures') as $pid) {
                $picture = Albums::picture($pid);
                if ($picture !== null && (int)$picture->album === $id) {
                    Albums::deletePicture($picture);
                    $count++;
                }
            }
            Flash::success($count === 1 ? '1 Bild gelöscht.' : $count . ' Bilder gelöscht.');
            $this->redirect(['edit' => $id]);
        }
        $this->redirect();
    }

    private function confirm(string $kind, int $id, string $question, string $hint = ''): string
    {
        return Components::pageHeader('Löschen bestätigen')
            . Html::formOpen($this->action())
            . Html::hidden('delete_kind', $kind)
            . Html::hidden('delete_id', $id)
            . '<div class="form-card"><div class="form-section"><p>' . Html::e($question) . '</p>'
            . ($hint === '' ? '' : '<div class="notice notice-warn">' . Html::e($hint) . '</div>')
            . '</div><div class="form-actions">'
            . '<input type="submit" name="confirm_delete" class="danger" value="Löschen">'
            . Html::button('Abbrechen', $this->url(), 'btn btn-secondary')
            . '</div></div>'
            . Html::formClose();
    }

    private function tabs(string $current): string
    {
        $html = '<nav class="tabs">';
        foreach (self::TABS as $tab => $label) {
            $html .= '<a class="tab' . ($tab === $current ? ' active' : '') . '" href="'
                . Html::e($this->url($tab === 'albums' ? [] : ['tab' => $tab])) . '">' . Html::e($label) . '</a>';
        }
        return $html . '</nav>';
    }

    // -----------------------------------------------------------------
    // Missing files
    // -----------------------------------------------------------------

    /** A hint with the repair buttons when files are missing on disk. */
    private function filesNotice(): string
    {
        $missing = Albums::missingFiles();
        $thumbs = count($missing['thumbs']);
        $files = count($missing['files']);
        if ($thumbs === 0 && $files === 0) {
            return '';
        }
        $text = [];
        if ($thumbs > 0) {
            $text[] = $thumbs === 1 ? '1 Vorschaubild fehlt oder ist kaputt' : $thumbs . ' Vorschaubilder fehlen oder sind kaputt';
        }
        if ($files > 0) {
            $text[] = $files === 1 ? '1 Eintrag hat keine Bilddatei mehr' : $files . ' Einträge haben keine Bilddatei mehr';
        }
        return Html::formOpen($this->action())
            . '<div class="notice notice-warn galerie-repair"><span>' . Html::e(implode(', ', $text)) . '.</span> '
            . ($thumbs > 0 ? '<button type="submit" name="repair_thumbs" value="1" class="btn btn-secondary btn-sm">Vorschaubilder neu erzeugen</button> ' : '')
            . ($files > 0 ? '<button type="submit" name="repair_rows" value="1" class="btn btn-secondary btn-sm">Einträge ohne Bilddatei löschen</button>' : '')
            . '</div>'
            . Html::formClose();
    }

    private function repairThumbs(): never
    {
        if ($this->checkToken()) {
            @set_time_limit(300);
            $done = 0;
            $failed = 0;
            foreach (Albums::missingFiles()['thumbs'] as $picture) {
                Albums::rebuildThumb($picture) ? $done++ : $failed++;
            }
            $failed === 0
                ? Flash::success($done === 1 ? '1 Vorschaubild neu erzeugt.' : $done . ' Vorschaubilder neu erzeugt.')
                : Flash::error($done . ' Vorschaubilder neu erzeugt, ' . $failed . ' ließen sich nicht erzeugen (Bilddatei unlesbar).');
        }
        $this->redirect();
    }

    /** Asks before removing rows whose picture file is gone. */
    private function confirmRemoveRows(): ?string
    {
        if (!$this->checkToken()) {
            return null;
        }
        $rows = Albums::missingFiles()['files'];
        if ($rows === []) {
            $this->redirect();
        }
        $albums = [];
        foreach ($rows as $picture) {
            $album = Albums::find((int)$picture->album);
            $title = $album !== null ? (string)$album->title : 'Album ' . (int)$picture->album;
            $albums[$title] = ($albums[$title] ?? 0) + 1;
        }
        $list = '';
        foreach ($albums as $title => $count) {
            $list .= '<li>' . Html::e($title) . ': ' . $count . '</li>';
        }
        return $this->confirm('rows', 0, count($rows) === 1 ? '1 Eintrag ohne Bilddatei löschen?' : count($rows) . ' Einträge ohne Bilddatei löschen?',
            'Die Bilder selbst sind schon weg; gelöscht werden nur die Einträge, die auf sie zeigen. Betroffene Alben: ' . strip_tags(str_replace('</li><li>', ', ', $list)));
    }

    // -----------------------------------------------------------------
    // Highlights
    // -----------------------------------------------------------------

    /** @return array<int, true> ids of the current highlights of a year */
    private function chosenIds(string $year): array
    {
        $ids = [];
        if (preg_match('/^\d{4}$/', $year) === 1) {
            foreach (Highlights::forYear($year, true) as $picture) {
                $ids[(int)$picture->id] = true;
            }
        }
        return $ids;
    }

    /** Where the browser finds the face detector (galerie-admin.js: loadDetector). */
    public static function detectorAttributes(): string
    {
        $manifest = Registry::find('galerie');
        if ($manifest === null) {
            return '';
        }
        $asset = static fn(string $file): string => htmlspecialchars_decode(Registry::assetUrl($manifest, $file));
        return ' data-script="' . Html::e($asset('face-api.js')) . '"'
            . ' data-model="' . Html::e($asset('faces-model.json')) . '"'
            . ' data-weights="' . Html::e($asset('faces-model.bin')) . '"';
    }

    /** "Count faces while uploading"; the browser remembers the choice. */
    public static function detectCheckbox(): string
    {
        return '<label class="galerie-detect"><input type="checkbox" data-detect checked> Personen gleich mit erkennen'
            . ' <small>(für die Highlights; lädt beim ersten Mal ca. 7 MB, die Fotos verlassen dabei nicht die Website)</small></label>';
    }

    /** Score, faces and hints of a picture, as small chips. */
    private static function rating(object $picture, bool $chosen): string
    {
        $parts = [];
        if ($chosen) {
            $parts[] = Components::chip('★ Highlight', 'accent');
        }
        $parts[] = (int)$picture->score >= 0 ? Components::chip((int)$picture->score . ' Punkte', (int)$picture->score >= 70 ? 'ok' : '') : Components::chip('nicht bewertet');
        $faces = (int)$picture->faces;
        $parts[] = '<small>' . match (true) {
            $faces === -1 => 'Gesichter offen',
            $faces === -2 => 'Gesichter: Fehler',
            $faces === 1 => '1 Gesicht',
            default => $faces . ' Gesichter',
        } . '</small>';
        foreach (Quality::flags($picture) as $flag) {
            $parts[] = Components::chip($flag, 'warn');
        }
        return '<span class="galerie-rating">' . implode(' ', $parts) . '</span>';
    }

    /**
     * Counts faces in the browser for pictures without a count (galerie-admin.js).
     * Starts by itself on an album page with open pictures.
     */
    private function ratingBox(int $album = 0): string
    {
        $open = Albums::unratedCount($album);
        $failed = Albums::failedCount($album);
        $retry = $failed === 0 ? '' : Html::formOpen($this->action())
            . '<input type="hidden" name="rate_album" value="' . $album . '">'
            . '<span>' . ($failed === 1 ? 'Bei 1 Bild' : 'Bei ' . $failed . ' Bildern') . ' schlug die Erkennung fehl.</span> '
            . '<button type="submit" name="rate_retry" value="1" class="btn btn-secondary btn-sm">Erneut versuchen</button>'
            . Html::formClose();

        return '<div class="galerie-rate" data-galerie-rate'
            . ' data-list="' . Html::e(Registry::adminEndpointUrl('galerie', 'offen') . ($album > 0 ? '?album=' . $album : '')) . '"'
            . ' data-rate="' . Html::e(Registry::adminEndpointUrl('galerie', 'bewertung')) . '"'
            . ' data-token="' . Html::e(Csrf::token()) . '"'
            . self::detectorAttributes()
            . ' data-open="' . $open . '">'
            . '<span data-rate-status>' . ($open === 0 ? 'Alle Bilder sind bewertet.' : $open . ' Bilder noch ohne Bewertung.') . '</span> '
            . ($open > 0 ? '<button type="button" class="btn btn-secondary btn-sm" data-rate-start>Jetzt bewerten</button>' : '')
            . $retry
            . '<small class="field-hint">Gesichter werden in diesem Browser gezählt; kein Bild verlässt dabei die Website. Das Modell (ca. 7 MB) lädt beim ersten Mal.</small>'
            . '</div>';
    }

    /** Failed face counts back into the queue, then on to "Jetzt bewerten". */
    private function retryRating(): never
    {
        $album = max(0, Request::int('rate_album'));
        if ($this->checkToken()) {
            $count = Albums::retryFailed($album);
            Flash::success($count === 1 ? '1 Bild wird erneut bewertet.' : $count . ' Bilder werden erneut bewertet.');
        }
        $this->redirect($album > 0 ? ['edit' => $album] : ['tab' => 'highlights']);
    }

    /**
     * Highlight settings sent with a form (select highlight[<id>]).
     *
     * @param array<int, object> $pictures Only these may change
     */
    private function storeHighlightChoices(array $pictures): void
    {
        $values = $_POST['highlight'] ?? [];
        if (!is_array($values)) {
            return;
        }
        foreach ($values as $pid => $value) {
            $pid = (int)$pid;
            $value = (int)$value;
            if (isset($pictures[$pid], self::HIGHLIGHT[$value]) && (int)$pictures[$pid]->highlight !== $value) {
                Db::update(Albums::PICTURE, $pid, ['highlight' => $value]);
            }
        }
        Highlights::forget();
    }

    private function saveHighlights(): never
    {
        if ($this->checkToken()) {
            $ids = array_map('intval', array_keys((array)($_POST['highlight'] ?? [])));
            $pictures = [];
            foreach ($ids as $pid) {
                $picture = Albums::picture($pid);
                if ($picture !== null) {
                    $pictures[$pid] = $picture;
                }
            }
            $this->storeHighlightChoices($pictures);
            Flash::success('Highlights gespeichert.');
        }
        $this->redirect(['tab' => 'highlights', 'jahr' => Request::string('jahr'), 'merkmal' => Request::string('merkmal'), 'min' => Request::string('min')]);
    }

    private function highlightsPage(): string
    {
        $years = [];
        foreach (Albums::all(true) as $album) {
            $year = substr((string)$album->date, 0, 4);
            if ($year !== '' && (int)$album->pictures > 0) {
                $years[$year] = $year;
            }
        }
        $year = Request::string('jahr');
        $year = isset($years[$year]) ? $year : (string)(array_key_first($years) ?? '');
        $feature = Request::string('merkmal');
        $feature = isset(self::FEATURES[$feature]) ? $feature : '';
        $minimum = max(0, min(100, Request::queryInt('min')));

        $html = Components::pageHeader('Galerie', 'Je Jahr die besten Bilder, verteilt über die Termine: höchstens so viele je Tag, wie für '
            . Highlights::perYear() . ' Plätze nötig sind; fast gleiche Bilder nur einmal. „Highlight: immer“ setzt ein Bild fest hinein, „nie“ schließt es aus. '
            . 'Auf der Website: über den Alben jedes Jahres, #galerie_highlights# zeigt das neueste Jahr, #galerie_highlights_2025# ein bestimmtes.')
            . $this->assets()
            . $this->tabs('highlights')
            . $this->ratingBox();

        if ($years === []) {
            return $html . Components::emptyState('Noch keine Bilder', 'Highlights entstehen aus den Alben mit Datum.');
        }

        $html .= '<form class="galerie-admin-filter" method="get" action="' . Html::e($this->url()) . '">'
            . Html::hidden('tab', 'highlights')
            . Html::select('jahr', $years, $year, ['aria-label' => 'Jahr'])
            . Html::select('merkmal', ['' => 'Alle Bilder des Jahres'] + array_map(static fn(array $f): string => $f[0], self::FEATURES), $feature, ['aria-label' => 'Merkmal'])
            . '<label class="galerie-admin-min">ab ' . Html::input('min', $minimum > 0 ? $minimum : '', ['type' => 'number', 'min' => 0, 'max' => 100, 'aria-label' => 'Mindestpunkte']) . ' Punkten</label>'
            . '<button type="submit" class="btn btn-secondary">Filtern</button></form>';

        $chosen = Highlights::forYear($year, true);
        $chosenIds = [];
        foreach ($chosen as $picture) {
            $chosenIds[(int)$picture->id] = true;
        }

        if ($feature === 'auswahl') {
            $pictures = array_values(array_filter(
                array_map(static fn(object $p): ?object => Albums::picture((int)$p->id), $chosen),
                static fn(?object $p): bool => $p !== null && (int)$p->score >= $minimum
            ));
        } else {
            $where = ["substr(a.date, 1, 4) = :year", "p.file != ''"];
            if ($feature !== '') {
                $where[] = self::FEATURES[$feature][1];
            }
            if ($minimum > 0) {
                $where[] = 'p.score >= ' . $minimum;
            }
            $pictures = Db::select(
                'SELECT p.* FROM ' . Db::table(Albums::PICTURE) . ' p JOIN ' . Db::table(Albums::ALBUM) . ' a ON a.id = p.album'
                . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY p.score DESC, p.id LIMIT 120',
                ['year' => $year]
            );
        }

        $albums = [];
        foreach (Albums::all(true) as $album) {
            $albums[(int)$album->id] = $album;
        }

        $html .= '<p>' . count($chosen) . ' Highlights ' . Html::e($year)
            . ($chosen === [] ? ' (zu wenige Bilder oder Highlights abgeschaltet)' : '')
            . '. ' . (count($pictures) >= 120 ? 'Die besten 120 Treffer:' : count($pictures) . ' Treffer:') . '</p>';
        if ($pictures === []) {
            return $html . Components::emptyState('Keine Bilder', 'Kein Bild passt zum Filter.');
        }

        $grid = '';
        foreach ($pictures as $picture) {
            $pid = (int)$picture->id;
            $album = $albums[(int)$picture->album] ?? null;
            $grid .= '<figure class="galerie-admin-item">'
                . '<a href="' . Html::e(View::imageUrl($picture, false)) . '" target="_blank" rel="noopener" style="background-color:' . Html::e((string)$picture->color) . '">'
                . '<img src="' . Html::e(View::imageUrl($picture, true)) . '" alt="" loading="lazy" width="' . (int)$picture->thumb_width . '" height="' . (int)$picture->thumb_height . '"></a>'
                . '<figcaption>'
                . ($album === null ? '' : '<a class="galerie-admin-album" href="' . Html::e($this->url(['edit' => (int)$album->id])) . '">'
                    . Html::e((string)$album->title . ' · ' . Albums::germanDate((string)$album->date)) . '</a>')
                . self::rating($picture, isset($chosenIds[$pid]))
                . Html::select('highlight[' . $pid . ']', self::HIGHLIGHT, (int)$picture->highlight, ['aria-label' => 'Highlight'])
                . '</figcaption></figure>';
        }

        return $html
            . Html::formOpen($this->action(), ['tab' => 'highlights'])
            . Html::hidden('jahr', $year) . Html::hidden('merkmal', $feature) . Html::hidden('min', $minimum > 0 ? $minimum : '')
            . '<div class="form-card"><div class="form-section"><div class="galerie-admin-grid">' . $grid . '</div></div>'
            . '<div class="form-actions"><input type="submit" name="highlights_save" value="Speichern"></div></div>'
            . Html::formClose();
    }

    /** Stylesheet and scripts of the backend pages. */
    private function assets(): string
    {
        $manifest = Registry::find('galerie');
        if ($manifest === null) {
            return '';
        }
        return '<link rel="stylesheet" href="' . Registry::assetUrl($manifest, 'galerie-admin.css') . '">'
            . '<script defer src="' . Registry::assetUrl($manifest, 'qrcode.js') . '"></script>'
            . '<script defer src="' . Registry::assetUrl($manifest, 'galerie-admin.js') . '"></script>';
    }

    /**
     * Rough guide for the size limit, measured with photos of a choir
     * website (width x height in pixels after shrinking).
     */
    private static function sizeTable(): string
    {
        $rows = [
            [30, '670 × 320', '530 × 400', '800 × 600', '31.000'],
            [50, '940 × 450', '680 × 510', '800 × 600', '19.500'],
            [75, '1230 × 590', '800 × 600', '800 × 600', '13.400'],
            [100, '1670 × 810', '800 × 600', '800 × 600', '10.100'],
            [150, '2120 × 1020', '800 × 600', '800 × 600', '6.800'],
        ];
        $current = Albums::maxKilobytes();
        $html = '<table class="galerie-size-table"><thead><tr><th>Grenze</th><th>Handyfoto</th><th>Gruppenfoto 800 × 600</th>'
            . '<th>Altes Galeriebild</th><th>Bilder je GB</th></tr></thead><tbody>';
        foreach ($rows as [$kb, $phone, $group, $old, $perGb]) {
            $html .= '<tr' . ($kb === $current ? ' class="is-current"' : '') . '><td>' . $kb . ' KB</td><td>' . $phone . '</td><td>'
                . $group . '</td><td>' . $old . '</td><td>' . $perGb . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    public static function size(int $bytes): string
    {
        if ($bytes >= 1024 * 1024 * 1024) {
            return number_format($bytes / 1024 / 1024 / 1024, 2, ',', '.') . ' GB';
        }
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / 1024 / 1024, 1, ',', '.') . ' MB';
        }
        return number_format($bytes / 1024, 0, ',', '.') . ' KB';
    }
}
