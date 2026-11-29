<?php

namespace Pms\Backend\Controller;

use Pms\Backend\View\Components;
use Pms\Module\Installer;
use Pms\Module\Registry;
use Pms\Support\Auth;
use Pms\Support\Flash;
use Pms\Support\Html;
use Pms\Support\Request;

/**
 * Modules: fetch from git, update, enable and disable per website.
 *
 * A module is PHP code that runs on the server. The area is therefore open
 * to super administrators only, every action is a POST with a security
 * token, and where modules come from cannot be configured here (see
 * Module\Installer).
 */
final class ModulesController extends Controller
{
    #[\Override]
    public function action(): string
    {
        return 'modules';
    }

    #[\Override]
    protected function requiredLevel(): int
    {
        return Auth::TYPE_SUPERADMIN;
    }

    #[\Override]
    public function handle(): string
    {
        Registry::ensureTable();

        if (Request::submitted('module_do')) {
            $this->perform(Request::string('module_do'), Request::string('module_id'));
        }

        $remove = Request::string('remove');
        if ($remove !== '' && isset(Registry::installed()[$remove])) {
            return $this->removeConfirmation($remove);
        }

        return $this->overview();
    }

    private function perform(string $do, string $id): never
    {
        if (!$this->checkToken() || !Registry::validId($id)) {
            $this->redirect();
        }

        try {
            switch ($do) {
                case 'install':
                    Installer::install($id);
                    // Bring the tables of an already enabled version up to date
                    if (isset(Registry::active()[$id])) {
                        Registry::activate($id);
                    }
                    Flash::success('Das Modul wurde installiert.');
                    break;

                case 'activate':
                    Registry::activate($id)
                        ? Flash::success('Das Modul ist für diese Website eingeschaltet.')
                        : Flash::error('Das Modul ließ sich nicht einschalten.');
                    break;

                case 'deactivate':
                    Registry::deactivate($id);
                    Flash::success('Das Modul ist ausgeschaltet. Seine Daten bleiben erhalten.');
                    break;

                case 'remove':
                    Registry::deactivate($id);
                    Installer::remove($id);
                    Flash::success('Das Modul wurde entfernt. Seine Daten in der Datenbank bleiben erhalten.');
                    break;
            }
        } catch (\RuntimeException $error) {
            Flash::error($error->getMessage());
        }

        $this->redirect();
    }

    private function removeConfirmation(string $id): string
    {
        $manifest = Registry::installed()[$id];

        return Components::pageHeader('Modul entfernen')
            . Html::formOpen($this->action())
            . Html::hidden('module_id', $id)
            . Html::hidden('module_do', 'remove')
            . '<div class="form-card"><div class="form-section">'
            . '<p>Modul entfernen: ' . Html::e($manifest->name) . '</p>'
            . '<div class="notice notice-warn">Die Dateien des Moduls werden gelöscht, seine Platzhalter '
            . 'bleiben auf der Website als Text stehen. Die Daten in der Datenbank bleiben erhalten.</div>'
            . '</div><div class="form-actions">'
            . '<input type="submit" name="confirm_remove" class="danger" value="Entfernen">'
            . Html::button('Abbrechen', $this->url(), 'btn btn-secondary')
            . '</div></div>'
            . Html::formClose();
    }

    private function overview(): string
    {
        $installed = Registry::installed();
        $active = Registry::active();

        $notice = '';
        try {
            $catalog = Installer::catalog();
        } catch (\RuntimeException $error) {
            $catalog = [];
            $notice = '<div class="notice notice-warn">' . Html::e($error->getMessage())
                . ' Bereits installierte Module lassen sich weiterhin ein- und ausschalten.</div>';
        }

        $rows = [];
        foreach (array_unique(array_merge(array_keys($catalog), array_keys($installed))) as $id) {
            $offered = $catalog[$id] ?? null;
            $manifest = $installed[$id] ?? null;

            $buttons = '';
            if ($manifest === null) {
                $status = Components::chip('Nicht installiert');
                $buttons .= $this->button($id, 'install', 'Installieren');
            } else {
                $status = isset($active[$id]) ? Components::chip('Eingeschaltet', 'ok') : Components::chip('Ausgeschaltet');
                if ($offered !== null && version_compare($offered['version'], $manifest->version, '>')) {
                    $status .= ' ' . Components::chip('Aktualisierung verfügbar', 'warn');
                    $buttons .= $this->button($id, 'install', 'Aktualisieren');
                }
                $buttons .= isset($active[$id])
                    ? $this->button($id, 'deactivate', 'Ausschalten')
                    : $this->button($id, 'activate', 'Einschalten');
                $buttons .= Html::button('Entfernen', $this->url(['remove' => $id]), 'btn btn-secondary');
            }

            $rows[] = [
                '<strong>' . Html::e($manifest !== null ? $manifest->name : $offered['name']) . '</strong>'
                    . '<div class="field-hint">' . Html::e($manifest !== null ? $manifest->description : $offered['description']) . '</div>',
                Html::e($manifest !== null ? $manifest->version : '–'),
                Html::e($offered !== null ? $offered['version'] : '–'),
                $status,
                '<span class="module-actions">' . $buttons . '</span>',
            ];
        }

        return Components::pageHeader(
            'Module',
            'Erweiterungen aus dem PMS-Repository. Eingeschaltet wird je Website.'
        )
            . $notice
            . Components::table(
                [
                    ['label' => 'Modul', 'class' => 'cell-title'],
                    ['label' => 'Installiert'],
                    ['label' => 'Angeboten'],
                    ['label' => 'Status'],
                    ['label' => 'Aktionen', 'class' => 'cell-actions'],
                ],
                $rows,
                $this->action(),
                null,
                'Die Quelle bietet keine Module an.'
            )
            . '<p class="field-hint">Quelle: ' . Html::e(Installer::source()) . '</p>';
    }

    /** A button that submits its action as a POST with the security token. */
    private function button(string $id, string $do, string $label): string
    {
        return Html::formOpen($this->action())
            . Html::hidden('module_id', $id)
            . Html::hidden('module_do', $do)
            . '<input type="submit" class="btn-secondary" name="module_submit" value="' . Html::e($label) . '">'
            . Html::formClose();
    }
}
