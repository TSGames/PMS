<?php

declare(strict_types=1);

namespace Pms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Pms\Support\Editor;

/**
 * Which content Quill may edit: only what it keeps intact on save,
 * TinyMCE for everything else ("TinyMCE when in doubt").
 */
final class EditorTest extends TestCase
{
    public function testSimpleFormattedTextStaysWithQuill(): void
    {
        foreach ([
            '',
            'Nur Text',
            '<p>Hallo <strong>Welt</strong><br></p>',
            '<h2 style="text-align: center;">Titel</h2><p style="text-align:center">Text</p>',
            '<p><span style="color: #ff0000;">rot</span> und <em>kursiv</em>, <u>unter</u>, <s>durch</s></p>',
            '<ul><li>eins</li></ul><ol><li>zwei</li></ol><blockquote>Zitat</blockquote>',
            '<p><a href="?item=81" target="_blank" rel="noopener">Link</a> <img src="images/uploads/x.jpg" alt="" width="250" height="121"></p>',
            '<p>Platzhalter #termine_naechste# und #probenplan_chor#</p>',
            '<br />',
        ] as $content) {
            self::assertFalse(Editor::needsTinymce($content), $content);
        }
    }

    public function testWhatQuillWouldDestroyNeedsTinymce(): void
    {
        foreach ([
            'Mit [php] echo 1; [/php]',
            'Mit [CODE]x[/CODE]',
            '<table><tbody><tr><td>News</td></tr></tbody></table>',
            '<div class="probenplan">#probenplan_verarbeiten</div>',
            '<div style="text-align: center;">Text</div>',
            '<p class="intro">Text</p>',
            '<p><span style="font-size: small;">klein</span></p>',
            '<p style="text-align: center; margin: 0">Text</p>',
            '<h1>Titel</h1>',
            '<h4>Titel</h4>',
            '<iframe src="https://www.youtube.com/embed/x"></iframe>',
            '<hr>',
            '<p><sup>2</sup></p>',
            '<!-- Hinweis --><p>Text</p>',
            '<p id="anker">Text</p>',
            '<table class="contentborder news-main-page" border="0" width="auto" align="center"><tbody><tr><td><p>#aktuelle_news</p></td></tr></tbody></table>',
        ] as $content) {
            self::assertTrue(Editor::needsTinymce($content), $content);
        }
    }
}
