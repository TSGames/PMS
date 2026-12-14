<?php

namespace Pms\Modules\Termine;

use Pms\Backend\Controller\Controller;
use Pms\Backend\View\Components;
use Pms\Backend\View\Form;
use Pms\Data\Db;
use Pms\Support\Csrf;
use Pms\Support\Errors;
use Pms\Support\Flash;
use Pms\Support\Html;
use Pms\Support\Listing;
use Pms\Support\Request;

/**
 * Backend area of the schedule module: entries, groups, places, import.
 *
 * Follows the pattern of every backend controller (process input, ask
 * before deleting, render); see src/backend/README.md.
 */
final class Backend extends Controller
{
    /** Group filter value: entries without a (still existing) group. */
    private const NO_GROUP = -1;

    /** Filter "missing": key => label; conditions in missingCondition(). */
    private const MISSING = [
        'gruppe' => 'Ohne Gruppe',
        'ort' => 'Ohne Ort',
        'uhrzeit' => 'Ohne Uhrzeit',
        'titel' => 'Veranstaltung ohne Titel',
    ];

    private const TABS = ['events' => 'Termine', 'groups' => 'Gruppen', 'places' => 'Orte', 'xlsx' => 'XLSX-Import', 'push' => 'Erinnerungen', 'import' => 'Altdaten übernehmen'];

    /** Session key holding the sheets of the uploaded file between the wizard steps. */
    private const XLSX_SESSION = 'mod_termine_xlsx';

    private const XLSX_MAX_BYTES = 5 * 1024 * 1024;

    #[\Override]
    public function action(): string
    {
        return 'mod_termine';
    }

    #[\Override]
    public function handle(): string
    {
        if (Request::submitted('series_edit')) {
            // Back from the series confirmation into the form, values kept
            return $this->eventForm($this->eventInput()[2]);
        }
        if (Request::submitted('event')) {
            $page = $this->saveEvent();
            if ($page !== null) {
                return $page;
            }
        }
        if (Request::submitted('series_create')) {
            $page = $this->createSeries();
            if ($page !== null) {
                return $page;
            }
        }
        if (Request::submitted('events_delete')) {
            $page = $this->confirmEventsDelete();
            if ($page !== null) {
                return $page;
            }
        }
        if (Request::submitted('group')) {
            $entered = $this->saveGroup();
            if ($entered !== null) {
                return $this->groupForm($entered);
            }
        }
        if (Request::submitted('place')) {
            $entered = $this->savePlace();
            if ($entered !== null) {
                return $this->placeForm($entered);
            }
        }
        if (Request::submitted('legacy_import')) {
            $this->runImport();
        }
        if (Request::submitted('push_settings') && $this->checkToken()) {
            Reminders::setEnabled(Request::checkbox('push_enabled') === 1);
            Flash::success(Request::checkbox('push_enabled') === 1 ? 'Erinnerungen sind eingeschaltet.' : 'Erinnerungen sind ausgeschaltet.');
            $this->redirect(['tab' => 'push']);
        }
        if (Request::submitted('push_message')) {
            $page = $this->sendPushMessage();
            if ($page !== null) {
                return $page;
            }
        }
        if (Request::submitted('places_split')) {
            $this->splitPlaceTimes();
        }
        if (Request::submitted('place_replace')) {
            $entered = $this->replacePlace();
            if ($entered !== null) {
                return $this->replaceForm($entered);
            }
        }
        if (Request::submitted('place_adopt')) {
            $this->adoptPlace();
        }
        if (Request::submitted('xlsx_upload')) {
            $this->uploadXlsx();
        }
        if (Request::submitted('xlsx_cancel') && $this->checkToken()) {
            unset($_SESSION[self::XLSX_SESSION]);
            $this->redirect(['tab' => 'xlsx']);
        }
        if (Request::submitted('xlsx_preview') && isset($_SESSION[self::XLSX_SESSION])) {
            return $this->xlsxPreview();
        }
        if (Request::submitted('xlsx_import') && isset($_SESSION[self::XLSX_SESSION])) {
            $this->importXlsx();
        }
        if (Request::submitted('confirm_delete') && $this->checkToken()) {
            $this->delete(Request::string('delete_kind'), Request::int('delete_id'));
        }

        $duplicate = Request::queryInt('duplicate');
        if ($duplicate > 0) {
            $this->duplicate($duplicate);
        }

        // Confirmation pages
        if (Request::string('delete_push') === 'all' && Reminders::statistics()['devices'] > 0) {
            return $this->confirm('push_all', 0, 'Alle Erinnerungs-Abos löschen (' . Reminders::statistics()['devices'] . ' Geräte)',
                'Die Geräte bekommen keine Erinnerungen mehr, bis sie diese im Menü der Website erneut einschalten.');
        }
        if (($id = Request::queryInt('delete')) > 0 && ($event = Events::find($id)) !== null) {
            return $this->confirm('event', $id, 'Termin löschen: ' . $this->describe($event));
        }
        if (($id = Request::queryInt('delete_group')) > 0 && ($group = Events::group($id)) !== null) {
            return $this->confirm('group', $id, 'Gruppe löschen: ' . $group->name,
                'Die Termine bleiben erhalten, gehören dann aber nicht mehr zu dieser Gruppe. Ihre Platzhalter erscheinen als Text.');
        }
        if (($id = Request::queryInt('delete_place')) > 0 && ($place = $this->findPlace($id)) !== null) {
            return $this->confirm('place', $id, 'Ort löschen: ' . $place->name, 'Termine an diesem Ort behalten ihn; er verliert nur seine Farbe.');
        }

        // Forms
        if (Request::queryInt('edit') > 0 || Request::string('new') !== '') {
            return $this->eventForm(Events::find(Request::queryInt('edit')));
        }
        if (Request::queryInt('edit_group') > 0 || Request::string('new_group') !== '') {
            return $this->groupForm(Events::group(Request::queryInt('edit_group')));
        }
        if (Request::string('replace') !== '') {
            return $this->replaceForm(Request::string('replace'));
        }
        if (Request::queryInt('edit_place') > 0 || Request::string('new_place') !== '') {
            return $this->placeForm($this->findPlace(Request::queryInt('edit_place')));
        }

        return match (Request::string('tab')) {
            'groups' => $this->groupsOverview(),
            'places' => $this->placesOverview(),
            'import' => $this->importOverview(),
            'push' => $this->remindersOverview(),
            'xlsx' => isset($_SESSION[self::XLSX_SESSION]) ? $this->xlsxMappingForm() : $this->xlsxUploadForm(),
            default => $this->eventsOverview(),
        };
    }

    // -----------------------------------------------------------------
    // Entries
    // -----------------------------------------------------------------

    /**
     * The entered entry, checked; problems go to Errors.
     *
     * @return array{0: array{typ: string, datum: string, uhrzeit: string, ort: string, titel: string}, 1: list<int>, 2: object}
     *         stored values, group ids, entered values for the form
     */
    private function eventInput(): array
    {
        $id = Request::int('id');
        $type = Request::string('typ');
        $date = Request::string('datum');
        $time = Request::string('uhrzeit');
        $groups = array_values(array_filter(Request::intList('groups'), static fn(int $g): bool => Events::group($g) !== null));

        $data = [
            'typ' => isset(Events::TYPES[$type]) ? $type : 'probe',
            'datum' => Events::isoDate($date),
            'uhrzeit' => Events::time($time),
            'ort' => Request::string('ort'),
            // Only events carry a title
            'titel' => $type === 'veranstaltung' ? Request::string('titel') : '',
        ];
        $entered = (object)(['id' => $id, 'datum' => $date, 'uhrzeit' => $time, 'groups' => $groups,
            'wiederholung' => Request::string('wiederholung'), 'alle' => Request::int('alle', 1), 'bis' => Request::string('bis')] + $data);

        if (!isset(Events::TYPES[$type])) {
            Errors::add('typ', 'Bitte wählen Sie Probe oder Veranstaltung.');
        }
        if ($data['datum'] === '') {
            Errors::add('datum', 'Bitte geben Sie ein gültiges Datum an.');
        }
        // The time may stay empty: the former plans did not have one for rehearsals
        if ($time !== '' && $data['uhrzeit'] === '') {
            Errors::add('uhrzeit', 'Bitte geben Sie die Uhrzeit als Stunde und Minute an.');
        }
        if ($data['ort'] === '' && $data['typ'] === 'probe') {
            Errors::add('ort', 'Bitte geben Sie den Ort der Probe an.');
        } elseif (mb_strlen($data['ort']) > 120) {
            Errors::add('ort', 'Der Ort darf höchstens 120 Zeichen lang sein.');
        }
        if ($data['typ'] === 'veranstaltung' && $data['titel'] === '') {
            Errors::add('titel', 'Eine Veranstaltung braucht einen Titel.');
        } elseif (mb_strlen($data['titel']) > 200) {
            Errors::add('titel', 'Der Titel darf höchstens 200 Zeichen lang sein.');
        }

        return [$data, $groups, $entered];
    }

