<?php

namespace Pms\Modules\Mcp;

use Pms\Data\Db;
use Pms\Support\Editor;
use Pms\Support\EntityImage;
use Pms\Support\ImageShrink;
use Pms\Support\ItemWriter;

/**
 * The tools the MCP endpoint offers: reading and editing content items.
 *
 * What a token may do: level 1 reads, level 2 also writes, level 3 also
 * touches items with [php]/[code] blocks (see guardCode()). Nothing here
 * deletes anything, and everything that changes an item first keeps the old
 * version in the log, so restore_item can take it back.
 */
final class Tools
{
    /** Fields of an item that the tools may change. */
    private const TEXT_FIELDS = ['name', 'description', 'content', 'link'];
    private const INT_FIELDS = ['sort'];
    private const FLAG_FIELDS = ['available', 'visible', 'comments', 'rate', 'showuser'];

    private const MAX_NAME = 255;
    private const MAX_DESCRIPTION = 50_000;
    private const MAX_CONTENT = 2_000_000;
    private const MAX_LINK = 1000;

    /** Pictures for the content: folder, size of an upload (decoded) and edge after shrinking. */
    private const UPLOAD_DIR = 'images/uploads/';
    public const MAX_IMAGE_BYTES = 8_000_000;
    private const MAX_IMAGE_EDGE = 1600;

    /** Pseudo level of the template tools: "write" plus the Design right of the token. */
    private const DESIGN = 9;

    /** Type "standard" and "download"; special pages are not created here. */
    private const CREATABLE_TYPES = [0, 2];

