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
    private const TABS = ['events' => 'Termine', 'groups' => 'Gruppen', 'places' => 'Orte', 'import' => 'Altdaten übernehmen'];

    #[\Override]
    public function action(): string
    {
        return 'mod_termine';
    }

    #[\Override]
    public function handle(): string
    {
        if (Request::submitted('event')) {
            $entered = $this->saveEvent();
            if ($entered !== null) {
                return $this->eventForm($entered);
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
        if (Request::submitted('confirm_delete') && $this->checkToken()) {
            $this->delete(Request::string('delete_kind'), Request::int('delete_id'));
        }

        $duplicate = Request::queryInt('duplicate');
        if ($duplicate > 0) {
            $this->duplicate($duplicate);
        }

        // Confirmation pages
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
            default => $this->eventsOverview(),
        };
    }

    // -----------------------------------------------------------------
    // Entries
    // -----------------------------------------------------------------

    /** @return object|null The entered values if nothing was saved */
    private function saveEvent(): ?object
    {
        if (!$this->checkToken()) {
            return null;
        }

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
        $entered = (object)(['id' => $id, 'datum' => $date, 'uhrzeit' => $time, 'groups' => $groups] + $data);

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
        if (Errors::has()) {
            return $entered;
        }

        if ($id > 0) {
            $saved = Db::update(Events::TABLE, $id, $data);
        } else {
            // Columns of version 1.0, see schema.sql
            $id = Db::insert(Events::TABLE, $data + ['chor' => 0, 'bergfreunde' => 0]);
            $saved = $id > 0;
        }
        if (!$saved) {
            Flash::error('Der Termin konnte nicht gespeichert werden.');
            return $entered;
        }

        Events::setGroups($id, $groups);
        Flash::success('Termin gespeichert.');
        $this->redirect();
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
            . '<div x-data="{ typ: \'' . $type . '\' }">'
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
        $groupId = Events::group($groupId) !== null ? $groupId : 0;

        $groupOptions = [0 => 'Alle Gruppen'];
        foreach (Events::groups() as $group) {
            $groupOptions[(int)$group->id] = (string)$group->name;
        }

        $list = Listing::from(Events::TABLE)
            ->searchIn(['ort', 'titel'])
            ->sortableBy(['datum' => 'datum', 'typ' => 'typ', 'ort' => 'ort'])
            ->orderedBy($when === 'past' ? 'datum DESC, uhrzeit DESC' : 'datum, uhrzeit')
            ->keep('when', $when === 'upcoming' ? '' : $when)
            ->keep('typ', $type)
            ->keep('gruppe', $groupId > 0 ? (string)$groupId : '');
        if ($when !== 'all') {
            $list->where('datum ' . ($when === 'past' ? '<' : '>=') . ' :today', ['today' => Events::today()]);
        }
        if ($type !== '') {
            $list->where('typ = :typ', ['typ' => $type]);
        }
        if ($groupId > 0) {
            $list->where('id IN (SELECT event FROM ' . Db::table(Events::LINK) . ' WHERE grp = :grp)', ['grp' => $groupId]);
        }
        $list->load();

        $groupsOf = Events::groupsOf($list->rows);
        $rows = [];
        foreach ($list->rows as $event) {
            $id = (int)$event->id;
            $rows[] = [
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
            ], 'Ort oder Titel suchen')
            . Components::table(
                [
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
            . Components::pagination($list, $this->action());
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

            case 'place':
                Db::delete(Events::PLACE, $id);
                Flash::success('Ort gelöscht.');
                $this->redirect(['tab' => 'places']);
        }
        $this->redirect();
    }

    /** Confirmation page; the base class only knows one kind of record per area. */
    private function confirm(string $kind, int $id, string $question, string $hint = ''): string
    {
        $back = ['event' => [], 'group' => ['tab' => 'groups'], 'place' => ['tab' => 'places']][$kind] ?? [];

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