    /**
     * The dates of the requested series, or null without repetition. A
     * problem goes to Errors (field "bis").
     *
     * @param array{datum: string} $data
     * @return list<string>|null
     */
    private function seriesDates(array $data, object $entered): ?array
    {
        if ((int)$entered->id > 0 || (string)$entered->wiederholung === '' || $data['datum'] === '') {
            return null;
        }
        $dates = Series::dates($data['datum'], (string)$entered->bis, (int)$entered->alle, (string)$entered->wiederholung);
        if (is_string($dates)) {
            Errors::add('bis', $dates);
            return null;
        }
        return $dates;
    }

    /** @return string|null The page to show if nothing was saved */
    private function saveEvent(): ?string
    {
        if (!$this->checkToken()) {
            return null;
        }

        [$data, $groups, $entered] = $this->eventInput();
        $id = (int)$entered->id;
        $dates = $this->seriesDates($data, $entered);
        if (Errors::has()) {
            return $this->eventForm($entered);
        }
        if ($dates !== null) {
            return $this->seriesConfirmation($data, $entered, $dates);
        }

        if ($id > 0) {
            $saved = Db::update(Events::TABLE, $id, $data);
        } else {
            $id = self::insertEvent($data);
            $saved = $id > 0;
        }
        if (!$saved) {
            Flash::error('Der Termin konnte nicht gespeichert werden.');
            return $this->eventForm($entered);
        }

        Events::setGroups($id, $groups);
        Flash::success('Termin gespeichert.');
        $this->redirect();
    }

    /** @param array{typ: string, datum: string, uhrzeit: string, ort: string, titel: string} $data */
    private static function insertEvent(array $data): int
    {
        // Columns of version 1.0, see schema.sql
        return Db::insert(Events::TABLE, $data + ['chor' => 0, 'bergfreunde' => 0]);
    }

    /**
     * Every date of a series before anything is stored: ticked unless the
     * same entry already exists.
     *
     * @param array{typ: string, datum: string, uhrzeit: string, ort: string, titel: string} $data
     * @param list<string> $dates
     * @param list<string>|null $chosen Ticked dates (after a failed submit)
     */
    private function seriesConfirmation(array $data, object $entered, array $dates, ?array $chosen = null): string
    {
        $status = Series::check($dates, $data['typ'], $data['ort'], $data['titel']);
        $what = $data['typ'] === 'veranstaltung' ? $data['titel'] : $data['ort'];

        $rows = [];
        $new = 0;
        foreach ($dates as $date) {
            $exists = $status[$date]['exists'] ?? false;
            $ticked = $chosen !== null ? in_array($date, $chosen, true) : !$exists;
            $new += $exists ? 0 : 1;
            $rows[] = [
                '<input type="checkbox" name="dates[]" value="' . Html::e($date) . '"' . ($ticked ? ' checked' : '') . ' aria-label="Anlegen">',
                Html::e(Events::longDate($date)),
                $data['uhrzeit'] === '' ? '' : Html::e($data['uhrzeit']) . ' Uhr',
                Html::e($what),
                $exists ? Components::chip('Schon vorhanden', 'warn')
                    : (($status[$date]['note'] ?? '') !== '' ? Components::chip('Ähnlich', 'accent') . ' ' . Html::e($status[$date]['note']) : Components::chip('Neu', 'ok')),
            ];
        }

        $hidden = Html::hidden('id', 0)
            . Html::hidden('typ', $data['typ'])
            . Html::hidden('datum', $data['datum'])
            . Html::hidden('uhrzeit', (string)$entered->uhrzeit)
            . Html::hidden('ort', $data['ort'])
            . Html::hidden('titel', $data['titel'])
            . Html::hidden('wiederholung', (string)$entered->wiederholung)
            . Html::hidden('alle', (int)$entered->alle)
            . Html::hidden('bis', (string)$entered->bis);
        foreach ((array)$entered->groups as $group) {
            $hidden .= Html::hidden('groups[]', (int)$group);
        }
        $groupNames = array_map(static fn(int $g): string => (string)(Events::group($g)->name ?? ''), array_map('intval', (array)$entered->groups));

        return Components::pageHeader(
            'Wiederholung prüfen',
            Series::describe((int)$entered->alle, (string)$entered->wiederholung, $data['datum'])
            . ' bis ' . Events::longDate((string)$entered->bis) . ': ' . count($dates) . ' Termine, davon ' . $new . ' neu.'
            . ($groupNames === [] ? ' Ohne Gruppe.' : ' Gruppen: ' . implode(', ', $groupNames) . '.')
            . ' Angelegt wird nur, was angehakt ist; danach ist jeder Termin ein eigener Eintrag.'
        )
            . Html::formOpen($this->action())
            . $hidden
            . $this->bulkButtons('dates[]')
            . Components::table(
                [
                    ['label' => 'Anlegen'],
                    ['label' => 'Datum', 'class' => 'cell-title'],
                    ['label' => 'Uhrzeit'],
                    ['label' => $data['typ'] === 'veranstaltung' ? 'Titel' : 'Ort'],
                    ['label' => 'Stand'],
                ],
                $rows,
                $this->action()
            )
            . '<div class="form-actions"><input type="submit" name="series_create" value="Angehakte Termine anlegen">'
            . '<input type="submit" name="series_edit" value="Ändern" class="btn btn-secondary">'
            . Html::button('Abbrechen', $this->url(), 'btn btn-secondary') . '</div>'
            . Html::formClose();
    }

    /** Stores the ticked dates of a confirmed series. */
    private function createSeries(): ?string
    {
        if (!$this->checkToken()) {
            return null;
        }
        [$data, $groups, $entered] = $this->eventInput();
        $dates = $this->seriesDates($data, $entered);
        if (Errors::has() || $dates === null) {
            return $this->eventForm($entered);
        }

        // Only dates of this very series, whatever else was sent
        $sent = array_filter((array)($_POST['dates'] ?? []), 'is_string');
        $chosen = array_values(array_intersect($dates, $sent));
        if ($chosen === []) {
            Flash::error('Bitte mindestens einen Termin anhaken.');
            return $this->seriesConfirmation($data, $entered, $dates, []);
        }

        $count = 0;
        foreach ($chosen as $date) {
            $id = self::insertEvent(['datum' => $date] + $data);
            if ($id > 0) {
                Events::setGroups($id, $groups);
                $count++;
            }
        }
        $count === count($chosen)
            ? Flash::success($count === 1 ? '1 Termin angelegt.' : $count . ' Termine angelegt.')
            : Flash::error($count . ' von ' . count($chosen) . ' Terminen angelegt; die übrigen ließen sich nicht speichern.');
        $this->redirect();
    }

    /** Asks before deleting the entries ticked in the list. */
    private function confirmEventsDelete(): ?string
    {
        if (!$this->checkToken()) {
            return null;
        }
        $events = array_values(array_filter(array_map([Events::class, 'find'], Request::intList('select'))));
        if ($events === []) {
            Flash::error('Bitte markieren Sie zuerst die Termine, die gelöscht werden sollen.');
            $this->redirect();
        }

        $list = '';
        $hidden = '';
        foreach ($events as $event) {
            $hidden .= Html::hidden('delete_ids[]', (int)$event->id);
            $list .= '<li>' . Html::e($this->describe($event)) . '</li>';
        }

        return Components::pageHeader('Löschen bestätigen')
            . Html::formOpen($this->action())
            . Html::hidden('delete_kind', 'events')
            . Html::hidden('delete_id', 0)
            . $hidden
            . '<div class="form-card"><div class="form-section"><p>'
            . (count($events) === 1 ? 'Diesen Termin löschen?' : 'Diese ' . count($events) . ' Termine löschen?')
            . '</p><ul class="termine-delete-list">' . $list . '</ul></div><div class="form-actions">'
            . '<input type="submit" name="confirm_delete" class="danger" value="Löschen">'
            . Html::button('Abbrechen', $this->url(), 'btn btn-secondary')
            . '</div></div>'
            . Html::formClose();
    }

    /** "Alle" / "Keine" for a column of checkboxes, with a count. */
    private function bulkButtons(string $name): string
    {
        return '<div class="termine-bulk" data-bulk="' . Html::e($name) . '">'
            . '<button type="button" class="btn btn-secondary btn-sm" data-bulk-value="1">Alle</button> '
            . '<button type="button" class="btn btn-secondary btn-sm" data-bulk-value="0">Keine</button> '
            . '<span class="field-hint" data-bulk-count></span></div>'
            . '<script>(function () {'
            . 'var bar = document.currentScript.previousElementSibling, form = bar.closest("form"), name = bar.getAttribute("data-bulk");'
            . 'var boxes = function () { return form.querySelectorAll("input[type=checkbox][name=\\"" + name + "\\"]"); };'
            . 'var count = function () { var n = 0; boxes().forEach(function (b) { n += b.checked ? 1 : 0; }); bar.querySelector("[data-bulk-count]").textContent = n + " angehakt"; };'
            . 'bar.addEventListener("click", function (e) { var b = e.target.closest("[data-bulk-value]"); if (!b) { return; } boxes().forEach(function (c) { c.checked = b.getAttribute("data-bulk-value") === "1"; }); count(); });'
            . 'form.addEventListener("change", count);'
            // The table comes after this script: count once the page is there
            . 'if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", count); } else { count(); }'
            . '})();</script>';
    }

