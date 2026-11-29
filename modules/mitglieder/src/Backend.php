<?php

namespace Pms\Modules\Mitglieder;

use Pms\Backend\Controller\Controller;
use Pms\Backend\View\Components;
use Pms\Backend\View\Form;
use Pms\Data\Db;
use Pms\Support\Errors;
use Pms\Support\Flash;
use Pms\Support\Html;
use Pms\Support\Listing;
use Pms\Support\Request;

/**
 * Backend area of the members module: members, selectable values, import.
 *
 * Follows the pattern of every backend controller (process input, ask
 * before deleting, render); see src/backend/README.md.
 */
final class Backend extends Controller
{
    /** Filter "missing": key => [label, SQL condition on fixed columns]. */
    private const MISSING = [
        'bild' => ['Ohne Bild', "image = ''"],
        'geburtstag' => ['Ohne Geburtsdatum', "birthday = ''"],
        'beitritt' => ['Ohne Beitrittsjahr', 'joined = 0'],
        'versteckt' => ['Nicht auf der Website', 'visible = 0'],
    ];

    #[\Override]
    public function action(): string
    {
        return 'mod_mitglieder';
    }

    #[\Override]
    public function handle(): string
    {
        if (Request::submitted('member')) {
            $entered = $this->saveMember();
            if ($entered !== null) {
                return $this->memberForm($entered);
            }
        }
        if (Request::submitted('option')) {
            $entered = $this->saveOption();
            if ($entered !== null) {
                return $this->optionForm($entered);
            }
        }
        if (Request::submitted('legacy_import')) {
            $this->runImport();
        }
        if (Request::submitted('confirm_delete') && $this->checkToken()) {
            $this->delete(Request::string('delete_kind'), Request::int('delete_id'));
        }

        // Confirmation pages
        $deleteMember = Request::queryInt('delete');
        if ($deleteMember > 0 && ($member = Members::find($deleteMember)) !== null) {
            return $this->confirm('member', $deleteMember, 'Mitglied löschen: ' . $member->lastname . ', ' . $member->firstname);
        }
        $deleteOption = Request::queryInt('delete_option');
        if ($deleteOption > 0 && ($option = $this->findOption($deleteOption)) !== null) {
            return $this->confirm(
                'option',
                $deleteOption,
                'Auswahlwert löschen: ' . $option->label,
                'Mitglieder, die diesen Wert tragen, stehen danach ohne ihn da.'
            );
        }

        // Forms
        if (Request::queryInt('edit') > 0 || Request::string('new') !== '') {
            return $this->memberForm(Members::find(Request::queryInt('edit')));
        }
        if (Request::queryInt('edit_option') > 0 || Request::string('new_option') !== '') {
            $option = $this->findOption(Request::queryInt('edit_option'));
            return $this->optionForm($option ?? (object)['id' => 0, 'grp' => Request::string('new_option'), 'label' => '', 'color' => '', 'sort' => 1000]);
        }

        return match (Request::string('tab')) {
            'options' => $this->optionsOverview(),
            'import' => $this->importOverview(),
            default => $this->membersOverview(),
        };
    }

    // -----------------------------------------------------------------
    // Members
    // -----------------------------------------------------------------

    /** @return object|null The entered values if nothing was saved */
    private function saveMember(): ?object
    {
        if (!$this->checkToken()) {
            return null;
        }

        $id = Request::int('id');
        $birthday = Request::string('birthday');
        $wedding = Request::string('wedding');
        $joined = Request::string('joined');

        $data = [
            'lastname' => Request::string('lastname'),
            'firstname' => Request::string('firstname'),
            'birthday' => Members::isoDate($birthday),
            'wedding' => Members::isoDate($wedding),
            'joined' => (int)$joined,
            'voice' => $this->knownOption('voice', Request::int('voice')),
            'choir' => $this->knownOption('choir', Request::int('choir')),
            'visible' => Request::checkbox('visible'),
        ];
        $entered = (object)($data + ['id' => $id, 'image' => (string)(Members::find($id)->image ?? '')]);

        if ($data['lastname'] === '') {
            Errors::add('lastname', 'Bitte geben Sie den Nachnamen an.');
        }
        if ($birthday !== '' && $data['birthday'] === '') {
            Errors::add('birthday', 'Das Geburtsdatum ist kein gültiges Datum.');
        }
        if ($wedding !== '' && $data['wedding'] === '') {
            Errors::add('wedding', 'Der Hochzeitstag ist kein gültiges Datum.');
        }
        $thisYear = (int)Members::today()->format('Y');
        if ($joined !== '' && ($data['joined'] < 1900 || $data['joined'] > $thisYear)) {
            Errors::add('joined', 'Das Beitrittsjahr muss zwischen 1900 und ' . $thisYear . ' liegen.');
        }

        // Check the picture before anything is saved, so a bad file does not
        // leave a half-saved member behind
        $upload = $_FILES['portrait'] ?? null;
        $hasUpload = is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($hasUpload && (($upload['error'] ?? 0) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$upload['tmp_name']))) {
            Errors::add('portrait', 'Das Bild konnte nicht hochgeladen werden (zu groß?).');
        }

