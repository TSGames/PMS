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
 * Backend area of the schedule module: create, edit, duplicate and delete
 * rehearsals and events.
 *
 * Follows the pattern of every backend controller (process input, ask
 * before deleting, render); see src/backend/README.md.
 */
final class Backend extends Controller
{
    #[\Override]
    public function action(): string
    {
        return 'mod_termine';
    }

    #[\Override]
    public function handle(): string
    {
        if (Request::submitted('event')) {
            $entered = $this->save();
            if ($entered !== null) {
                return $this->form($entered);
            }
        }

        $confirmed = $this->confirmedDeleteId();
        if ($confirmed > 0) {
            Db::delete(Events::TABLE, $confirmed);
            Flash::success('Termin gelöscht.');
            $this->redirect();
        }

        if (Request::submitted('legacy_import')) {
            $this->runImport();
        }

        $duplicate = Request::queryInt('duplicate');
        if ($duplicate > 0) {
            $this->duplicate($duplicate);
        }

        $delete = Request::queryInt('delete');
        if ($delete > 0 && ($event = Events::find($delete)) !== null) {
            return $this->confirmDelete($delete, 'Termin löschen: ' . $this->describe($event));
        }

        if (Request::queryInt('edit') > 0 || Request::string('new') !== '') {
            return $this->form(Events::find(Request::queryInt('edit')));
        }

        return Request::string('tab') === 'import' ? $this->importOverview() : $this->overview();
    }

    /** @return object|null The entered values if nothing was saved */
    private function save(): ?object
    {
        if (!$this->checkToken()) {
            return null;
        }

        $id = Request::int('id');
        $type = Request::string('typ');
        $date = Request::string('datum');
        $time = Request::string('uhrzeit');

        $data = [
            'typ' => isset(Events::TYPES[$type]) ? $type : 'probe',
            'datum' => Events::isoDate($date),
            'uhrzeit' => Events::time($time),
            'ort' => Request::string('ort'),
            // Only events carry a title
            'titel' => $type === 'veranstaltung' ? Request::string('titel') : '',
            'chor' => Request::checkbox('chor'),
            'bergfreunde' => Request::checkbox('bergfreunde'),
        ];
        $entered = (object)(['id' => $id, 'datum' => $date, 'uhrzeit' => $time] + $data);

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

        $saved = $id > 0 ? Db::update(Events::TABLE, $id, $data) : Db::insert(Events::TABLE, $data) > 0;
        if (!$saved) {
            Flash::error('Der Termin konnte nicht gespeichert werden.');
            return $entered;
        }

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

        Db::insert(Events::TABLE, $data) > 0
            ? Flash::success('Termin dupliziert auf ' . Events::longDate($data['datum']) . '.')
            : Flash::error('Der Termin konnte nicht dupliziert werden.');
        $this->redirect();
    }

    private function describe(object $event): string
    {
        return Events::TYPES[(string)$event->typ] . ' am ' . Events::longDate((string)$event->datum)
            . ((string)$event->titel === '' ? '' : ' (' . $event->titel . ')');
    }

    private function form(?object $event): string
    {
        $isEdit = $event !== null && (int)$event->id > 0;
        $type = $event !== null && isset(Events::TYPES[(string)$event->typ]) ? (string)$event->typ : 'probe';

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
            . Form::field('Uhrzeit', Html::input('uhrzeit', $event !== null ? (string)$event->uhrzeit : '20:00', ['id' => 'uhrzeit', 'type' => 'time']), [
                'name' => 'uhrzeit',
                'hint' => 'Darf leer bleiben.',
            ])
            . Form::field('Ort', Html::input('ort', $event !== null ? (string)$event->ort : '', ['id' => 'ort', 'list' => 'orte', 'maxlength' => 120, 'autocomplete' => 'off']) . $places, [
                'name' => 'ort',
                'hint' => 'Aus der Liste wählen oder frei eintragen. Bei Veranstaltungen optional, wenn der Ort schon im Titel steht.',
            ])
            // Shown for events only; the server drops the title of a rehearsal
            . '<div x-show="typ === \'veranstaltung\'">'
            . Form::field('Titel', Html::input('titel', $event !== null ? (string)$event->titel : '', ['id' => 'titel', 'maxlength' => 200]), ['name' => 'titel', 'required' => true])
            . '</div>'
            . Form::check(Html::checkbox('chor', $event === null || (bool)$event->chor), Events::GROUPS['chor'])
            . Form::check(Html::checkbox('bergfreunde', $event !== null && (bool)$event->bergfreunde), Events::GROUPS['bergfreunde']);

        return Components::pageHeader($isEdit ? 'Termin bearbeiten' : 'Termin anlegen')
            . '<div x-data="{ typ: \'' . $type . '\' }">'
            . Html::formOpen($this->action())
            . Html::hidden('id', $event !== null ? (int)$event->id : 0)
            . Form::card(Form::section('', $fields), Form::actions('event', 'Speichern', $this->url()))
            . Html::formClose()
            . '</div>';
    }