    /** Copies an entry to the same weekday of the following week. */
    private function duplicate(int $id): never
    {
        $event = Events::find($id);
        if ($event === null || !Csrf::check()) {
            Flash::error('Der Termin konnte nicht dupliziert werden.');
            $this->redirect();
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$event->datum, Events::timezone());
        $data = (array)$event;
        unset($data['id']);
        $data['datum'] = $date === false ? (string)$event->datum : $date->modify('+7 days')->format('Y-m-d');

        $newId = Db::insert(Events::TABLE, $data);
        if ($newId > 0) {
            Events::setGroups($newId, Events::groupIdsOf($id));
            Flash::success('Termin dupliziert auf ' . Events::longDate($data['datum']) . '.');
        } else {
            Flash::error('Der Termin konnte nicht dupliziert werden.');
        }
        $this->redirect();
    }

    private function describe(object $event): string
    {
        return Events::TYPES[(string)$event->typ] . ' am ' . Events::longDate((string)$event->datum)
            . ((string)$event->titel === '' ? '' : ' (' . $event->titel . ')');
    }

    private function eventForm(?object $event): string
    {
        $isEdit = $event !== null && (int)$event->id > 0;
        $type = $event !== null && isset(Events::TYPES[(string)$event->typ]) ? (string)$event->typ : 'probe';
        $groups = Events::groups();

        // New entries belong to every group if there is only one
        $selected = match (true) {
            $event !== null && isset($event->groups) => $event->groups,
            $isEdit => Events::groupIdsOf((int)$event->id),
            count($groups) === 1 => [(int)$groups[0]->id],
            default => [],
        };

        $places = '<datalist id="orte">';
        foreach (Events::places() as $place) {
            $places .= '<option value="' . Html::e($place) . '">';
        }
        $places .= '</datalist>';

        $fields = Form::field(
            'Typ',
            Html::select('typ', Events::TYPES, $type, ['id' => 'typ', 'x-model' => 'typ']),
            ['name' => 'typ']
        )
            . Form::field('Datum', Html::input('datum', $event !== null ? (string)$event->datum : '', ['id' => 'datum', 'type' => 'date']), ['name' => 'datum', 'required' => true])
            . Form::field('Uhrzeit', Html::input('uhrzeit', $event !== null ? (string)$event->uhrzeit : '', ['id' => 'uhrzeit', 'type' => 'time']), [
                'name' => 'uhrzeit',
                'hint' => 'Darf leer bleiben; Proben zeigen dann die Uhrzeit der Singstunden ihrer Gruppe.',
            ])
            . Form::field('Ort', Html::input('ort', $event !== null ? (string)$event->ort : '', ['id' => 'ort', 'list' => 'orte', 'maxlength' => 120, 'autocomplete' => 'off']) . $places, [
                'name' => 'ort',
                'hint' => 'Aus der Liste wählen oder frei eintragen. Bei Veranstaltungen optional, wenn der Ort schon im Titel steht.',
            ])
            // Shown for events only; the server drops the title of a rehearsal
            . '<div x-show="typ === \'veranstaltung\'">'
            . Form::field('Titel', Html::input('titel', $event !== null ? (string)$event->titel : '', ['id' => 'titel', 'maxlength' => 200]), ['name' => 'titel', 'required' => true])
            . '</div>';

        // A series only for new entries; each date becomes an entry of its own
        if (!$isEdit) {
            $repeat = $event !== null ? (string)($event->wiederholung ?? '') : '';
            $repeat = isset(Series::UNITS[$repeat]) ? $repeat : '';
            $fields .= Form::field('Wiederholen', Html::select('wiederholung', ['' => 'Nicht wiederholen'] + Series::UNITS, $repeat, ['id' => 'wiederholung', 'x-model' => 'wdh']), [
                'name' => 'wiederholung',
                'hint' => 'Legt jeden Termin einzeln an; vorher werden alle zur Prüfung angezeigt.',
            ])
                . '<div x-show="wdh !== \'\'"' . ($repeat === '' ? ' style="display: none"' : '') . '>'
                . Form::field('Alle', Html::input('alle', $event !== null ? (int)($event->alle ?? 1) : 1, ['id' => 'alle', 'type' => 'number', 'min' => 1, 'max' => 52]), [
                    'name' => 'alle',
                    'hint' => '1 = jede Woche (bzw. jeden Tag, jeden Monat), 2 = jede zweite usw.',
                ])
                . Form::field('Bis einschließlich', Html::input('bis', $event !== null ? (string)($event->bis ?? '') : '', ['id' => 'bis', 'type' => 'date']), [
                    'name' => 'bis',
                    'hint' => 'Höchstens ' . Series::MAX_DATES . ' Termine und ' . Series::MAX_YEARS . ' Jahre.',
                ])
                . '</div>';
        }

        if ($groups === []) {
            $fields .= Form::wide('<div class="notice notice-warn">Es sind noch keine Gruppen angelegt. '
                . '<a href="' . Html::e($this->url(['tab' => 'groups'])) . '">Gruppen anlegen</a></div>');
        }
        foreach ($groups as $group) {
            $fields .= Form::check(
                '<input type="checkbox" name="groups[]" value="' . (int)$group->id . '"'
                . (in_array((int)$group->id, $selected, true) ? ' checked' : '') . '>',
                (string)$group->name
            );
        }

        return Components::pageHeader($isEdit ? 'Termin bearbeiten' : 'Termin anlegen')
            . '<div x-data="{ typ: \'' . $type . '\', wdh: \'' . (isset(Series::UNITS[(string)($event->wiederholung ?? '')]) ? (string)$event->wiederholung : '') . '\' }">'
            . Html::formOpen($this->action())
            . Html::hidden('id', $event !== null ? (int)$event->id : 0)
            . Form::card(Form::section('', $fields), Form::actions('event', 'Speichern', $this->url()))
            . Html::formClose()
            . '</div>';
    }

    private function eventsOverview(): string
    {
        $when = Request::string('when');
        $when = in_array($when, ['past', 'all'], true) ? $when : 'upcoming';
        $type = Request::string('typ');
        $type = isset(Events::TYPES[$type]) ? $type : '';
        $groupId = Request::queryInt('gruppe');
        $groupId = $groupId === self::NO_GROUP || Events::group($groupId) !== null ? $groupId : 0;
        $missing = Request::string('fehlt');
        $missing = isset(self::MISSING[$missing]) ? $missing : '';

        $groupOptions = [0 => 'Alle Gruppen'];
        foreach (Events::groups() as $group) {
            $groupOptions[(int)$group->id] = (string)$group->name;
        }
        $groupOptions[self::NO_GROUP] = '– ohne Gruppe –';

        $list = Listing::from(Events::TABLE)
            ->searchIn(['ort', 'titel'])
            ->sortableBy(['datum' => 'datum', 'typ' => 'typ', 'ort' => 'ort'])
            ->orderedBy($when === 'past' ? 'datum DESC, uhrzeit DESC' : 'datum, uhrzeit')
            ->keep('when', $when === 'upcoming' ? '' : $when)
            ->keep('typ', $type)
            ->keep('gruppe', $groupId !== 0 ? (string)$groupId : '')
            ->keep('fehlt', $missing);
        if ($when !== 'all') {
            $list->where('datum ' . ($when === 'past' ? '<' : '>=') . ' :today', ['today' => Events::today()]);
        }
        if ($type !== '') {
            $list->where('typ = :typ', ['typ' => $type]);
        }
        if ($groupId > 0) {
            $list->where('id IN (SELECT event FROM ' . Db::table(Events::LINK) . ' WHERE grp = :grp)', ['grp' => $groupId]);
        } elseif ($groupId === self::NO_GROUP) {
            $list->where(self::missingCondition('gruppe'));
        }
        if ($missing !== '') {
            $list->where(self::missingCondition($missing));
        }
        $list->load();

        $groupsOf = Events::groupsOf($list->rows);
        $rows = [];
        foreach ($list->rows as $event) {
            $id = (int)$event->id;
            $rows[] = [
                '<input type="checkbox" name="select[]" value="' . $id . '" aria-label="Markieren">',
                Components::chip(Events::TYPES[(string)$event->typ] ?? '', (string)$event->typ === 'veranstaltung' ? 'accent' : ''),
                Html::e(Events::longDate((string)$event->datum)),
                (string)$event->uhrzeit === '' ? '' : Html::e((string)$event->uhrzeit) . ' Uhr',
                Html::e((string)$event->ort),
                Html::e((string)$event->titel),
                Html::e(implode(', ', array_map(static fn(object $g): string => (string)$g->name, $groupsOf[$id] ?? []))),
                $this->rowActions($id, [
                    Components::action('copy', $this->url(['duplicate' => $id] + Csrf::queryParam()), 'Duplizieren (+7 Tage)'),
                ]),
            ];
        }

        return Components::pageHeader(
            'Termine',
            'Auf der Website: #termine# zeigt alles; einzeln gibt es #termine_naechste#, #termine_liste# und #termine_kalender#. Die Platzhalter je Gruppe stehen unter „Gruppen“.',
            Components::primary('Neuer Termin', $this->url(['new' => 'yes']))
        )
            . $this->tabs('events')
            . Components::toolbar($this->action(), $list, [
                ['name' => 'when', 'label' => 'Zeitraum', 'options' => ['upcoming' => 'Kommende', 'past' => 'Vergangene', 'all' => 'Alle'], 'value' => $when],
                ['name' => 'typ', 'label' => 'Typ', 'options' => ['' => 'Proben und Veranstaltungen'] + Events::TYPES, 'value' => $type],
                ['name' => 'gruppe', 'label' => 'Gruppe', 'options' => $groupOptions, 'value' => $groupId],
                ['name' => 'fehlt', 'label' => 'Fehlende Angabe', 'options' => ['' => 'Alle Angaben'] + self::MISSING, 'value' => $missing],
            ], 'Ort oder Titel suchen')
            . Html::formOpen($this->action())
            . ($rows === [] ? '' : $this->bulkButtons('select[]'))
            . Components::table(
                [
                    ['label' => 'Auswahl'],
                    ['key' => 'typ', 'label' => 'Typ'],
                    ['key' => 'datum', 'label' => 'Datum', 'class' => 'cell-title'],
                    ['label' => 'Uhrzeit'],
                    ['key' => 'ort', 'label' => 'Ort'],
                    ['label' => 'Titel'],
                    ['label' => 'Gruppen'],
                    ['label' => 'Aktionen', 'class' => 'cell-actions'],
                ],
                $rows,
                $this->action(),
                $list,
                $list->isFiltered() ? 'Kein Termin passt zur Suche.' : 'In diesem Zeitraum sind keine Termine eingetragen.'
            )
            . ($rows === [] ? '' : '<div class="form-actions"><input type="submit" name="events_delete" class="danger" value="Markierte löschen"></div>')
            . Html::formClose()
            . Components::pagination($list, $this->action());
    }