        if (Errors::has()) {
            return $entered;
        }

        if ($id > 0) {
            $saved = Db::update(Members::MEMBER, $id, $data);
        } else {
            $id = Db::insert(Members::MEMBER, $data);
            $saved = $id > 0;
        }
        if (!$saved) {
            Flash::error('Das Mitglied konnte nicht gespeichert werden.');
            return $entered;
        }

        if ($hasUpload) {
            $error = Members::storeImage($id, (string)$upload['tmp_name']);
            if ($error !== '') {
                Errors::add('portrait', $error);
                $entered->id = $id;
                return $entered;
            }
        } elseif (Request::checkbox('image_delete') === 1) {
            Members::deleteImage($id);
        }

        Flash::success('Mitglied gespeichert.');
        $this->redirect();
    }

    private function memberForm(?object $member): string
    {
        $isEdit = $member !== null && (int)$member->id > 0;
        $value = static fn(string $key, string $default = ''): string => $member !== null ? (string)($member->$key ?? $default) : $default;

        $fields = Form::field('Nachname', Html::input('lastname', $value('lastname'), ['id' => 'lastname', 'maxlength' => 80]), ['name' => 'lastname', 'required' => true])
            . Form::field('Vorname', Html::input('firstname', $value('firstname'), ['id' => 'firstname', 'maxlength' => 80]), ['name' => 'firstname'])
            . Form::field('Geburtsdatum', Html::input('birthday', $value('birthday'), ['id' => 'birthday', 'type' => 'date']), [
                'name' => 'birthday',
                'hint' => 'Erscheint mit dem Alter auf der Website.',
            ])
            . Form::field('Hochzeitstag', Html::input('wedding', $value('wedding'), ['id' => 'wedding', 'type' => 'date']), [
                'name' => 'wedding',
                'hint' => 'Nur intern, erscheint nicht auf der Website.',
            ])
            . Form::field('Beitrittsjahr', Html::input('joined', (int)$value('joined') > 0 ? $value('joined') : '', ['id' => 'joined', 'type' => 'number', 'min' => 1900, 'max' => (int)Members::today()->format('Y')]), ['name' => 'joined'])
            . Form::field('Stimme', Html::select('voice', [0 => '– keine –'] + Members::optionLabels('voice'), (int)$value('voice'), ['id' => 'voice']), ['name' => 'voice'])
            . Form::field('Chor', Html::select('choir', [0 => '– keiner –'] + Members::optionLabels('choir'), (int)$value('choir'), ['id' => 'choir']), [
                'name' => 'choir',
                'hint' => 'Stimmen und Chöre pflegen Sie unter „Auswahllisten“.',
            ]);

        $picture = '';
        $imageUrl = $member !== null ? Members::imageUrl($member) : '';
        if ($imageUrl !== '') {
            $picture = '<img class="member-portrait" src="' . Html::e($imageUrl) . '" alt="" width="84">'
                . '<label class="field-check">' . Html::checkbox('image_delete', false) . ' Bild entfernen</label>';
        }
        $picture .= '<input type="file" name="portrait" id="portrait" accept="image/jpeg,image/png,image/gif,image/webp">';

        // Not named "image": admin-image.js opens the editor's crop dialog
        // for every file field of that name
        $fields .= Form::field('Bild', $picture, [
            'name' => 'portrait',
            'hint' => 'JPEG, PNG, GIF oder WebP. Das Bild wird auf höchstens 600 Pixel verkleinert.',
        ])
            . Form::check(
                Html::checkbox('visible', $member === null || (bool)$member->visible),
                'Auf der Website anzeigen'
            );

        return Components::pageHeader($isEdit ? 'Mitglied bearbeiten' : 'Mitglied anlegen')
            . Html::formOpen($this->action(), [], ['upload' => true])
            . Html::hidden('id', $member !== null ? (int)$member->id : 0)
            . Form::card(Form::section('', $fields), Form::actions('member', 'Speichern', $this->url()))
            . Html::formClose();
    }

    private function membersOverview(): string
    {
        // 0 = all, -1 = members without a value (or with one that was deleted)
        $voice = Request::queryInt('voice', 0);
        $choir = Request::queryInt('choir', 0);
        $missing = Request::string('fehlt');
        $missing = isset(self::MISSING[$missing]) ? $missing : '';
        $voices = Members::optionLabels('voice');
        $choirs = Members::optionLabels('choir');

        $list = Listing::from(Members::MEMBER)
            ->searchIn(['lastname', 'firstname'])
            ->sortableBy(['name' => 'lastname', 'birthday' => 'birthday', 'joined' => 'joined', 'visible' => 'visible'])
            ->orderedBy('lastname, firstname')
            ->keep('voice', $voice !== 0 ? (string)$voice : '')
            ->keep('choir', $choir !== 0 ? (string)$choir : '')
            ->keep('fehlt', $missing);
        foreach (['voice' => $voice, 'choir' => $choir] as $column => $value) {
            if ($value > 0) {
                $list->where($column . ' = :' . $column, [$column => $value]);
            } elseif ($value === -1) {
                $list->where(
                    $column . ' NOT IN (SELECT id FROM ' . Db::table(Members::OPTION) . ' WHERE grp = :grp_' . $column . ')',
                    ['grp_' . $column => $column]
                );
            }
        }
        if ($missing !== '') {
            $list->where(self::MISSING[$missing][1]);
        }
        $list->load();

        $rows = [];
        foreach ($list->rows as $member) {
            $imageUrl = Members::imageUrl($member);
            $age = Members::age((string)$member->birthday);
            $rows[] = [
                $imageUrl === '' ? '' : '<img class="member-thumb" src="' . Html::e($imageUrl) . '" alt="" width="36" height="46" loading="lazy">',
                Html::e(trim($member->lastname . ', ' . $member->firstname, ', ')),
                $age === null ? '' : Html::e(Members::germanDate((string)$member->birthday)) . ' (' . $age . ')',
                Html::e($voices[(int)$member->voice] ?? ''),
                Html::e($choirs[(int)$member->choir] ?? ''),
                (int)$member->joined > 0 ? (string)(int)$member->joined : '',
                Components::booleanChip($member->visible, 'Sichtbar', 'Versteckt'),
                $this->rowActions((int)$member->id),
            ];
        }

        return Components::pageHeader(
            'Mitglieder',
            'Auf der Website: #mitglieder# zeigt alle, #mitglieder_geburtstage# die Geburtstage des Monats, #mitglieder_anzahl# die Anzahl.',
            Components::primary('Neues Mitglied', $this->url(['new' => 'yes']))
        )
            . $this->tabs('members')
            . Components::toolbar($this->action(), $list, [
                ['name' => 'voice', 'label' => 'Stimme', 'options' => [0 => 'Alle Stimmen'] + $voices + [-1 => '– ohne Stimme –'], 'value' => $voice],
                ['name' => 'choir', 'label' => 'Chor', 'options' => [0 => 'Alle Chöre'] + $choirs + [-1 => '– ohne Chor –'], 'value' => $choir],
                ['name' => 'fehlt', 'label' => 'Fehlende Angabe', 'options' => ['' => 'Alle Angaben'] + array_map(static fn(array $m): string => $m[0], self::MISSING), 'value' => $missing],
            ], 'Mitglied suchen')
            . Components::table(
                [
                    ['label' => 'Bild'],
                    ['key' => 'name', 'label' => 'Name', 'class' => 'cell-title'],
                    ['key' => 'birthday', 'label' => 'Geburtstag'],
                    ['label' => 'Stimme'],
                    ['label' => 'Chor'],
                    ['key' => 'joined', 'label' => 'Beitritt'],
                    ['key' => 'visible', 'label' => 'Status'],
                    ['label' => 'Aktionen', 'class' => 'cell-actions'],
                ],
                $rows,
                $this->action(),
                $list,
                $list->isFiltered() ? 'Kein Mitglied passt zur Suche.' : 'Es sind noch keine Mitglieder angelegt.'
            )
            . Components::pagination($list, $this->action());
    }

    // -----------------------------------------------------------------
    // Selectable values
    // -----------------------------------------------------------------

    /** @return object|null The entered values if nothing was saved */
    private function saveOption(): ?object
    {
        if (!$this->checkToken()) {
            return null;
        }

        $id = Request::int('id');
        $group = Request::string('grp');
        $color = Request::string('color');
        $data = [
            'grp' => $group,
            'label' => Request::string('label'),
            // Only choirs carry a colour; it ends up in a style attribute
            'color' => $group === 'choir' && preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1 ? $color : '',
            'sort' => Request::int('sort', 1000),
        ];
        $entered = (object)($data + ['id' => $id]);

        if (!isset(Members::GROUPS[$group])) {
            Errors::add('grp', 'Bitte wählen Sie eine Liste.');
        }
        if ($data['label'] === '') {
            Errors::add('label', 'Bitte geben Sie eine Bezeichnung an.');
        }
        if (Errors::has()) {
            return $entered;
        }

        $saved = $id > 0 ? Db::update(Members::OPTION, $id, $data) : Db::insert(Members::OPTION, $data) > 0;
        if (!$saved) {
            Flash::error('Der Auswahlwert konnte nicht gespeichert werden.');
            return $entered;
        }

        Flash::success('Auswahlwert gespeichert.');
        $this->redirect(['tab' => 'options']);
    }

    private function findOption(int $id): ?object
    {
        return $id > 0
            ? Db::first('SELECT * FROM ' . Db::table(Members::OPTION) . ' WHERE id = :id', ['id' => $id])
            : null;
    }

    /** The id if it is a value of that group, otherwise 0. */
    private function knownOption(string $group, int $id): int
    {
        return isset(Members::optionLabels($group)[$id]) ? $id : 0;
    }

    private function optionForm(object $option): string
    {
        $group = isset(Members::GROUPS[(string)$option->grp]) ? (string)$option->grp : 'voice';

        $fields = Form::field('Liste', Html::select('grp', Members::GROUPS, $group, ['id' => 'grp']), ['name' => 'grp'])
            . Form::field('Bezeichnung', Html::input('label', (string)$option->label, ['id' => 'label', 'maxlength' => 80]), ['name' => 'label', 'required' => true])
            . Form::field('Farbe', Html::input('color', (string)$option->color !== '' ? (string)$option->color : '#444444', ['id' => 'color', 'type' => 'color']), [
                'name' => 'color',
                'hint' => 'Nur für Chöre: Farbe der Karte auf der Website.',
            ])
            . Form::field('Sortierung', Html::input('sort', (int)$option->sort, ['id' => 'sort', 'type' => 'number']), [
                'name' => 'sort',
                'hint' => 'Kleinere Zahlen stehen weiter oben.',
            ]);

        return Components::pageHeader((int)$option->id > 0 ? 'Auswahlwert bearbeiten' : 'Auswahlwert anlegen')
            . Html::formOpen($this->action())
            . Html::hidden('id', (int)$option->id)
            . Form::card(Form::section('', $fields), Form::actions('option', 'Speichern', $this->url(['tab' => 'options'])))
            . Html::formClose();
    }

    private function optionsOverview(): string
    {
        $html = Components::pageHeader('Mitglieder', 'Was sich bei einem Mitglied als Stimme und als Chor auswählen lässt.')
            . $this->tabs('options');

        foreach (Members::GROUPS as $group => $title) {
            $rows = [];
            foreach (Members::options($group) as $option) {
                $row = [Html::e((string)$option->label)];
                if ($group === 'choir') {
                    $row[] = (string)$option->color === '' ? '' : '<span class="member-color" style="background:' . Html::e((string)$option->color) . '"></span> ' . Html::e((string)$option->color);
                }
                $row[] = (string)(int)$option->sort;
                $row[] = Components::actions(
                    Components::action('edit', $this->url(['edit_option' => (int)$option->id]), 'Bearbeiten'),
                    Components::action('trash', $this->url(['delete_option' => (int)$option->id]), 'Löschen', 'danger')
                );
                $rows[] = $row;
            }

            $columns = [['label' => 'Bezeichnung', 'class' => 'cell-title']];
            if ($group === 'choir') {
                $columns[] = ['label' => 'Farbe'];
            }
            $columns[] = ['label' => 'Sortierung'];
            $columns[] = ['label' => 'Aktionen', 'class' => 'cell-actions'];

            $html .= '<div class="module-section"><h3>' . Html::e($title) . ' '
                . Components::secondary('Neuer Wert', $this->url(['new_option' => $group]), 'plus') . '</h3>'
                . Components::table($columns, $rows, $this->action(), null, 'Noch keine Werte angelegt.')
                . '</div>';
        }

        return $html;
    }

    // -----------------------------------------------------------------
    // Import of the former variables
    // -----------------------------------------------------------------

    private function runImport(): never
    {
        if (!$this->checkToken()) {
            $this->redirect(['tab' => 'import']);
        }

        $prefix = Request::string('image_prefix');
        if ($prefix !== '' && !LegacyImport::validPrefix($prefix)) {
            Flash::error('Der Bildpfad darf nur Buchstaben, Ziffern, Binde- und Unterstriche sowie „/“ enthalten.');
            $this->redirect(['tab' => 'import']);
        }

        $result = LegacyImport::run(
            $this->knownOption('choir', Request::int('default_choir')),
            $this->knownOption('choir', Request::int('flagged_choir')),
            $prefix
        );

        Flash::success($result['members'] . ' Mitglieder übernommen, davon ' . $result['images'] . ' mit Bild.');
        $this->redirect();
    }

    private function importOverview(): string
    {
        $variables = LegacyImport::variables();
        $imported = LegacyImport::imported();
        $open = 0;
        foreach ($variables as $variable) {
            $open += isset($imported[(string)$variable->searcher]) ? 0 : 1;
        }

        $html = Components::pageHeader('Mitglieder', 'Übernimmt Mitglieder, die bisher als Variablen #mitglied_…# gepflegt wurden.')
            . $this->tabs('import');

        if ($variables === []) {
            return $html . Components::emptyState('Keine Variablen gefunden', 'Es gibt keine Variable, deren Name mit #mitglied_ beginnt.');
        }

        $choirs = [0 => '– keiner –'] + Members::optionLabels('choir');
        $fields = '<p>' . count($variables) . ' Variablen gefunden, ' . $open . ' davon noch nicht übernommen. '
            . 'Bereits übernommene werden übersprungen; die Variablen selbst bleiben unverändert.</p>'
            . Form::field('Chor ohne Kennzeichen', Html::select('default_choir', $choirs, 0, ['id' => 'default_choir']), [
                'name' => 'default_choir',
                'hint' => 'Für Mitglieder, deren letzte Zeile leer ist.',
            ])
            . Form::field('Chor mit Kennzeichen „w“', Html::select('flagged_choir', $choirs, 0, ['id' => 'flagged_choir']), [
                'name' => 'flagged_choir',
                'hint' => 'Chöre legen Sie vorher unter „Auswahllisten“ an.',
            ])
            . Form::field('Pfad der bisherigen Bilder', Html::input('image_prefix', 'bilder/portraets/pass_', ['id' => 'image_prefix']), [
                'name' => 'image_prefix',
                'hint' => 'Wird dem Dateinamen aus der Variable vorangestellt. Leer lassen, um keine Bilder zu übernehmen.',
            ]);

        return $html
            . Html::formOpen($this->action())
            . Form::card(
                Form::section('', $fields),
                '<div class="form-actions"><input type="submit" name="legacy_import" value="Übernehmen"'
                . ($open === 0 ? ' disabled' : '') . '></div>'
            )
            . Html::formClose();
    }

    // -----------------------------------------------------------------
    // Shared
    // -----------------------------------------------------------------

    private function delete(string $kind, int $id): never
    {
        if ($kind === 'member' && $id > 0) {
            Members::deleteImage($id);
            Db::delete(Members::MEMBER, $id);
            Flash::success('Mitglied gelöscht.');
            $this->redirect();
        }

        if ($kind === 'option' && ($option = $this->findOption($id)) !== null) {
            $column = $option->grp === 'choir' ? 'choir' : 'voice';
            Db::execute('UPDATE ' . Db::table(Members::MEMBER) . ' SET ' . $column . ' = 0 WHERE ' . $column . ' = :id', ['id' => $id]);
            Db::delete(Members::OPTION, $id);
            Flash::success('Auswahlwert gelöscht.');
        }
        $this->redirect(['tab' => 'options']);
    }

    /** Confirmation page; the base class only knows one kind of record per area. */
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
            . Html::button('Abbrechen', $this->url($kind === 'option' ? ['tab' => 'options'] : []), 'btn btn-secondary')
            . '</div></div>'
            . Html::formClose();
    }

    private function tabs(string $current): string
    {
        $html = '<nav class="tabs">';
        foreach (['members' => 'Mitglieder', 'options' => 'Auswahllisten', 'import' => 'Altdaten übernehmen'] as $tab => $label) {
            $html .= '<a class="tab' . ($tab === $current ? ' active' : '') . '" href="'
                . Html::e($this->url($tab === 'members' ? [] : ['tab' => $tab])) . '">' . Html::e($label) . '</a>';
        }
        return $html . '</nav>';
    }
}