    private function overview(): string
    {
        $when = Request::string('when');
        $when = in_array($when, ['past', 'all'], true) ? $when : 'upcoming';
        $type = Request::string('typ');
        $type = isset(Events::TYPES[$type]) ? $type : '';

        $list = Listing::from(Events::TABLE)
            ->searchIn(['ort', 'titel'])
            ->sortableBy(['datum' => 'datum', 'typ' => 'typ', 'ort' => 'ort'])
            ->orderedBy($when === 'past' ? 'datum DESC, uhrzeit DESC' : 'datum, uhrzeit')
            ->keep('when', $when === 'upcoming' ? '' : $when)
            ->keep('typ', $type);
        if ($when !== 'all') {
            $list->where('datum ' . ($when === 'past' ? '<' : '>=') . ' :today', ['today' => Events::today()]);
        }
        if ($type !== '') {
            $list->where('typ = :typ', ['typ' => $type]);
        }
        $list->load();

        $rows = [];
        foreach ($list->rows as $event) {
            $id = (int)$event->id;
            $rows[] = [
                Components::chip(Events::TYPES[(string)$event->typ] ?? '', (string)$event->typ === 'veranstaltung' ? 'accent' : ''),
                Html::e(Events::longDate((string)$event->datum)),
                (string)$event->uhrzeit === '' ? '' : Html::e((string)$event->uhrzeit) . ' Uhr',
                Html::e((string)$event->ort),
                Html::e((string)$event->titel),
                Html::e(implode(', ', Events::groupLabels($event))),
                $this->rowActions($id, [
                    Components::action('copy', $this->url(['duplicate' => $id] + Csrf::queryParam()), 'Duplizieren (+7 Tage)'),
                ]),
            ];
        }

        return Components::pageHeader(
            'Termine',
            'Auf der Website: #termine# zeigt alles; einzeln gibt es #termine_naechste#, #termine_liste#, #termine_kalender#, #termine_chor# und #termine_bergfreunde#. Kurzfassung als zwei Sätze: #probenplan_chor# und #probenplan_bergfreunde#.',
            Components::primary('Neuer Termin', $this->url(['new' => 'yes']))
        )
            . $this->tabs('events')
            . Components::toolbar($this->action(), $list, [
                ['name' => 'when', 'label' => 'Zeitraum', 'options' => ['upcoming' => 'Kommende', 'past' => 'Vergangene', 'all' => 'Alle'], 'value' => $when],
                ['name' => 'typ', 'label' => 'Typ', 'options' => ['' => 'Proben und Veranstaltungen'] + Events::TYPES, 'value' => $type],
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
    // Import of the former plan items
    // -----------------------------------------------------------------

    private function runImport(): never
    {
        if (!$this->checkToken()) {
            $this->redirect(['tab' => 'import']);
        }

        $subcats = LegacyImport::subcategories();
        $choir = Request::int('choir_subcat');
        $bergfreunde = Request::int('bergfreunde_subcat');

        $result = LegacyImport::run(
            isset($subcats[$choir]) ? $choir : 0,
            isset($subcats[$bergfreunde]) ? $bergfreunde : 0
        );

        Flash::success(
            $result['plans'] . ' Pläne gelesen: ' . $result['created'] . ' Termine neu angelegt, '
            . $result['flagged'] . ' bestehende einer weiteren Gruppe zugeordnet.'
        );
        $this->redirect(['when' => 'all']);
    }

    private function importOverview(): string
    {
        $subcats = [0 => '– nicht übernehmen –'] + LegacyImport::subcategories();
        $preset = static fn(int $id): int => isset($subcats[$id]) ? $id : 0;

        $fields = '<p>Liest Probenpläne, die bisher als Inhalte gepflegt wurden: erste Zeile das Jahr, '
            . 'dann je Zeile eine Singstunde („16.10. Möckers“), nach einer Leerzeile die weiteren Termine '
            . '(„21.11. 16 Uhr: Jahresendkonzert“). Ein zweiter Lauf legt nichts doppelt an; '
            . 'die Inhalte selbst bleiben unverändert.</p>'
            . Form::field('Pläne der Chorgemeinschaft', Html::select('choir_subcat', $subcats, $preset(9), ['id' => 'choir_subcat']), [
                'name' => 'choir_subcat',
                'hint' => 'Unterkategorie, deren Inhalte die Pläne sind.',
            ])
            . Form::field('Pläne der Bergfreunde', Html::select('bergfreunde_subcat', $subcats, $preset(14), ['id' => 'bergfreunde_subcat']), [
                'name' => 'bergfreunde_subcat',
                'hint' => 'Hat ein Plan keine eigenen weiteren Termine, gelten die des gleichnamigen Plans der Chorgemeinschaft.',
            ]);

        return Components::pageHeader('Termine', 'Übernimmt die bisherigen Probenpläne.')
            . $this->tabs('import')
            . Html::formOpen($this->action())
            . Form::card(
                Form::section('', $fields),
                '<div class="form-actions"><input type="submit" name="legacy_import" value="Übernehmen"></div>'
            )
            . Html::formClose();
    }

    private function tabs(string $current): string
    {
        $html = '<nav class="tabs">';
        foreach (['events' => 'Termine', 'import' => 'Altdaten übernehmen'] as $tab => $label) {
            $html .= '<a class="tab' . ($tab === $current ? ' active' : '') . '" href="'
                . Html::e($this->url($tab === 'events' ? [] : ['tab' => $tab])) . '">' . Html::e($label) . '</a>';
        }
        return $html . '</nav>';
    }
}
