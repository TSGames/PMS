<?php

namespace Pms\Modules\Galerie;

use Pms\Module\Registry;
use Pms\Support\Csrf;
use Pms\Support\Html;

/**
 * Target "Galerie" on the page for pictures shared from a phone (see
 * ShareLandingController and js/admin-share.js): pick an album or create
 * one, then galerie-admin.js shrinks and uploads the shared files.
 */
final class Share
{
    public static function render(): string
    {
        $manifest = Registry::find('galerie');
        if ($manifest === null) {
            return '';
        }

        $options = '<option value="0">Neues Album …</option>';
        foreach (array_slice(Albums::all(true), 0, 40) as $album) {
            $date = (string)$album->date !== '' ? ' (' . Albums::germanDate((string)$album->date) . ')' : '';
            $options .= '<option value="' . (int)$album->id . '">' . Html::e((string)$album->title . $date) . '</option>';
        }

        return '<h3>In die Galerie</h3>'
            . '<link rel="stylesheet" href="' . Registry::assetUrl($manifest, 'galerie-admin.css') . '">'
            . '<div class="galerie-share" data-galerie-share'
            . ' data-url="' . Html::e(Registry::adminEndpointUrl('galerie', 'upload')) . '"'
            . ' data-album-url="' . Html::e(Registry::adminEndpointUrl('galerie', 'album')) . '"'
            . ' data-edit-url="' . Html::e(Html::url('mod_galerie', ['edit' => 0])) . '"'
            . ' data-token="' . Html::e(Csrf::token()) . '"'
            . ' data-max-bytes="' . Albums::maxBytes() . '" data-max-pixels="' . Albums::MAX_PIXELS . '"'
            . Backend::detectorAttributes() . '>'
            . '<label class="galerie-share-field">Album <select data-album>' . $options . '</select></label>'
            . '<div class="galerie-share-new" data-new-album>'
            . '<label class="galerie-share-field">Titel <input type="text" data-title maxlength="120"></label>'
            . '<label class="galerie-share-field">Datum <input type="date" data-date value="' . date('Y-m-d') . '"></label>'
            . '<label><input type="checkbox" data-intern> Intern: nur mit Zugangscode sichtbar</label>'
            . '</div>'
            . Backend::detectCheckbox()
            . '<button type="button" data-start>In die Galerie hochladen</button>'
            . '<p class="field-hint">Jedes Bild wird auf höchstens ' . Albums::maxKilobytes() . ' KB und 3 Megapixel verkleinert.</p>'
            . '<ol class="galerie-progress" aria-live="polite"></ol>'
            . '</div>'
            . '<script defer src="' . Registry::assetUrl($manifest, 'galerie-admin.js') . '"></script>';
    }
}
