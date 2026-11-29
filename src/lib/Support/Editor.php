<?php

namespace Pms\Support;

/**
 * Merkt sich, ob der grafische Editor benutzt werden soll und welcher
 * der beiden Editoren das ist - Quill oder TinyMCE.
 *
 * In der Sitzung steht 2 für "Editor an" und 1 für "Editor aus"; die
 * Standardeinstellung stammt aus der Website-Konfiguration. Die Wahl
 * des Editors selbst gilt nur für die Sitzung: Quill ist die Vorgabe,
 * weil es klein und touch-tauglich ist; TinyMCE bleibt wählbar für alle,
 * die dessen zusätzliche Formate (Tabellen, Medien-Einbettung) brauchen.
 */
final class Editor
{
    /**
     * Übernimmt eine Umschaltung aus der Adresse in die Sitzung.
     *
     * Der Editor wird über ?editor=0 bzw. ?editor=1 umgeschaltet, die
     * Auswahl des Editors über ?editorengine=quill bzw. ?editorengine=tinymce -
     * früher geschah das über ein Kontrollkästchen in der entfallenen
     * Vorauswahl. Muss so früh wie möglich laufen, damit der Kopfbereich
     * weiß, ob und welche Editor-Skripte geladen werden müssen.
     */
    public static function syncSession(): void
    {
        if (empty($_SESSION['richeditor'])) {
            $_SESSION['richeditor'] = (int)from_db('config', 1, 'editor') + 1;
        }

        $requested = Request::queryInt('editor', -1);
        if ($requested === 0 || $requested === 1) {
            $_SESSION['richeditor'] = $requested + 1;
        }

        if (empty($_SESSION['editorengine'])) {
            $_SESSION['editorengine'] = 'quill';
        }

        $requestedEngine = Request::string('editorengine');
        if ($requestedEngine === 'quill' || $requestedEngine === 'tinymce') {
            $_SESSION['editorengine'] = $requestedEngine;
        }
    }

    public static function isEnabled(): bool
    {
        return (int)($_SESSION['richeditor'] ?? 0) === 2;
    }

    /** Gilt nur für diese Anfrage, siehe requireTinymceFor(). */
    private static bool $tinymceRequired = false;

    /**
     * Forces TinyMCE for this request when Quill cannot edit the text
     * without losing parts of it, see needsTinymce(). Must run before the
     * page head includes the editor scripts.
     */
    public static function requireTinymceFor(string $content): void
    {
        if (self::needsTinymce($content)) {
            self::$tinymceRequired = true;
        }
    }

    /** Tags Quill keeps intact in this project (toolbar in js/admin-content-editor.js). */
    private const QUILL_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'a', 'img',
        'ul', 'ol', 'li', 'h2', 'h3', 'blockquote', 'span',
    ];

    private const QUILL_ATTRIBUTES = ['href', 'target', 'rel', 'src', 'alt', 'width', 'height', 'style'];

    private const QUILL_STYLES = ['text-align', 'color', 'background-color'];

    /**
     * Does this text need TinyMCE to be edited without losses?
     *
     * Quill rebuilds the text into its own model and silently drops what
     * it does not know; on save it is gone. That hit the start page:
     * <div> blocks with their placeholders and a [php] block vanished, a
     * table was cut into pieces, font sizes were lost. Hence "TinyMCE when
     * in doubt": Quill only if every tag, attribute and style property is
     * on the list of what Quill keeps. [php] and [code] blocks always need
     * TinyMCE: Quill reads "$i<count($a)" as an element and loses
     * everything after it (BEFUNDE B33); TinyMCE passes them through
     * ("protect").
     */
    public static function needsTinymce(string $content): bool
    {
        if (preg_match('/\[(php|code)\]/i', $content) === 1) {
            return true;
        }
        // Quill drops HTML comments (and conditional comments)
        if (str_contains($content, '<!--')) {
            return true;
        }

        preg_match_all('/<\s*([a-zA-Z][a-zA-Z0-9]*)\b([^>]*)>/', $content, $tags, PREG_SET_ORDER);
        foreach ($tags as [, $name, $attributes]) {
            if (!in_array(strtolower($name), self::QUILL_TAGS, true)) {
                return true;
            }
            preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*(?:=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?/', rtrim($attributes, '/ '), $found, PREG_SET_ORDER);
            foreach ($found as $attribute) {
                $attributeName = strtolower($attribute[1]);
                if (!in_array($attributeName, self::QUILL_ATTRIBUTES, true)) {
                    return true;
                }
                if ($attributeName === 'style' && !self::quillStyle(trim($attribute[2] ?? '', '"\''))) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Only style properties Quill knows as formats (alignment, colours). */
    private static function quillStyle(string $style): bool
    {
        foreach (explode(';', html_entity_decode($style, ENT_QUOTES, 'UTF-8')) as $declaration) {
            $property = strtolower(trim(explode(':', $declaration, 2)[0]));
            if ($property !== '' && !in_array($property, self::QUILL_STYLES, true)) {
                return false;
            }
        }
        return true;
    }

    /** Ob der Inhalt dieser Anfrage TinyMCE erzwingt. */
    public static function tinymceRequired(): bool
    {
        return self::$tinymceRequired;
    }

    /** @return 'quill'|'tinymce' */
    public static function engine(): string
    {
        if (self::$tinymceRequired) {
            return 'tinymce';
        }

        return $_SESSION['editorengine'] ?? 'quill';
    }
}