    /**
     * SQL condition for the filter "missing" (fixed text, no input).
     * A group counts as missing when it was deleted; a time also counts as
     * present for a rehearsal whose group has a default time, as on the
     * website.
     */
    private static function missingCondition(string $missing): string
    {
        $link = Db::table(Events::LINK);
        $group = Db::table(Events::GROUP);
        return match ($missing) {
            'gruppe' => 'id NOT IN (SELECT l.event FROM ' . $link . ' l JOIN ' . $group . ' g ON g.id = l.grp)',
            'ort' => "TRIM(ort) = ''",
            'uhrzeit' => "uhrzeit = '' AND NOT (typ = 'probe' AND id IN (SELECT l.event FROM " . $link . ' l JOIN ' . $group
                . " g ON g.id = l.grp WHERE g.probe_uhrzeit != ''))",
            default => "typ = 'veranstaltung' AND TRIM(titel) = ''",
        };
    }

    // -----------------------------------------------------------------
    // Groups
    // -----------------------------------------------------------------

    /** @return object|null The entered values if nothing was saved */
    private function saveGroup(): ?object
    {
        if (!$this->checkToken()) {
            return null;
        }

        $id = Request::int('id');
        $name = Request::string('name');
        $slug = Request::string('slug');
        $slug = $slug === '' ? Events::slugFor($name) : $slug;
        $eventsFrom = Request::int('events_from');
        $defaultTime = Request::string('probe_uhrzeit');

        $data = [
            'name' => $name,
            'slug' => $slug,
            'color' => Events::color(Request::string('color')),
            'sort' => Request::int('sort', 1000),
            'events_from' => $eventsFrom !== $id && Events::group($eventsFrom) !== null ? $eventsFrom : 0,
            'probe_uhrzeit' => Events::time($defaultTime),
        ];
        $entered = (object)($data + ['id' => $id]);

        if ($defaultTime !== '' && $data['probe_uhrzeit'] === '') {
            Errors::add('probe_uhrzeit', 'Bitte geben Sie die Uhrzeit als Stunde und Minute an.');
        }
        if ($name === '') {
            Errors::add('name', 'Bitte geben Sie einen Namen an.');
        }
        if (!Events::validSlug($slug)) {
            Errors::add('slug', 'Nur Kleinbuchstaben, Ziffern und „_“; nicht „' . implode('“, „', Events::RESERVED_SLUGS) . '“ und nicht mit „kalender_“ am Anfang.');
        } elseif (($other = Events::groupBySlug($slug)) !== null && (int)$other->id !== $id) {
            Errors::add('slug', 'Diese Kennung hat bereits die Gruppe „' . $other->name . '“.');
        }
        if (Errors::has()) {
            return $entered;
        }

        $saved = $id > 0 ? Db::update(Events::GROUP, $id, $data) : Db::insert(Events::GROUP, $data) > 0;
        Events::forgetGroups();
        if (!$saved) {
            Flash::error('Die Gruppe konnte nicht gespeichert werden.');
            return $entered;
        }

        Flash::success('Gruppe gespeichert.');
        $this->redirect(['tab' => 'groups']);
    }

    private function groupForm(?object $group): string
    {
        $id = $group !== null ? (int)$group->id : 0;
        $others = [0 => '– keine –'];
        foreach (Events::groups() as $other) {
            if ((int)$other->id !== $id) {
                $others[(int)$other->id] = (string)$other->name;
            }
        }

        $fields = Form::field('Name', Html::input('name', $group !== null ? (string)$group->name : '', ['id' => 'name', 'maxlength' => 80]), ['name' => 'name', 'required' => true])
            . Form::field('Kennung', Html::input('slug', $group !== null ? (string)$group->slug : '', ['id' => 'slug', 'maxlength' => 41]), [
                'name' => 'slug',
                'hint' => 'Bildet die Platzhalter #termine_kennung# und #probenplan_kennung#. Leer lassen, um sie aus dem Namen zu bilden.',
            ])
            . Form::field('Farbe', Html::input('color', $group !== null && (string)$group->color !== '' ? (string)$group->color : '#555555', ['id' => 'color', 'type' => 'color']), [
                'name' => 'color',
                'hint' => 'Kennzeichnet die Gruppe bei den nächsten Terminen.',
            ])
            . Form::field('Uhrzeit der Singstunden', Html::input('probe_uhrzeit', $group !== null ? (string)($group->probe_uhrzeit ?? '') : '', ['id' => 'probe_uhrzeit', 'type' => 'time']), [
                'name' => 'probe_uhrzeit',
                'hint' => 'Gilt für Proben dieser Gruppe ohne eigene Uhrzeit. Leer lassen, wenn es keine feste Zeit gibt.',
            ])
            . Form::field('Veranstaltungen von', Html::select('events_from', $others, $group !== null ? (int)$group->events_from : 0, ['id' => 'events_from']), [
                'name' => 'events_from',
                'hint' => 'Die Veranstaltungen dieser Gruppe erscheinen zusätzlich in Liste, Kalender und Kurzfassung - ihre Proben nicht.',
            ])
            . Form::field('Sortierung', Html::input('sort', $group !== null ? (int)$group->sort : 1000, ['id' => 'sort', 'type' => 'number']), [
                'name' => 'sort',
                'hint' => 'Kleinere Zahlen stehen weiter vorn.',
            ]);

        return Components::pageHeader($id > 0 ? 'Gruppe bearbeiten' : 'Gruppe anlegen')
            . Html::formOpen($this->action())
            . Html::hidden('id', $id)
            . Form::card(Form::section('', $fields), Form::actions('group', 'Speichern', $this->url(['tab' => 'groups'])))
            . Html::formClose();
    }

    private function groupsOverview(): string
    {
        $rows = [];
        foreach (Events::groups() as $group) {
            $from = Events::group((int)$group->events_from);
            $time = (string)($group->probe_uhrzeit ?? '');
            $rows[] = [
                ((string)$group->color === '' ? '' : '<span class="member-color" style="background:' . Html::e((string)$group->color) . '"></span> ')
                    . Html::e((string)$group->name),
                '<code>#probenplan_' . Html::e((string)$group->slug) . '#</code><br><code>#termine_' . Html::e((string)$group->slug) . '#</code>'
                    . '<br><code>#termine_kalender_' . Html::e((string)$group->slug) . '#</code>',
                $from === null ? '' : Html::e((string)$from->name),
                $time === '' ? '' : Html::e($time) . ' Uhr',
                (string)(int)$group->sort,
                Components::actions(
                    Components::action('edit', $this->url(['edit_group' => (int)$group->id]), 'Bearbeiten'),
                    Components::action('trash', $this->url(['delete_group' => (int)$group->id]), 'Löschen', 'danger')
                ),
            ];
        }

        return Components::pageHeader(
            'Termine',
            'Jede Gruppe hat eigene Platzhalter: #probenplan_…# für die zwei Sätze mit nächster Singstunde und nächstem Termin, #termine_…# für ihre kommenden Termine, #termine_kalender_…# für ihren Kalender. Unter „Veranstaltungen von“ übernimmt eine Gruppe zusätzlich die Veranstaltungen einer anderen.',
            Components::primary('Neue Gruppe', $this->url(['new_group' => 'yes']))
        )
            . $this->tabs('groups')
            . Components::table(
                [
                    ['label' => 'Name', 'class' => 'cell-title'],
                    ['label' => 'Platzhalter'],
                    ['label' => 'Veranstaltungen von'],
                    ['label' => 'Singstunden'],
                    ['label' => 'Sortierung'],
                    ['label' => 'Aktionen', 'class' => 'cell-actions'],
                ],
                $rows,
                $this->action(),
                null,
                'Noch keine Gruppen angelegt - etwa je eine für jeden Chor.'
            );
    }

