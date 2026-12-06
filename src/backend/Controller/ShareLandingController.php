<?php

namespace Pms\Backend\Controller;

use Pms\Backend\View\Components;
use Pms\Data\Db;
use Pms\Support\Auth;
use Pms\Support\Flash;
use Pms\Support\Html;
use Pms\Support\Request;

/**
 * Landeseite nach einem Bild aus dem Teilen-Menü des Betriebssystems.
 *
 * ShareTargetEndpoint legt die Datei(en) schon ab und merkt sich die
 * Namen in der Sitzung (SESSION_KEY) - hier wird entschieden, wozu sie
 * gehören: zu welchem Inhalt. Der Sprung landet direkt im
 * Zuschneide-Dialog des gewählten Inhalts (siehe ItemController,
 * Parameter insert_image), nicht nur irgendwo in der allgemeinen
 * Bilderliste, wo man es erst wiederfinden müsste.
 */
final class ShareLandingController extends Controller
{
    public const SESSION_KEY = 'shared_images';

    #[\Override]
    public function action(): string
    {
        return 'share_landing';
    }

    /**
     * Administrators, and moderators with rights for a module that takes
     * shared pictures (manifest "share"): they get the page without the
     * target "into a content".
     */
    #[\Override]
    public function permissionError(): ?string
    {
        if (Auth::isLoggedIn()) {
            return null;
        }
        foreach (Auth::moduleIds() as $module) {
            if ((\Pms\Module\Registry::find($module)->share ?? null) !== null) {
                return null;
            }
        }
        return '<div class="notice notice-error">Ihre Berechtigungen sind zu niedrig, um diesen Bereich anzuzeigen!</div>';
    }

    #[\Override]
    public function handle(): string
    {
        // Module users: only the pictures kept in the browser, for their modules
        if (!Auth::isLoggedIn()) {
            return $this->sharedInBrowser(Request::string('geteilt'));
        }

        if (Request::submitted('goto_item') && $this->checkToken()) {
            $this->gotoItem();
        }
        if (Request::submitted('discard_image') && $this->checkToken()) {
            $this->discard();
        }

        $shared = Request::string('geteilt');
        if ($shared !== '') {
            return $this->sharedInBrowser($shared);
        }

        return $this->overview();
    }

    /**
     * Pictures the service worker kept in the browser (sw.js): the page
     * shows them from there and offers the targets; js/admin-share.js
     * does the rest. Modules add their own target (manifest "share").
     */
    private function sharedInBrowser(string $id): string
    {
        $header = Components::pageHeader('Geteilte Bilder', 'Aus dem Teilen-Menü des Geräts empfangen. Wohin sollen sie?');

        if (preg_match('/^[a-z0-9]{6,40}$/', $id) !== 1) {
            return $header . '<div class="notice notice-error">Es kamen keine Bilder an. Bitte erneut teilen.</div>';
        }

        $html = $header
            . '<div class="share-shared" data-share-id="' . Html::e($id) . '" data-home="' . Html::e(Html::url('home')) . '">'
            . '<div class="notice notice-warn" data-share-missing hidden>Diese Bilder sind nicht mehr da - schon übernommen oder verworfen. Bitte bei Bedarf erneut teilen.</div>'
            . '<div class="card share-target" data-share-target><p><strong data-share-count></strong></p>'
            . '<div class="share-previews" data-share-previews></div>'
            . '<button type="button" class="btn btn-secondary" data-share-discard>Verwerfen</button></div>'
            . '</div>';

        foreach (\Pms\Module\Registry::active() as $manifest) {
            $section = $this->moduleSection($manifest);
            if ($section !== '') {
                $html .= '<div class="card share-target" data-share-target>' . $section . '</div>';
            }
        }

        if (!Auth::isLoggedIn()) {
            return $html . '<script src="' . Html::e(Html::asset('js/admin-share.js')) . '"></script>';
        }

        $html .= '<div class="card share-target" data-share-target><h3>In einen Inhalt einfügen</h3>'
            . '<p class="field-hint">Die Bilder kommen zu den Bildern der Website; danach wählen Sie den Inhalt und den Ausschnitt.</p>'
            . '<button type="button" data-share-content data-url="' . Html::e(Html::url('share_target')) . '" data-next="' . Html::e(Html::url('share_landing')) . '">Weiter</button> '
            . '<span class="field-hint" data-share-content-status aria-live="polite"></span></div>';

        return $html . '<script src="' . Html::e(Html::asset('js/admin-share.js')) . '"></script>';
    }