    /**
     * Tool name => [needed level, description, input schema properties, required].
     *
     * @return array<string, array{int, string, array<string, array<string, mixed>>, list<string>}>
     */
    private static function definitions(): array
    {
        $id = ['type' => 'integer', 'description' => 'Nummer des Inhalts'];
        $fields = [
            'name' => ['type' => 'string', 'description' => 'Titel'],
            'description' => ['type' => 'string', 'description' => 'Kurzbeschreibung (HTML)'],
            'content' => ['type' => 'string', 'description' => 'Inhalt (HTML)'],
            'link' => ['type' => 'string', 'description' => 'Download-Adresse (nur bei Downloads)'],
            'sort' => ['type' => 'integer', 'description' => 'Reihenfolge, kleinere Zahl zuerst'],
            'comments' => ['type' => 'boolean', 'description' => 'Kommentare erlaubt'],
            'rate' => ['type' => 'boolean', 'description' => 'Bewertung erlaubt'],
            'showuser' => ['type' => 'boolean', 'description' => 'Verfasser anzeigen'],
        ];

        return [
            'list_structure' => [Tokens::READ, 'Kategorien und ihre Unterkategorien mit Nummern.', [], []],
            'list_items' => [Tokens::READ, 'Inhalte auflisten (ohne Text). Filter: Kategorie, Unterkategorie, Suchwort im Titel, Status.', [
                'cat' => ['type' => 'integer', 'description' => 'Nur diese Kategorie'],
                'subcat' => ['type' => 'integer', 'description' => 'Nur diese Unterkategorie'],
                'query' => ['type' => 'string', 'description' => 'Suchwort im Titel'],
                'status' => ['type' => 'string', 'enum' => ['all', 'published', 'draft'], 'description' => 'Standard: all'],
                'limit' => ['type' => 'integer', 'description' => 'Höchstens 100, Standard 30'],
                'offset' => ['type' => 'integer'],
            ], []],
            'get_item' => [Tokens::READ, 'Ein Inhalt vollständig mit Titel, Beschreibung, Inhalt und Einstellungen. Immer vor dem Ändern lesen.', ['id' => $id], ['id']],
            'create_item' => [Tokens::WRITE, 'Neuen Inhalt anlegen. Er ist zunächst nicht veröffentlicht (publish_item).', [
                'cat' => ['type' => 'integer', 'description' => 'Kategorie'],
                'subcat' => ['type' => 'integer', 'description' => 'Unterkategorie dieser Kategorie'],
                'typ' => ['type' => 'integer', 'enum' => self::CREATABLE_TYPES, 'description' => '0 Standard, 2 Download'],
            ] + $fields, ['name', 'cat', 'subcat']],
            'update_item' => [Tokens::WRITE, 'Felder eines Inhalts ändern; nicht genannte bleiben unverändert. Auch veröffentlichte Inhalte. Die alte Fassung wird gesichert.', [
                'id' => $id,
                'cat' => ['type' => 'integer', 'description' => 'Neue Kategorie (zusammen mit subcat)'],
                'subcat' => ['type' => 'integer', 'description' => 'Neue Unterkategorie'],
            ] + $fields, ['id']],
            'publish_item' => [Tokens::WRITE, 'Inhalt veröffentlichen (sichtbar auf der Website) oder verbergen.', [
                'id' => $id,
                'published' => ['type' => 'boolean', 'description' => 'true veröffentlicht, false verbirgt'],
            ], ['id', 'published']],
            'item_history' => [Tokens::READ, 'Frühere Fassungen und Änderungen eines Inhalts durch diese Schnittstelle.', [
                'id' => $id,
                'limit' => ['type' => 'integer', 'description' => 'Standard 30'],
            ], ['id']],
            'restore_item' => [Tokens::WRITE, 'Eine frühere Fassung (version aus item_history) wiederherstellen. Der jetzige Stand wird zuvor gesichert.', [
                'version' => ['type' => 'integer', 'description' => 'Nummer eines Eintrags aus item_history'],
            ], ['version']],
            'list_images' => [Tokens::READ, 'Bilder, die für Inhalte hochgeladen sind (images/uploads), das jüngste zuerst.', [
                'query' => ['type' => 'string', 'description' => 'Suchwort im Dateinamen'],
                'limit' => ['type' => 'integer', 'description' => 'Standard 50, höchstens 200'],
            ], []],
            'upload_image' => [Tokens::WRITE, 'Bild hochladen (JPEG, PNG, GIF oder WebP, höchstens 8 MB). Es wird auf höchstens '
                . self::MAX_IMAGE_EDGE . ' Pixel Kantenlänge verkleinert und als JPEG gespeichert. Danach mit <img src="images/uploads/NAME" alt="…"> in einen Inhalt einfügen '
                . 'oder mit set_item_image als Titelbild setzen. Vorhandene Bilder werden nie überschrieben.', [
                'filename' => ['type' => 'string', 'description' => 'Dateiname, z. B. konzert.jpg (daraus entsteht der Name)'],
                'data' => ['type' => 'string', 'description' => 'Bild als Base64'],
            ], ['filename', 'data']],
            'set_item_image' => [Tokens::WRITE, 'Ein hochgeladenes Bild (Name aus list_images oder upload_image) als Titelbild eines Inhalts setzen. Ein bisheriges Titelbild wird ersetzt.', [
                'id' => $id,
                'image' => ['type' => 'string', 'description' => 'Dateiname unter images/uploads'],
                'keep_original' => ['type' => 'boolean', 'description' => 'Das Original zusätzlich ablegen'],
            ], ['id', 'image']],
            'list_template_files' => [Tokens::READ, 'Dateien im Template-Ordner (template.html, style.css, …); editable sagt, ob die Werkzeuge sie ändern dürfen.', [], []],
            'get_template_file' => [Tokens::READ, 'Eine Template-Datei lesen (html, css, js, txt). Immer vor dem Ändern lesen.', [
                'name' => ['type' => 'string', 'description' => 'Dateiname, z. B. style.css'],
            ], ['name']],
            'update_template_file' => [self::DESIGN, 'Eine Template-Datei ersetzen oder neu anlegen; content ist der ganze neue Dateiinhalt. Die alte Fassung wird gesichert. '
                . 'template.html muss #content behalten. Eigene Anpassungen gehören in style.css.', [
                'name' => ['type' => 'string', 'description' => 'Dateiname, z. B. style.css'],
                'content' => ['type' => 'string', 'description' => 'Ganzer neuer Dateiinhalt'],
            ], ['name', 'content']],
            'template_history' => [Tokens::READ, 'Änderungen an einer Template-Datei, mit den Nummern gesicherter Fassungen.', [
                'name' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'description' => 'Standard 20'],
            ], ['name']],
            'restore_template_file' => [self::DESIGN, 'Eine frühere Fassung einer Template-Datei wiederherstellen (version aus template_history). Der jetzige Stand wird zuvor gesichert.', [
                'version' => ['type' => 'integer'],
            ], ['version']],
            'top_items' => [Tokens::READ, 'Die meistgelesenen Inhalte der letzten Tage.', [
                'days' => ['type' => 'integer', 'description' => 'Standard 7'],
                'limit' => ['type' => 'integer', 'description' => 'Standard 10'],
            ], []],
        ];
    }

    /**
     * The tools of a token for tools/list: only those it may use.
     *
     * @return list<array<string, mixed>>
     */
    public static function listFor(object $token): array
    {
        $list = [];
        foreach (self::definitions() as $name => [$level, $description, $properties, $required]) {
            if (!self::allowed($token, $level)) {
                continue;
            }
            $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
            if ($required !== []) {
                $schema['required'] = $required;
            }
            $list[] = ['name' => $name, 'description' => $description, 'inputSchema' => $schema];
        }
        return $list;
    }

    /**
     * @param array<mixed> $arguments
     * @throws ToolError
     */
    public static function call(object $token, string $name, array $arguments): mixed
    {
        $definition = self::definitions()[$name] ?? null;
        if ($definition === null) {
            throw new ToolError('Unbekanntes Werkzeug: ' . $name);
        }
        if (!self::allowed($token, $definition[0])) {
            throw new ToolError($definition[0] === self::DESIGN && (int)$token->level >= Tokens::WRITE
                ? 'Dieses Token hat nicht das Recht „Design“ (Template und Stylesheet).'
                : 'Dieses Token darf nur lesen.');
        }

        return match ($name) {
            'list_structure' => self::listStructure(),
            'list_items' => self::listItems($arguments),
            'get_item' => self::getItem(self::int($arguments, 'id', true)),
            'create_item' => self::createItem($token, $arguments),
            'update_item' => self::updateItem($token, 'update_item', self::int($arguments, 'id', true), $arguments),
            'publish_item' => self::publishItem($token, $arguments),
            'item_history' => self::itemHistory($arguments),
            'restore_item' => self::restoreItem($token, self::int($arguments, 'version', true)),
            'list_template_files' => ['files' => Design::files()],
            'get_template_file' => ['name' => self::string($arguments, 'name'), 'content' => Design::read(self::string($arguments, 'name'))],
            'update_template_file' => self::updateTemplateFile($token, $arguments),
            'template_history' => ['name' => self::string($arguments, 'name'), 'history' => Design::history(self::string($arguments, 'name'), self::int($arguments, 'limit') ?: 20)],
            'restore_template_file' => Design::restore($token, self::int($arguments, 'version', true)),
            'list_images' => self::listImages($arguments),
            'upload_image' => self::uploadImage($token, $arguments),
            'set_item_image' => self::setItemImage($token, $arguments),
            'top_items' => self::topItems($arguments),
        };
    }

    // -----------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------

    private static function listStructure(): array
    {
        $subs = [];
        foreach (Db::select('SELECT id, cat, name, available FROM ' . Db::table('subcat') . ' ORDER BY sort, id') as $sub) {
            $subs[(int)$sub->cat][] = ['id' => (int)$sub->id, 'name' => (string)$sub->name, 'published' => (int)$sub->available === 1];
        }
        $categories = [];
        foreach (Db::select('SELECT id, name, available FROM ' . Db::table('cat') . ' ORDER BY sort, id') as $cat) {
            $categories[] = [
                'id' => (int)$cat->id,
                'name' => (string)$cat->name,
                'published' => (int)$cat->available === 1,
                'subcategories' => $subs[(int)$cat->id] ?? [],
            ];
        }
        return ['categories' => $categories];
    }

    /** @param array<mixed> $arguments */
    private static function listItems(array $arguments): array
    {
        $where = ['1 = 1'];
        $params = [];
        foreach (['cat', 'subcat'] as $field) {
            if (self::int($arguments, $field) > 0) {
                $where[] = $field . ' = :' . $field;
                $params[$field] = self::int($arguments, $field);
            }
        }
        $query = self::string($arguments, 'query');
        if ($query !== '') {
            $where[] = 'name LIKE :query ESCAPE \'\\\'';
            $params['query'] = '%' . addcslashes($query, '%_\\') . '%';
        }
        $status = self::string($arguments, 'status');
        if ($status === 'published') {
            $where[] = 'available = 1';
        } elseif ($status === 'draft') {
            $where[] = 'available != 1';
        }

        $limit = max(1, min(100, self::int($arguments, 'limit') ?: 30));
        $offset = max(0, self::int($arguments, 'offset'));
        $total = (int)Db::value('SELECT COUNT(*) FROM ' . Db::table('item') . ' WHERE ' . implode(' AND ', $where), $params);

        $items = [];
        $rows = Db::select(
            'SELECT id, cat, subcat, name, typ, special, available, visible, time_changed, time, '
            . "(content LIKE '%[php]%' OR content LIKE '%[code]%' OR description LIKE '%[php]%' OR description LIKE '%[code]%') AS has_code"
            . ' FROM ' . Db::table('item') . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int)$row->id,
                'name' => (string)$row->name,
                'cat' => (int)$row->cat,
                'subcat' => (int)$row->subcat,
                'type' => (int)$row->typ,
                'special' => (int)$row->special,
                'published' => (int)$row->available === 1,
                'visible' => (int)$row->visible === 1,
                'changed' => self::date((int)($row->time_changed ?: $row->time)),
                'has_code' => (int)$row->has_code === 1,
            ];
        }
        return ['total' => $total, 'items' => $items];
    }

    private static function getItem(int $id): array
    {
        $item = self::item($id);
        $text = (string)$item->description . "\n" . (string)$item->content;
        $cat = (int)$item->cat > 0 ? Db::first('SELECT name FROM ' . Db::table('cat') . ' WHERE id = :id', ['id' => (int)$item->cat]) : null;
        $subcat = (int)$item->subcat > 0 ? Db::first('SELECT name FROM ' . Db::table('subcat') . ' WHERE id = :id', ['id' => (int)$item->subcat]) : null;

        return [
            'id' => (int)$item->id,
            'name' => (string)$item->name,
            'type' => ItemWriter::normalizeType((int)$item->typ),
            'special' => (int)$item->special,
            'cat' => (int)$item->cat,
            'cat_name' => (string)($cat->name ?? ''),
            'subcat' => (int)$item->subcat,
            'subcat_name' => (string)($subcat->name ?? ''),
            'description' => (string)$item->description,
            'content' => (string)$item->content,
            'link' => (string)$item->link,
            'sort' => (int)$item->sort,
            'published' => (int)$item->available === 1,
            'visible' => (int)$item->visible === 1,
            'comments' => (int)$item->comments === 1,
            'rate' => (int)$item->rate === 1,
            'showuser' => (int)$item->showuser === 1,
            'created' => self::date((int)$item->time),
            'changed' => self::date((int)$item->time_changed),
            'has_code' => self::hasCode($text),
            // Which editor of the backend will open it: Quill drops what it does not know
            'editor' => Editor::needsTinymce($text) ? 'tinymce' : 'quill',
            'url' => self::origin() . \Pms\Support\Url::asset('index.php') . '?item=' . (int)$item->id,
        ];
    }

    /** @param array<mixed> $arguments */
    private static function itemHistory(array $arguments): array
    {
        $id = self::int($arguments, 'id', true);
        $entries = [];
        foreach (Tokens::history($id, self::int($arguments, 'limit') ?: 30) as $entry) {
            $entries[] = [
                'version' => (int)$entry->id,
                'time' => self::date((int)$entry->time),
                'tool' => (string)$entry->tool,
                'token' => (string)$entry->token,
                'ok' => (int)$entry->ok === 1,
                'has_code' => (int)$entry->code === 1,
                'message' => (string)$entry->message,
                'restorable' => (int)$entry->restorable === 1,
            ];
        }
        return ['item' => $id, 'history' => $entries];
    }

    /** @param array<mixed> $arguments */
    private static function topItems(array $arguments): array
    {
        $days = max(1, min(365, self::int($arguments, 'days') ?: 7));
        $limit = max(1, min(50, self::int($arguments, 'limit') ?: 10));
        $top = [];
        foreach (Db::select(
            'SELECT i.id, i.name, COUNT(v.id) AS views FROM ' . Db::table('item_views') . ' v JOIN ' . Db::table('item')
            . ' i ON i.id = v.item WHERE v.time >= :since GROUP BY i.id ORDER BY views DESC, i.id LIMIT ' . $limit,
            ['since' => time() - $days * 86400]
        ) as $row) {
            $top[] = ['id' => (int)$row->id, 'name' => (string)$row->name, 'views' => (int)$row->views];
        }
        return ['days' => $days, 'items' => $top];
    }

    /** Does the token may use a tool that needs this level (or the Design right)? */
    private static function allowed(object $token, int $level): bool
    {
        return $level === self::DESIGN ? (int)$token->design === 1 : (int)$token->level >= $level;
    }

    /** @param array<mixed> $arguments */
    private static function updateTemplateFile(object $token, array $arguments): array
    {
        $content = $arguments['content'] ?? null;
        if (!is_string($content)) {
            throw new ToolError('content: Text erwartet.');
        }
        return Design::write($token, 'update_template_file', self::string($arguments, 'name'), $content);
    }

    /** @param array<mixed> $arguments */
    private static function listImages(array $arguments): array
    {
        $query = mb_strtolower(self::string($arguments, 'query'));
        $limit = max(1, min(200, self::int($arguments, 'limit') ?: 50));

        $files = [];
        foreach (glob(self::UPLOAD_DIR . '*') ?: [] as $path) {
            $name = basename($path);
            if (is_file($path) && ($query === '' || str_contains(mb_strtolower($name), $query)) && self::imageExtension($name) !== '') {
                $files[$name] = (int)@filemtime($path);
            }
        }
        arsort($files);

        $images = [];
        foreach (array_slice(array_keys($files), 0, $limit) as $name) {
            $size = @getimagesize(self::UPLOAD_DIR . $name);
            $images[] = [
                'name' => $name,
                'path' => self::UPLOAD_DIR . $name,
                'width' => (int)($size[0] ?? 0),
                'height' => (int)($size[1] ?? 0),
                'kb' => (int)round((int)@filesize(self::UPLOAD_DIR . $name) / 1024),
                'uploaded' => self::date($files[$name]),
            ];
        }
        return ['total' => count($files), 'images' => $images];
    }

    // -----------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------

    /** @param array<mixed> $arguments */
    private static function uploadImage(object $token, array $arguments): array
    {
        $data = $arguments['data'] ?? null;
        if (!is_string($data) || $data === '') {
            throw new ToolError('data: Das Bild als Base64 fehlt.');
        }
        // A data: address is fine too
        $data = (string)preg_replace('/^data:[^,]*,/', '', trim($data));
        if (strlen($data) > self::MAX_IMAGE_BYTES * 4 / 3 + 16) {
            throw new ToolError('Das Bild ist zu groß (höchstens ' . (int)(self::MAX_IMAGE_BYTES / 1_000_000) . ' MB). Bitte vorher verkleinern.');
        }
        $binary = base64_decode($data, true);
        if ($binary === false || $binary === '') {
            throw new ToolError('data: Kein gültiges Base64.');
        }

        $temp = (string)tempnam(sys_get_temp_dir(), 'pms-mcp-');
        try {
            file_put_contents($temp, $binary);
            return self::storeImageFile($token, $temp, self::string($arguments, 'filename'), 'upload_image');
        } finally {
            @unlink($temp);
        }
    }

    /**
     * Stores a picture file for use in content: decoded and encoded anew
     * (nothing of the upload - EXIF, embedded scripts - reaches the site),
     * at most MAX_IMAGE_EDGE pixels, as JPEG, under a name that is free.
     *
     * @param string $file Readable file with the picture
     * @param string $filename The name the sender gave it; the stored name is derived from it
     * @return array<string, mixed>
     * @throws ToolError
     */
    public static function storeImageFile(object $token, string $file, string $filename, string $tool): array
    {
        $image = ImageShrink::load($file);
        if (is_string($image)) {
            throw new ToolError($image);
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, self::MAX_IMAGE_EDGE / max($width, $height));
        if ($scale < 1.0) {
            $scaled = imagescale($image, max(1, (int)round($width * $scale)), -1, IMG_BICUBIC);
            $image = $scaled === false ? $image : $scaled;
        }

        $base = (string)preg_replace('/_+/', '_', trim(link_name((string)pathinfo($filename, PATHINFO_FILENAME)), '_'));
        $base = substr($base === '' ? 'bild' : $base, 0, 60);
        @mkdir(self::UPLOAD_DIR, 0755, true);
        $name = $base . '.jpg';
        for ($counter = 1; file_exists(self::UPLOAD_DIR . $name); $counter++) {
            $name = $base . '_' . $counter . '.jpg';
        }
        if (!imagejpeg($image, self::UPLOAD_DIR . $name, 85)) {
            throw new ToolError('Das Bild ließ sich nicht speichern (ist images/uploads beschreibbar?).');
        }

        Tokens::log($token, $tool, 0, true, 'Bild: ' . $name, false);
        return [
            'name' => $name,
            'path' => self::UPLOAD_DIR . $name,
            'width' => imagesx($image),
            'height' => imagesy($image),
            'kb' => (int)round((int)filesize(self::UPLOAD_DIR . $name) / 1024),
            'html' => '<img src="' . self::UPLOAD_DIR . $name . '" alt="">',
        ];
    }

    /** @param array<mixed> $arguments */
    private static function setItemImage(object $token, array $arguments): array
    {
        $item = self::item(self::int($arguments, 'id', true));
        $name = basename(self::string($arguments, 'image'));
        $extension = self::imageExtension($name);
        if ($name === '' || $extension === '' || !is_file(self::UPLOAD_DIR . $name)) {
            throw new ToolError('image: Dieses Bild gibt es unter images/uploads nicht (list_images zeigt die vorhandenen).');
        }
        self::guardCode($token, 'set_item_image', (int)$item->id, [(string)$item->description, (string)$item->content]);

        Tokens::log($token, 'set_item_image', (int)$item->id, true, 'Titelbild: ' . $name, false, (array)$item);
        ItemWriter::storeImage((int)$item->id, self::UPLOAD_DIR . $name, $extension, ($arguments['keep_original'] ?? false) === true);
        Db::update('item', (int)$item->id, ['time_changed' => time()]);
        return ['id' => (int)$item->id, 'image' => $name, 'hint' => 'Das frühere Titelbild ist ersetzt (nicht wiederherstellbar).'];
    }

    /** Lower-case extension if it is a picture type the site handles, else empty. */
    private static function imageExtension(string $name): string
    {
        $extension = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
        return in_array($extension, EntityImage::supportedTypes(), true) ? $extension : '';
    }

    /** @param array<mixed> $arguments */
    private static function createItem(object $token, array $arguments): array
    {
        $type = array_key_exists('typ', $arguments) ? self::int($arguments, 'typ') : 0;
        if (!in_array($type, self::CREATABLE_TYPES, true)) {
            throw new ToolError('typ: nur 0 (Standard) oder 2 (Download) kann angelegt werden.');
        }
        $cat = self::int($arguments, 'cat', true);
        $subcat = self::int($arguments, 'subcat', true);
        foreach (ItemWriter::validate($type, 0, $cat, $subcat) as $message) {
            throw new ToolError($message . ' (subcat ' . $subcat . ' gehört nicht zu cat ' . $cat . '; list_structure zeigt die Zuordnung.)');
        }

        $data = [
            'cat' => $cat,
            'subcat' => $subcat,
            'typ' => $type,
            'special' => 0,
            'showuser' => 0,
            'rate' => 0,
            'comments' => 0,
            'name' => '',
            'description' => '',
            'content' => '',
            'link' => '',
            'sort' => 1000,
            'user' => (int)$token->user,
            // A new item waits for publish_item
            'available' => 0,
            'visible' => 1,
        ];
        $data = self::changes($arguments, true) + $data;
        if ($data['name'] === '') {
            throw new ToolError('name: Ein Titel ist nötig.');
        }
        self::guardCode($token, 'create_item', 0, [(string)$data['description'], (string)$data['content']]);

        $id = ItemWriter::save(0, $data);
        if ($id <= 0) {
            throw new ToolError('Die Datenbank hat das Speichern abgelehnt: ' . Db::lastError());
        }
        Tokens::log($token, 'create_item', $id, true, 'Angelegt: ' . (string)$data['name'], self::hasCode($data['description'] . $data['content']));
        return ['id' => $id, 'published' => false, 'hint' => 'Noch nicht veröffentlicht: publish_item macht den Inhalt sichtbar.'];
    }

    /**
     * @param array<mixed> $arguments
     * @return array<string, mixed>
     */
    private static function updateItem(object $token, string $tool, int $id, array $arguments): array
    {
        $item = self::item($id);
        $changes = self::changes($arguments, false);

        // A new placement needs a category and a matching subcategory
        if (array_key_exists('cat', $arguments) || array_key_exists('subcat', $arguments)) {
            if (ItemWriter::normalizeType((int)$item->typ) === ItemWriter::TYPE_SPECIAL) {
                throw new ToolError('Eine Spezialseite gehört zu keiner Kategorie.');
            }
            $cat = array_key_exists('cat', $arguments) ? self::int($arguments, 'cat') : (int)$item->cat;
            $subcat = array_key_exists('subcat', $arguments) ? self::int($arguments, 'subcat') : (int)$item->subcat;
            foreach (ItemWriter::validate(0, 0, $cat, $subcat) as $message) {
                throw new ToolError($message . ' (list_structure zeigt die Zuordnung.)');
            }
            $changes['cat'] = $cat;
            $changes['subcat'] = $subcat;
        }

        return self::apply($token, $tool, $item, $changes);
    }

    /** @param array<mixed> $arguments */
    private static function publishItem(object $token, array $arguments): array
    {
        $item = self::item(self::int($arguments, 'id', true));
        $published = $arguments['published'] ?? null;
        if (!is_bool($published)) {
            throw new ToolError('published: true oder false angeben.');
        }
        return self::apply($token, 'publish_item', $item, $published ? ['available' => 1, 'visible' => 1] : ['available' => 0]);
    }

    private static function restoreItem(object $token, int $version): array
    {
        $entry = Db::first('SELECT * FROM ' . Db::table(Tokens::LOG) . " WHERE id = :id AND snapshot != ''", ['id' => $version]);
        $snapshot = $entry === null ? null : json_decode((string)$entry->snapshot, true);
        if (!is_array($snapshot)) {
            throw new ToolError('Zu dieser Nummer gibt es keine gesicherte Fassung.');
        }
        $item = self::item((int)$entry->item);

        $changes = [];
        foreach ([...self::TEXT_FIELDS, ...self::INT_FIELDS, ...self::FLAG_FIELDS, 'cat', 'subcat'] as $field) {
            if (array_key_exists($field, $snapshot)) {
                $changes[$field] = is_string($snapshot[$field]) ? $snapshot[$field] : (int)$snapshot[$field];
            }
        }
        // The placement may have been removed since
        if (ItemWriter::normalizeType((int)$item->typ) !== ItemWriter::TYPE_SPECIAL
            && !ItemWriter::placementIsValid((int)($changes['cat'] ?? 0), (int)($changes['subcat'] ?? 0))) {
            unset($changes['cat'], $changes['subcat']);
        }
        // The old text may hold code the token may not write either
        self::guardCode($token, 'restore_item', (int)$item->id, [(string)($changes['description'] ?? ''), (string)($changes['content'] ?? '')]);

        return self::apply($token, 'restore_item', $item, $changes);
    }

    /**
     * Saves changes to an item: guards code, keeps the old version, logs.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function apply(object $token, string $tool, object $item, array $changes): array
    {
        $id = (int)$item->id;
        $before = (array)$item;

        // What is there and what will be there: either may hold code
        $after = array_merge($before, $changes);
        self::guardCode($token, $tool, $id, [
            (string)$before['description'], (string)$before['content'], (string)$after['description'], (string)$after['content'],
        ]);

        $changed = [];
        foreach ($changes as $field => $value) {
            if ((string)$before[$field] !== (string)$value) {
                $changed[$field] = $value;
            }
        }
        if ($changed === []) {
            return ['id' => $id, 'changed' => [], 'hint' => 'Nichts geändert: die Werte sind schon so.'];
        }

        // Keep the version first: a log entry exists even if the save fails
        $entry = Tokens::log($token, $tool, $id, true, 'Geändert: ' . implode(', ', array_keys($changed)),
            self::hasCode((string)$before['description'] . (string)$before['content'] . (string)$after['description'] . (string)$after['content']),
            $before);
        if (ItemWriter::save($id, $changed) !== $id) {
            Db::update(Tokens::LOG, $entry, ['ok' => 0, 'message' => 'Speichern fehlgeschlagen: ' . Db::lastError()]);
            throw new ToolError('Die Datenbank hat das Speichern abgelehnt: ' . Db::lastError());
        }
        return ['id' => $id, 'changed' => array_keys($changed), 'version' => $entry, 'hint' => 'Die frühere Fassung ist als version ' . $entry . ' gesichert (restore_item).'];
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * The text, number and flag fields given in the arguments, checked.
     *
     * @param array<mixed> $arguments
     * @return array<string, mixed>
     */
    private static function changes(array $arguments, bool $creating): array
    {
        $limits = ['name' => self::MAX_NAME, 'description' => self::MAX_DESCRIPTION, 'content' => self::MAX_CONTENT, 'link' => self::MAX_LINK];
        $changes = [];
        foreach (self::TEXT_FIELDS as $field) {
            if (!array_key_exists($field, $arguments)) {
                continue;
            }
            $value = $arguments[$field];
            if (!is_string($value)) {
                throw new ToolError($field . ': Text erwartet.');
            }
            if (strlen($value) > $limits[$field]) {
                throw new ToolError($field . ': zu lang (höchstens ' . $limits[$field] . ' Zeichen).');
            }
            if ($field === 'name') {
                $value = trim($value);
                if ($value === '') {
                    throw new ToolError('name: Ein Titel ist nötig.');
                }
            }
            if ($field === 'link' && preg_match('/^\s*(javascript|data|vbscript):/i', $value) === 1) {
                throw new ToolError('link: Diese Art von Adresse ist nicht erlaubt.');
            }
            $changes[$field] = $value;
        }
        foreach (self::INT_FIELDS as $field) {
            if (array_key_exists($field, $arguments)) {
                $changes[$field] = self::int($arguments, $field);
            }
        }
        foreach (self::FLAG_FIELDS as $field) {
            if (!array_key_exists($field, $arguments)) {
                continue;
            }
            if (!is_bool($arguments[$field])) {
                throw new ToolError($field . ': true oder false erwartet.');
            }
            // A new item stays hidden until publish_item, whatever is asked here
            if ($creating && $field === 'available') {
                continue;
            }
            $changes[$field] = $arguments[$field] ? 1 : 0;
        }
        return $changes;
    }

    /**
     * Refuses to touch [php]/[code] text with a token that may not.
     *
     * @param list<string> $texts Everything that is there or will be there
     * @throws ToolError
     */
    private static function guardCode(object $token, string $tool, int $item, array $texts): void
    {
        if ((int)$token->level >= Tokens::CODE || !self::hasCode(implode("\n", $texts))) {
            return;
        }
        $message = 'Der Inhalt enthält [php]- oder [code]-Blöcke. Dafür braucht das Token die Berechtigung „Schreiben mit Code“.';
        Tokens::log($token, $tool, $item, false, $message, true);
        throw new ToolError($message);
    }

    public static function hasCode(string $text): bool
    {
        return preg_match('/\[(php|code)\]/i', $text) === 1;
    }

    private static function item(int $id): object
    {
        $item = Db::first('SELECT * FROM ' . Db::table('item') . ' WHERE id = :id', ['id' => $id]);
        if ($item === null) {
            throw new ToolError('Es gibt keinen Inhalt mit der Nummer ' . $id . '.');
        }
        return $item;
    }

    /** @param array<mixed> $arguments */
    private static function int(array $arguments, string $key, bool $required = false): int
    {
        if (!array_key_exists($key, $arguments)) {
            if ($required) {
                throw new ToolError($key . ': fehlt.');
            }
            return 0;
        }
        $value = $arguments[$key];
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d{1,9}$/', $value) === 1)) {
            return (int)$value;
        }
        throw new ToolError($key . ': ganze Zahl erwartet.');
    }

    /** @param array<mixed> $arguments */
    private static function string(array $arguments, string $key): string
    {
        return is_string($arguments[$key] ?? null) ? trim($arguments[$key]) : '';
    }

    private static function date(int $time): string
    {
        return $time > 0 ? date('Y-m-d H:i', $time) : '';
    }

    private static function origin(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        return ($https ? 'https://' : 'http://') . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
}