    // -----------------------------------------------------------------
    // Places
    // -----------------------------------------------------------------

    private function findPlace(int $id): ?object
    {
        return $id > 0
            ? Db::first('SELECT * FROM ' . Db::table(Events::PLACE) . ' WHERE id = :id', ['id' => $id])
            : null;
    }

    /** @return object|null The entered values if nothing was saved */
    private function savePlace(): ?object
    {
        if (!$this->checkToken()) {
            return null;
        }

        $id = Request::int('id');
        $data = [
            'name' => Request::string('name'),
            'color' => Request::checkbox('no_color') === 1 ? '' : Events::color(Request::string('color')),
        ];
        $entered = (object)($data + ['id' => $id]);

        if ($data['name'] === '') {
            Errors::add('name', 'Bitte geben Sie den Ort an.');
        } else {
            $other = Db::first('SELECT id FROM ' . Db::table(Events::PLACE) . ' WHERE name = :name', ['name' => $data['name']]);
            if ($other !== null && (int)$other->id !== $id) {
                Errors::add('name', 'Diesen Ort gibt es schon.');
            }
        }
        if (Errors::has()) {
            return $entered;
        }

        $saved = $id > 0 ? Db::update(Events::PLACE, $id, $data) : Db::insert(Events::PLACE, $data) > 0;
        if (!$saved) {
            Flash::error('Der Ort konnte nicht gespeichert werden.');
            return $entered;
        }

        Flash::success('Ort gespeichert.');
        $this->redirect(['tab' => 'places']);
    }

    private function placeForm(?object $place): string
    {
        $id = $place !== null ? (int)$place->id : 0;
        $color = $place !== null ? (string)$place->color : '';

        $fields = Form::field('Ort', Html::input('name', $place !== null ? (string)$place->name : '', ['id' => 'name', 'maxlength' => 120]), ['name' => 'name', 'required' => true])
            . Form::field('Farbe', Html::input('color', $color !== '' ? $color : '#006600', ['id' => 'color', 'type' => 'color']), [
                'name' => 'color',
                'hint' => 'So erscheint der Ort auf der Website.',
            ])
            . Form::check(Html::checkbox('no_color', $place !== null && $color === ''), 'Ohne eigene Farbe');

        return Components::pageHeader($id > 0 ? 'Ort bearbeiten' : 'Ort anlegen')
            . Html::formOpen($this->action())
            . Html::hidden('id', $id)
            . Form::card(Form::section('', $fields), Form::actions('place', 'Speichern', $this->url(['tab' => 'places'])))
            . Html::formClose();
    }

    private function placesOverview(): string
    {
        $rows = [];
        foreach (Events::placeList() as $place) {
            $rows[] = [
                Html::e((string)$place->name),
                (string)$place->color === '' ? '' : '<span class="member-color" style="background:' . Html::e((string)$place->color) . '"></span> ' . Html::e((string)$place->color),
                Components::actions(
                    Components::action('edit', $this->url(['edit_place' => (int)$place->id]), 'Bearbeiten'),
                    Components::action('trash', $this->url(['delete_place' => (int)$place->id]), 'Löschen', 'danger')
                ),
            ];
        }

        return Components::pageHeader(
            'Termine',
            'Orte für die Auswahl im Formular. Ein Ort mit Farbe erscheint auf der Website in dieser Farbe. Sobald Orte angelegt sind, schlägt das Formular nur noch diese vor.',
            Components::primary('Neuer Ort', $this->url(['new_place' => 'yes']))
        )
            . $this->tabs('places')
            . Components::table(
                [
                    ['label' => 'Ort', 'class' => 'cell-title'],
                    ['label' => 'Farbe'],
                    ['label' => 'Aktionen', 'class' => 'cell-actions'],
                ],
                $rows,
                $this->action(),
                null,
                'Noch keine Orte angelegt. Bis dahin schlägt das Formular alle bisher benutzten Ortsangaben vor.'
            )
            . $this->usedPlacesSection();
    }

    /**
     * Every place text in use, with tools to tidy them up: split a time
     * written into the place, merge spellings, adopt one as a maintained place.
     */
    private function usedPlacesSection(): string
    {
        $maintained = array_flip(array_map(static fn(object $p): string => (string)$p->name, Events::placeList()));
        $withTime = 0;
        $rows = [];
        foreach (Events::usedPlaces() as $used) {
            $place = (string)$used->ort;
            [, $time] = Events::splitPlaceTime($place);
            $withTime += $time === '' ? 0 : 1;

            $actions = Html::button('Ersetzen …', $this->url(['tab' => 'places', 'replace' => $place]), 'btn btn-secondary');
            if (!isset($maintained[$place])) {
                $actions .= Html::formOpen($this->action())
                    . Html::hidden('name', $place)
                    . '<input type="submit" class="btn-secondary" name="place_adopt" value="Als Ort anlegen">'
                    . Html::formClose();
            }

            $rows[] = [
                Html::e($place) . (isset($maintained[$place]) ? ' ' . Components::chip('angelegt', 'ok') : ''),
                (string)(int)$used->n,
                $time === '' ? '' : Components::chip('enthält ' . $time . ' Uhr', 'warn'),
                '<span class="module-actions">' . $actions . '</span>',
            ];
        }

        $split = $withTime === 0 ? '' : Html::formOpen($this->action())
            . '<div class="notice notice-warn">' . $withTime . ' Ortsangaben enthalten eine Uhrzeit, etwa „Schmalkalden, 19 Uhr!“. '
            . '<input type="submit" class="btn-secondary" name="places_split" value="Uhrzeiten herauslösen"> '
            . 'Der Ort verliert die Uhrzeit, der Termin bekommt sie - nur wo er keine andere eigene Uhrzeit hat.</div>'
            . Html::formClose();

        return '<div class="module-section"><h3>Benutzte Ortsangaben</h3>'
            . '<p class="field-hint">So stehen die Orte in den Terminen. Gleiche Orte in verschiedener Schreibweise lassen sich mit „Ersetzen“ zusammenführen.</p>'
            . $split
            . Components::table(
                [
                    ['label' => 'Ortsangabe', 'class' => 'cell-title'],
                    ['label' => 'Termine'],
                    ['label' => 'Hinweis'],
                    ['label' => 'Aktionen', 'class' => 'cell-actions'],
                ],
                $rows,
                $this->action(),
                null,
                'Noch keine Termine mit Ort.'
            )
            . '</div>';
    }

    /** Moves a time written at the end of a place into the entry's time. */
    private function splitPlaceTimes(): never
    {
        if (!$this->checkToken()) {
            $this->redirect(['tab' => 'places']);
        }

        $changed = 0;
        $kept = 0;
        foreach (Db::select('SELECT id, ort, uhrzeit FROM ' . Db::table(Events::TABLE) . " WHERE ort != ''") as $event) {
            [$place, $time] = Events::splitPlaceTime((string)$event->ort);
            if ($time === '') {
                continue;
            }
            // An entry with another time of its own keeps its text: which one is right is not clear
            if ((string)$event->uhrzeit !== '' && (string)$event->uhrzeit !== $time) {
                $kept++;
                continue;
            }
            Db::update(Events::TABLE, (int)$event->id, ['ort' => $place, 'uhrzeit' => $time]);
            $changed++;
        }

        Flash::success($changed . ' Termine bereinigt.' . ($kept > 0 ? ' ' . $kept . ' Termine mit abweichender eigener Uhrzeit blieben unverändert.' : ''));
        $this->redirect(['tab' => 'places']);
    }

    /** @return string|null The place being replaced if nothing was saved */
    private function replacePlace(): ?string
    {
        $from = Request::string('from');
        if (!$this->checkToken()) {
            return $from;
        }

        $to = Request::string('to');
        if ($to === '') {
            Errors::add('to', 'Bitte geben Sie den neuen Ort an.');
        } elseif (mb_strlen($to) > 120) {
            Errors::add('to', 'Der Ort darf höchstens 120 Zeichen lang sein.');
        }
        if (Errors::has()) {
            return $from;
        }

        Db::execute('UPDATE ' . Db::table(Events::TABLE) . ' SET ort = :to WHERE ort = :from', ['to' => $to, 'from' => $from]);
        Flash::success('„' . $from . '“ ist jetzt „' . $to . '“.');
        $this->redirect(['tab' => 'places']);
    }