    /** A module's target on the share page, if the user may use the module. */
    private function moduleSection(\Pms\Module\Manifest $manifest): string
    {
        if ($manifest->share === null || !is_callable($manifest->share)) {
            return '';
        }
        $controller = $manifest->controller;
        if ($controller !== '' && is_subclass_of($controller, Controller::class)) {
            /** @var Controller $instance */
            $instance = new $controller();
            if ($instance->permissionError() !== null) {
                return '';
            }
        }
        try {
            [$class, $method] = $manifest->share;
            return (string)($class::$method() ?? '');
        } catch (\Throwable $error) {
            error_log('PMS share target of module ' . $manifest->id . ' failed: ' . $error->getMessage());
            return '';
        }
    }

    private function gotoItem(): void
    {
        $itemId = Request::int('item');
        $image = $this->takeFromSession(Request::string('image'));

        if ($image === null) {
            Flash::error('Dieses Bild ist nicht mehr in der Warteliste.');
            return;
        }
        if ($itemId <= 0 || from_db('item', $itemId, 'id') === null) {
            Flash::error('Bitte einen vorhandenen Inhalt wählen.');
            return;
        }

        header('Location: ' . Html::url('item', ['edit' => $itemId, 'insert_image' => $image]));
        exit;
    }

    private function discard(): void
    {
        $image = $this->takeFromSession(Request::string('image'));
        if ($image !== null) {
            @unlink('images/uploads/' . $image);
        }
    }

    /** Nimmt einen Dateinamen aus der Sitzungsliste, wenn er dort steht. */
    private function takeFromSession(string $image): ?string
    {
        $image = basename($image);
        /** @var list<string> $pending */
        $pending = $_SESSION[self::SESSION_KEY] ?? [];
        if (!in_array($image, $pending, true)) {
            return null;
        }
        $_SESSION[self::SESSION_KEY] = array_values(array_diff($pending, [$image]));
        return $image;
    }

    private function overview(): string
    {
        /** @var list<string> $pending */
        $pending = $_SESSION[self::SESSION_KEY] ?? [];
        // Dateien, die inzwischen von anderswo gelöscht wurden, nicht anzeigen
        $pending = array_values(array_filter($pending, static fn(string $name): bool => is_file('images/uploads/' . $name)));

        $header = Components::pageHeader(
            'Geteiltes Bild',
            'Aus dem Teilen-Menü des Geräts empfangen - wählen Sie, zu welchem Inhalt es gehört.'
        );

        if ($pending === []) {
            return $header . Components::emptyState(
                'Nichts mehr offen',
                'Alle geteilten Bilder sind bereits einem Inhalt zugeordnet oder verworfen.'
            ) . Components::secondary('Zu den Inhalten', Html::url('item'), 'chevron-left');
        }

        $options = ['' => '– Inhalt wählen –'];
        foreach (Db::select('SELECT id, name FROM ' . Db::table('item') . ' ORDER BY id DESC LIMIT 300') as $item) {
            $name = (string)$item->name !== '' ? (string)$item->name : '(ohne Titel)';
            $options[(int)$item->id] = '#' . $item->id . ' ' . $name;
        }

        $rows = '';
        foreach ($pending as $image) {
            $rows .= $this->row($image, $options);
        }

        return $header . '<div class="share-image-list">' . $rows . '</div>';
    }

    /** @param array<int|string, string> $options */
    private function row(string $image, array $options): string
    {
        $path = 'images/uploads/' . $image;
        $size = @getimagesize($path);
        $dims = $size ? $size[0] . ' × ' . $size[1] . ' px' : '';

        return '<div class="card share-image-row">'
            . '<img src="' . Html::e($path) . '" alt="" class="share-image-preview" loading="lazy">'
            . '<div class="share-image-body">'
            . '<div class="share-image-name">' . Html::e($image) . '</div>'
            . '<div class="field-hint">' . Html::e($dims) . '</div>'
            . Html::formOpen($this->action())
            . Html::hidden('image', $image)
            . '<div class="share-image-actions">'
            . Html::select('item', $options, '', ['required' => 'required'])
            . '<button type="submit" name="goto_item" value="1">Weiter zum Inhalt</button>'
            . '<button type="submit" name="discard_image" value="1" class="btn-secondary">Verwerfen</button>'
            . '</div>'
            . Html::formClose()
            . '</div>'
            . '</div>';
    }
}