    private function replaceForm(string $from): string
    {
        $count = 0;
        foreach (Events::usedPlaces() as $used) {
            if ((string)$used->ort === $from) {
                $count = (int)$used->n;
            }
        }
        [$suggested] = Events::splitPlaceTime($from);

        $options = '<datalist id="orte">';
        foreach (array_unique([...array_map(static fn(object $p): string => (string)$p->name, Events::placeList()), ...array_map(static fn(object $u): string => (string)$u->ort, Events::usedPlaces())]) as $place) {
            $options .= '<option value="' . Html::e($place) . '">';
        }
        $options .= '</datalist>';

        $fields = Form::field('Bisher', '<strong>' . Html::e($from) . '</strong> (' . $count . ' Termine)')
            . Form::field('Neu', Html::input('to', $suggested, ['id' => 'to', 'list' => 'orte', 'maxlength' => 120, 'autocomplete' => 'off']) . $options, [
                'name' => 'to',
                'required' => true,
                'hint' => 'Ein angelegter Ort oder eine andere benutzte Schreibweise; alle Termine mit der bisherigen Angabe bekommen diese.',
            ]);

        return Components::pageHeader('Ortsangabe ersetzen')
            . Html::formOpen($this->action())
            . Html::hidden('from', $from)
            . Form::card(Form::section('', $fields), Form::actions('place_replace', 'Ersetzen', $this->url(['tab' => 'places'])))
            . Html::formClose();
    }

    /** Takes a place text in use over as a maintained place. */
    private function adoptPlace(): never
    {
        $name = Request::string('name');
        if ($this->checkToken() && $name !== '' && mb_strlen($name) <= 120
            && Db::first('SELECT id FROM ' . Db::table(Events::PLACE) . ' WHERE name = :name', ['name' => $name]) === null) {
            Db::insert(Events::PLACE, ['name' => $name, 'color' => '']);
            Flash::success('„' . $name . '“ ist als Ort angelegt.');
        }
        $this->redirect(['tab' => 'places']);
    }

    // -----------------------------------------------------------------
    // XLSX import wizard: 1 upload, 2 map columns, 3 check and import
    // -----------------------------------------------------------------

    private function xlsxSteps(int $current): string
    {
        $html = '<ol class="wizard-steps">';
        foreach ([1 => 'Datei wählen', 2 => 'Spalten zuordnen', 3 => 'Prüfen und importieren'] as $step => $label) {
            $html .= '<li class="' . ($step === $current ? 'active' : ($step < $current ? 'done' : '')) . '">' . Html::e($label) . '</li>';
        }
        return $html . '</ol>';
    }

    private function xlsxUploadForm(): string
    {
        $fields = Form::field('Datei', '<input type="file" name="xlsx_file" id="xlsx_file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">', [
            'name' => 'xlsx_file',
            'required' => true,
            'hint' => 'Eine Excel-Datei (.xlsx, höchstens 5 MB) mit einem Termin je Zeile. Welche Spalte was enthält, legen Sie im nächsten Schritt fest.',
        ]);

        return Components::pageHeader('Termine', 'Termine aus einer Excel-Tabelle übernehmen.')
            . $this->tabs('xlsx')
            . $this->xlsxSteps(1)
            . Html::formOpen($this->action(), [], ['upload' => true])
            . Form::card(Form::section('', $fields), '<div class="form-actions"><input type="submit" name="xlsx_upload" value="Weiter"></div>')
            . Html::formClose();
    }

    private function uploadXlsx(): void
    {
        if (!$this->checkToken()) {
            return;
        }
        $file = $_FILES['xlsx_file'] ?? null;
        $error = match (true) {
            !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE => 'Bitte wählen Sie eine Datei.',
            ($file['error'] ?? 0) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name']) => 'Die Datei konnte nicht hochgeladen werden (zu groß?).',
            (int)$file['size'] > self::XLSX_MAX_BYTES => 'Die Datei ist größer als 5 MB.',
            strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'xlsx' => 'Bitte eine .xlsx-Datei wählen (ältere .xls-Dateien vorher in Excel als .xlsx speichern).',
            default => '',
        };
        if ($error === '') {
            // The redirect stays outside: RedirectSignal is a RuntimeException too
            try {
                $_SESSION[self::XLSX_SESSION] = [
                    'name' => basename((string)$file['name']),
                    'sheets' => Xlsx::read((string)$file['tmp_name']),
                ];
            } catch (\RuntimeException $failure) {
                $error = $failure->getMessage();
            }
        }
        if ($error !== '') {
            Flash::error($error);
        }
        $this->redirect(['tab' => 'xlsx']);
    }

    /** @return array{name: string, rows: list<list<string>>, sheets: list<string>} The chosen sheet */
    private function xlsxSheet(string $requested): array
    {
        $sheets = $_SESSION[self::XLSX_SESSION]['sheets'] ?? [];
        $name = isset($sheets[$requested]) ? $requested : (string)array_key_first($sheets);
        return ['name' => $name, 'rows' => $sheets[$name] ?? [], 'sheets' => array_map('strval', array_keys($sheets))];
    }

    /**
     * The mapping posted by the form (or, without one, guessed from the sheet).
     *
     * @param list<list<string>> $rows
     * @return array{header: bool, date: int, time: int, place: int, title: int, type: int, groups: int, type_mode: string, default_groups: list<int>, year: int}
     */
    private function xlsxMapping(array $rows, bool $posted): array
    {
        if (!$posted) {
            $header = $rows !== [] && XlsxImport::looksLikeHeader($rows[0]);
            $guess = $header ? XlsxImport::guess($rows[0]) : ['date' => 0, 'time' => -1, 'place' => -1, 'title' => -1, 'type' => -1, 'groups' => -1];
            $groups = Events::groups();
            return $guess + [
                'header' => $header,
                'type_mode' => $guess['type'] >= 0 ? 'column' : 'auto',
                'default_groups' => count($groups) === 1 ? [(int)$groups[0]->id] : [],
                'year' => (int)substr(Events::today(), 0, 4),
            ];
        }

        $column = static fn(string $key): int => max(-1, min(Xlsx::MAX_COLUMNS - 1, Request::int($key, -1)));
        $mode = Request::string('map_type_mode');
        return [
            'header' => Request::checkbox('map_header') === 1,
            'date' => $column('map_date'),
            'time' => $column('map_time'),
            'place' => $column('map_place'),
            'title' => $column('map_title'),
            'type' => $column('map_type'),
            'groups' => $column('map_groups'),
            'type_mode' => in_array($mode, ['auto', 'probe', 'veranstaltung', 'column'], true) ? $mode : 'auto',
            'default_groups' => array_values(array_filter(Request::intList('map_default_groups'), static fn(int $id): bool => Events::group($id) !== null)),
            'year' => max(1900, min(2999, Request::int('map_year', (int)substr(Events::today(), 0, 4)))),
        ];
    }

    /** @param list<list<string>> $rows */
    private function columnOptions(array $rows, bool $header): array
    {
        $width = 0;
        foreach (array_slice($rows, 0, 50) as $row) {
            $width = max($width, count($row));
        }
        $options = [-1 => '– keine –'];
        for ($i = 0; $i < $width; $i++) {
            $label = $header ? trim((string)($rows[0][$i] ?? '')) : '';
            $options[$i] = 'Spalte ' . Xlsx::columnLetter($i) . ($label !== '' ? ': ' . mb_strimwidth($label, 0, 40, '…') : '');
        }
        return $options;
    }

    private function xlsxMappingForm(?array $map = null): string
    {
        $sheet = $this->xlsxSheet(Request::string('sheet', Request::string('map_sheet')));
        $rows = $sheet['rows'];
        $map ??= $this->xlsxMapping($rows, false);
        $columns = $this->columnOptions($rows, $map['header']);

        $sheetLinks = '';
        if (count($sheet['sheets']) > 1) {
            $sheetLinks = '<p>Tabellenblatt: ';
            foreach ($sheet['sheets'] as $name) {
                $sheetLinks .= $name === $sheet['name']
                    ? '<strong>' . Html::e($name) . '</strong> '
                    : '<a href="' . Html::e($this->url(['tab' => 'xlsx', 'sheet' => $name])) . '">' . Html::e($name) . '</a> ';
            }
            $sheetLinks .= '</p>';
        }

        $select = static fn(string $name, int $value): string => Html::select($name, $columns, $value, ['id' => $name]);
        $fields = Form::check(Html::checkbox('map_header', $map['header']), 'Die erste Zeile enthält Überschriften')
            . Form::field('Datum', $select('map_date', $map['date']), ['name' => 'map_date', 'required' => true,
                'hint' => 'Etwa 04.12.2026, 04.12. oder Freitag, 04.12.; eine Uhrzeit dahinter wird mit übernommen.'])
            . Form::field('Jahr für Daten ohne Jahr', Html::input('map_year', $map['year'], ['id' => 'map_year', 'type' => 'number', 'min' => 1900, 'max' => 2999]), [
                'name' => 'map_year',
                'hint' => 'Springt der Monat zurück (Dezember auf Januar), zählt ab da das nächste Jahr.',
            ])
            . Form::field('Uhrzeit', $select('map_time', $map['time']), ['name' => 'map_time'])
            . Form::field('Ort', $select('map_place', $map['place']), ['name' => 'map_place'])
            . Form::field('Titel', $select('map_title', $map['title']), ['name' => 'map_title'])
            . Form::field('Probe oder Veranstaltung', Html::select('map_type_mode', [
                'auto' => 'Zeilen mit Titel sind Veranstaltungen, die anderen Proben',
                'probe' => 'Alles Proben',
                'veranstaltung' => 'Alles Veranstaltungen',
                'column' => 'Steht in einer Spalte',
            ], $map['type_mode'], ['id' => 'map_type_mode']), ['name' => 'map_type_mode'])
            . Form::field('Spalte für Probe/Veranstaltung', $select('map_type', $map['type']), [
                'name' => 'map_type',
                'hint' => 'Nur bei „Steht in einer Spalte“. Erkannt werden etwa Probe, Singstunde, Veranstaltung, Auftritt, Konzert.',
            ])
            . Form::field('Gruppen', $select('map_groups', $map['groups']), [
                'name' => 'map_groups',
                'hint' => 'Optional: eine Spalte mit Gruppennamen oder Kennungen, mehrere durch Komma getrennt.',
            ]);

        $groupChecks = '';
        foreach (Events::groups() as $group) {
            $groupChecks .= Form::check(
                '<input type="checkbox" name="map_default_groups[]" value="' . (int)$group->id . '"'
                . (in_array((int)$group->id, $map['default_groups'], true) ? ' checked' : '') . '>',
                (string)$group->name
            );
        }
        if ($groupChecks !== '') {
            $fields .= Form::wide('<div class="field-label">Gruppen für Zeilen ohne Gruppenangabe</div>') . $groupChecks;
        }

        // The first rows, so the columns can be recognised
        $preview = '<div class="table-wrap"><table class="data-table"><thead><tr><th>Zeile</th>';
        $width = count($columns) - 1;
        for ($i = 0; $i < $width; $i++) {
            $preview .= '<th>' . Xlsx::columnLetter($i) . '</th>';
        }
        $preview .= '</tr></thead><tbody>';
        foreach (array_slice($rows, 0, 8) as $index => $row) {
            $preview .= '<tr><td>' . ($index + 1) . '</td>';
            for ($i = 0; $i < $width; $i++) {
                $preview .= '<td>' . Html::e((string)($row[$i] ?? '')) . '</td>';
            }
            $preview .= '</tr>';
        }
        $preview .= '</tbody></table></div>';

        return Components::pageHeader('Termine', 'Datei: ' . ($_SESSION[self::XLSX_SESSION]['name'] ?? '') . ' - ' . count($rows) . ' Zeilen')
            . $this->tabs('xlsx')
            . $this->xlsxSteps(2)
            . $sheetLinks
            . '<div class="module-section"><h3>Die ersten Zeilen</h3>' . $preview . '</div>'
            . Html::formOpen($this->action())
            . Html::hidden('map_sheet', $sheet['name'])
            . Form::card(
                Form::section('Welche Spalte enthält was?', $fields),
                '<div class="form-actions"><input type="submit" name="xlsx_preview" value="Weiter zur Prüfung">'
                . '<input type="submit" class="btn-secondary" name="xlsx_cancel" value="Andere Datei"></div>'
            )
            . Html::formClose();
    }

    private function xlsxPreview(): string
    {
        if (!$this->checkToken()) {
            return $this->xlsxMappingForm();
        }
        $sheet = $this->xlsxSheet(Request::string('map_sheet'));
        $map = $this->xlsxMapping($sheet['rows'], true);
        if ($map['date'] < 0) {
            Errors::add('map_date', 'Ohne Datum geht es nicht: Bitte wählen Sie die Spalte mit dem Datum.');
            return $this->xlsxMappingForm($map);
        }

        $analysed = XlsxImport::analyse($sheet['rows'], $map);
        $names = [];
        foreach (Events::groups() as $group) {
            $names[(int)$group->id] = (string)$group->name;
        }

        $counts = array_count_values(array_column($analysed, 'status'));
        $labels = [
            XlsxImport::NEW => ['Neu', 'ok'],
            XlsxImport::SIMILAR => ['Ähnlich', 'warn'],
            XlsxImport::EXISTS => ['Schon vorhanden', ''],
            XlsxImport::REPEATED => ['Doppelt in der Datei', ''],
            XlsxImport::INVALID => ['Fehler', 'danger'],
        ];
        $summary = '';
        foreach ($labels as $status => [$label, $tone]) {
            if (($counts[$status] ?? 0) > 0) {
                $summary .= Components::chip($counts[$status] . ' ' . $label, $tone) . ' ';
            }
        }

        $rows = [];
        foreach ($analysed as $row) {
            // Duplicates start unticked, errors cannot be ticked
            $checked = in_array($row['status'], [XlsxImport::NEW, XlsxImport::SIMILAR], true);
            $box = $row['status'] === XlsxImport::INVALID
                ? ''
                : '<input type="checkbox" name="import_rows[]" value="' . $row['index'] . '"' . ($checked ? ' checked' : '') . ' aria-label="Zeile ' . $row['line'] . ' importieren">';
            [$label, $tone] = $labels[$row['status']];
            $rows[] = [
                $box,
                (string)$row['line'],
                Html::e(Events::TYPES[$row['typ']] ?? ''),
                Html::e($row['datum'] === '' ? '' : Events::longDate($row['datum'])),
                Html::e($row['uhrzeit']),
                Html::e($row['ort']),
                Html::e($row['titel']),
                Html::e(implode(', ', array_map(static fn(int $id): string => $names[$id] ?? '', $row['groups']))),
                Components::chip($label, $tone) . ($row['notes'] === [] ? '' : '<div class="field-hint">' . Html::e(implode('; ', $row['notes'])) . '</div>'),
            ];
        }

        return Components::pageHeader('Termine', 'Bitte prüfen: Angehakte Zeilen werden importiert. Duplikate sind nicht angehakt, fehlerhafte Zeilen lassen sich nicht importieren.')
            . $this->tabs('xlsx')
            . $this->xlsxSteps(3)
            . '<p>' . $summary . '</p>'
            . Html::formOpen($this->action())
            . $this->mappingHidden(Request::string('map_sheet'), $map)
            . Components::table(
                [
                    ['label' => ''],
                    ['label' => 'Zeile'],
                    ['label' => 'Typ'],
                    ['label' => 'Datum', 'class' => 'cell-title'],
                    ['label' => 'Uhrzeit'],
                    ['label' => 'Ort'],
                    ['label' => 'Titel'],
                    ['label' => 'Gruppen'],
                    ['label' => 'Prüfung'],
                ],
                $rows,
                $this->action(),
                null,
                'Die Tabelle enthält keine Zeilen mit Termindaten.'
            )
            . '<div class="form-actions"><input type="submit" name="xlsx_import" value="Angehakte Zeilen importieren">'
            . Html::button('Zuordnung ändern', $this->url(['tab' => 'xlsx', 'sheet' => Request::string('map_sheet')]), 'btn btn-secondary')
            . '</div>'
            . Html::formClose();
    }

    /** The mapping as hidden fields, so the import step reads the rows exactly as previewed. */
    private function mappingHidden(string $sheet, array $map): string
    {
        $html = Html::hidden('map_sheet', $sheet)
            . ($map['header'] ? Html::hidden('map_header', 1) : '')
            . Html::hidden('map_type_mode', $map['type_mode'])
            . Html::hidden('map_year', $map['year']);
        foreach (['date', 'time', 'place', 'title', 'type', 'groups'] as $key) {
            $html .= Html::hidden('map_' . $key, $map[$key]);
        }
        foreach ($map['default_groups'] as $id) {
            $html .= '<input type="hidden" name="map_default_groups[]" value="' . (int)$id . '">';
        }
        return $html;
    }

    private function importXlsx(): never
    {
        if (!$this->checkToken()) {
            $this->redirect(['tab' => 'xlsx']);
        }
        $sheet = $this->xlsxSheet(Request::string('map_sheet'));
        $map = $this->xlsxMapping($sheet['rows'], true);
        $count = XlsxImport::store(XlsxImport::analyse($sheet['rows'], $map), Request::intList('import_rows'));

        unset($_SESSION[self::XLSX_SESSION]);
        Flash::success($count . ' Termine importiert.');
        $this->redirect(['when' => 'all']);
    }

    // -----------------------------------------------------------------
    // Import of the former plan items
    // -----------------------------------------------------------------

    private function runImport(): never
    {
        if (!$this->checkToken()) {
            $this->redirect(['tab' => 'import']);
        }

        $subcats = LegacyImport::subcategories();
        $total = ['plans' => 0, 'created' => 0, 'linked' => 0];
        foreach (Events::groups() as $group) {
            $subcat = Request::int('subcat_' . (int)$group->id);
            if (!isset($subcats[$subcat])) {
                continue;
            }
            foreach (LegacyImport::run($subcat, (int)$group->id) as $key => $count) {
                $total[$key] += $count;
            }
        }

        Flash::success(
            $total['plans'] . ' Pläne gelesen: ' . $total['created'] . ' Termine neu angelegt, '
            . $total['linked'] . ' bestehende einer weiteren Gruppe zugeordnet.'
        );
        $this->redirect(['when' => 'all']);
    }

    private function importOverview(): string
    {
        $html = Components::pageHeader('Termine', 'Übernimmt Probenpläne, die bisher als Inhalte gepflegt wurden.')
            . $this->tabs('import');

        $groups = Events::groups();
        if ($groups === []) {
            return $html . Components::emptyState(
                'Zuerst Gruppen anlegen',
                'Die Pläne jeder Unterkategorie werden einer Gruppe zugeordnet.',
                Components::primary('Neue Gruppe', $this->url(['new_group' => 'yes']))
            );
        }

        $subcats = [0 => '– nicht übernehmen –'] + LegacyImport::subcategories();
        $fields = '<p>Format wie bisher: erste Zeile das Jahr, dann je Zeile eine Singstunde („16.10. Möckers“), '
            . 'nach einer Leerzeile die weiteren Termine („21.11. 16 Uhr: Jahresendkonzert“). Ein zweiter Lauf '
            . 'legt nichts doppelt an; die Inhalte selbst bleiben unverändert.</p>';
        foreach ($groups as $group) {
            $name = 'subcat_' . (int)$group->id;
            $fields .= Form::field('Pläne für „' . $group->name . '“', Html::select($name, $subcats, 0, ['id' => $name]), [
                'name' => $name,
                'hint' => 'Unterkategorie, deren Inhalte die Pläne dieser Gruppe sind.',
            ]);
        }

        return $html
            . Html::formOpen($this->action())
            . Form::card(
                Form::section('', $fields),
                '<div class="form-actions"><input type="submit" name="legacy_import" value="Übernehmen"></div>'
            )
            . Html::formClose();
    }

    // -----------------------------------------------------------------
    // Reminders
    // -----------------------------------------------------------------

    /** Message from the maintainers to every device that has reminders on. */
    private function sendPushMessage(): ?string
    {
        if (!$this->checkToken() || !Reminders::enabled()) {
            return null;
        }

        $title = Request::string('push_title');
        $body = Request::string('push_body');
        if ($title === '' || mb_strlen($title) > 80) {
            Errors::add('push_title', 'Bitte geben Sie eine Überschrift mit höchstens 80 Zeichen an.');
        }
        if (mb_strlen($body) > 200) {
            Errors::add('push_body', 'Der Text darf höchstens 200 Zeichen lang sein.');
        }
        if (Errors::has()) {
            return $this->remindersOverview($title, $body);
        }

        $result = Reminders::broadcast($title, $body);
        Flash::success($result['sent'] === 1 ? 'Nachricht an 1 Gerät gesendet.' : 'Nachricht an ' . $result['sent'] . ' Geräte gesendet.'
            . ($result['failed'] > 0 ? ' ' . $result['failed'] . ' nicht erreichbar.' : ''));
        $this->redirect(['tab' => 'push']);
    }

    private function remindersOverview(string $title = '', string $body = ''): string
    {
        $stats = Reminders::statistics();
        $enabled = Reminders::enabled();

        $switch = Form::check(Html::checkbox('push_enabled', $enabled), 'Erinnerungen auf der Website anbieten', [
            'name' => 'push_enabled',
            'hint' => 'Aus, bis Du es einschaltest. Die Erinnerungen speichern die Adresse des Browsers beim '
                . 'Benachrichtigungsdienst (Google, Mozilla, Apple oder Microsoft): Erwähne das in der '
                . 'Datenschutzerklärung, bevor Du sie einschaltest. Ausgeschaltet gibt es kein Menü und es wird nichts verschickt.',
        ]);

        $html = Components::pageHeader('Termine', 'Erinnerungen per Push-Nachricht.')
            . $this->tabs('push')
            . Html::formOpen($this->action(), ['tab' => 'push'])
            . Form::card(
                Form::section('Erinnerungen', $switch),
                '<div class="form-actions"><input type="submit" name="push_settings" value="Speichern"></div>'
            )
            . Html::formClose();

        $overview = '<p><strong>' . $stats['devices'] . '</strong> '
            . ($stats['devices'] === 1 ? 'Gerät hat' : 'Geräte haben') . ' Erinnerungen eingeschaltet: '
            . $stats['probe'] . ' für Proben, ' . $stats['veranstaltung'] . ' für Veranstaltungen.</p>';
        if ($enabled) {
            $overview .= '<p>Die Mitglieder schalten die Erinnerungen selbst ein, über das Menü „Erinnerungen aufs Handy“ '
                . 'im Platzhalter <code>#termine#</code> oder einzeln mit <code>#termine_erinnerung#</code>. '
                . 'Es wird kein Name gespeichert. Verschickt wird alle 15 Minuten, je Termin einmal.</p>';
        } elseif ($stats['devices'] > 0) {
            $overview .= '<p>Solange die Erinnerungen ausgeschaltet sind, wird nichts verschickt. '
                . 'Die Abos bleiben gespeichert, bis Du sie löschst.</p>';
        }
        $actions = $stats['devices'] > 0
            ? '<div class="form-actions">' . Html::button('Alle Abos löschen …', $this->url(['tab' => 'push', 'delete_push' => 'all']), 'btn btn-secondary') . '</div>'
            : '';
        $html .= Form::card(Form::section('Stand', $overview), $actions);

        if (!$enabled) {
            return $html;
        }

        $fields = Form::field('Überschrift', Html::input('push_title', $title, ['id' => 'push_title', 'maxlength' => 80]), [
            'name' => 'push_title',
            'hint' => 'Zum Beispiel „Probe heute fällt aus“.',
        ]) . Form::field('Text (optional)', Html::input('push_body', $body, ['id' => 'push_body', 'maxlength' => 200]), [
            'name' => 'push_body',
            'hint' => 'Kurz halten; erscheint unter der Überschrift.',
        ]);

        return $html
            . Html::formOpen($this->action(), ['tab' => 'push'])
            . Form::card(
                Form::section('Nachricht an alle senden', $fields),
                '<div class="form-actions"><input type="submit" name="push_message" value="Senden"></div>'
            )
            . Html::formClose();
    }

    // -----------------------------------------------------------------
    // Shared
    // -----------------------------------------------------------------

    private function delete(string $kind, int $id): never
    {
        switch ($kind) {
            case 'event':
                Db::execute('DELETE FROM ' . Db::table(Events::LINK) . ' WHERE event = :id', ['id' => $id]);
                Db::delete(Events::TABLE, $id);
                Flash::success('Termin gelöscht.');
                $this->redirect();

            case 'group':
                Db::execute('DELETE FROM ' . Db::table(Events::LINK) . ' WHERE grp = :id', ['id' => $id]);
                Db::execute('UPDATE ' . Db::table(Events::GROUP) . ' SET events_from = 0 WHERE events_from = :id', ['id' => $id]);
                Db::delete(Events::GROUP, $id);
                Events::forgetGroups();
                Flash::success('Gruppe gelöscht.');
                $this->redirect(['tab' => 'groups']);

            case 'push_all':
                $count = Reminders::removeAll();
                Flash::success($count === 1 ? '1 Abo gelöscht.' : $count . ' Abos gelöscht.');
                $this->redirect(['tab' => 'push']);

            case 'place':
                Db::delete(Events::PLACE, $id);
                Flash::success('Ort gelöscht.');
                $this->redirect(['tab' => 'places']);

            case 'events':
                $count = 0;
                foreach (Request::intList('delete_ids') as $eventId) {
                    if (Events::find($eventId) !== null) {
                        Db::execute('DELETE FROM ' . Db::table(Events::LINK) . ' WHERE event = :id', ['id' => $eventId]);
                        Db::delete(Events::TABLE, $eventId);
                        $count++;
                    }
                }
                Flash::success($count === 1 ? '1 Termin gelöscht.' : $count . ' Termine gelöscht.');
                $this->redirect();
        }
        $this->redirect();
    }

    /** Confirmation page; the base class only knows one kind of record per area. */
    private function confirm(string $kind, int $id, string $question, string $hint = ''): string
    {
        $back = ['event' => [], 'group' => ['tab' => 'groups'], 'place' => ['tab' => 'places'], 'push_all' => ['tab' => 'push']][$kind] ?? [];

        return Components::pageHeader('Löschen bestätigen')
            . Html::formOpen($this->action())
            . Html::hidden('delete_kind', $kind)
            . Html::hidden('delete_id', $id)
            . '<div class="form-card"><div class="form-section"><p>' . Html::e($question) . '</p>'
            . ($hint === '' ? '' : '<div class="notice notice-warn">' . Html::e($hint) . '</div>')
            . '</div><div class="form-actions">'
            . '<input type="submit" name="confirm_delete" class="danger" value="Löschen">'
            . Html::button('Abbrechen', $this->url($back), 'btn btn-secondary')
            . '</div></div>'
            . Html::formClose();
    }

    private function tabs(string $current): string
    {
        $html = '<nav class="tabs">';
        foreach (self::TABS as $tab => $label) {
            $html .= '<a class="tab' . ($tab === $current ? ' active' : '') . '" href="'
                . Html::e($this->url($tab === 'events' ? [] : ['tab' => $tab])) . '">' . Html::e($label) . '</a>';
        }
        return $html . '</nav>';
    }
}
