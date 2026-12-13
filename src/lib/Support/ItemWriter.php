<?php

namespace Pms\Support;

use Pms\Data\Db;

/**
 * Stores a content item: the rules shared by the backend form and every
 * other way of writing content (e.g. the MCP module).
 *
 * The callers prepare the field values from their own input; this class
 * decides what is a valid placement and sets the bookkeeping fields.
 */
final class ItemWriter
{
    /** The former type "News": it is gone, existing rows still carry the number. */
    public const TYPE_NEWS_ALT = 1;
    public const TYPE_DOWNLOAD = 2;
    public const TYPE_SPECIAL = 3;

    /** The former type "News" counts as standard. */
    public static function normalizeType(int $type): int
    {
        return $type === self::TYPE_NEWS_ALT ? 0 : $type;
    }

    /** Does the subcategory belong to the category? */
    public static function placementIsValid(int $cat, int $subcat): bool
    {
        if ($cat <= 0 || $subcat <= 0) {
            return false;
        }

        return Db::first(
            'SELECT id FROM ' . Db::table('subcat') . ' WHERE id = :id AND cat = :cat',
            ['id' => $subcat, 'cat' => $cat]
        ) !== null;
    }

    /**
     * Checks type, special kind and placement.
     *
     * @return array<string, string> Field => message; empty when valid
     */
    public static function validate(int $type, int $special, int $cat, int $subcat): array
    {
        if ($type === self::TYPE_SPECIAL) {
            return $special > 0 ? [] : ['typ2' => 'Bitte wählen Sie die Art des Spezialinhalts.'];
        }

        return self::placementIsValid($cat, $subcat)
            ? []
            : ['subcat' => 'Bitte wählen Sie eine Unterkategorie dieser Kategorie.'];
    }

    /**
     * Inserts or updates an item.
     *
     * @param int $id 0 creates a new item
     * @param array<string, mixed> $data Columns of the item table (cat, subcat, name, typ, special, ...);
     *     a special page belongs to no category, which is enforced here
     * @param int|null $customTime Creation time to set instead of "now" (a new item) or "unchanged" (an update)
     * @param bool $deleteImage Remove the title image of an existing item
     * @return int The id, 0 when the database refused
     */
    public static function save(int $id, array $data, ?int $customTime = null, bool $deleteImage = false): int
    {
        if ((int)($data['typ'] ?? 0) === self::TYPE_SPECIAL) {
            $data['cat'] = 0;
            $data['subcat'] = 0;
            // One special page per kind
            if ((int)($data['special'] ?? 0) > 0) {
                Db::execute(
                    'UPDATE ' . Db::table('item') . ' SET special = 0 WHERE special = :special AND id != :id',
                    ['special' => (int)$data['special'], 'id' => $id]
                );
            }
        }

        if ($id > 0) {
            $data['time_changed'] = time();
            if ($customTime !== null) {
                $data['time'] = $customTime;
            }
            if ($deleteImage) {
                del_contentimg('item', $id, (string)from_db('item', $id, 'image'));
                $data['image'] = '';
            }
            return Db::update('item', $id, $data) ? $id : 0;
        }

        $data['time'] = $customTime ?? time();
        $data['image'] = '';
        return Db::insert('item', $data);
    }

    /**
     * Makes a picture the title image of an item: thumbnail (256x256),
     * large version (640x480) and optionally the unchanged original. An
     * earlier title image is replaced.
     *
     * @param string $source Readable image file (an upload or a file in images/uploads)
     * @param string $extension Lower-case extension, one of EntityImage::supportedTypes()
     */
    public static function storeImage(int $id, string $source, string $extension, bool $keepFull = false): void
    {
        del_contentimg('item', $id, (string)from_db('item', $id, 'image'));

        $path = ($GLOBALS['image_path'] ?? 'images/') . 'item/';
        @mkdir($path, 0755, true);

        $thumb = $path . $id . '.' . $extension;
        @copy($source, $thumb);
        create_img($thumb, 256, 256);

        $large = $path . $id . '_large.' . $extension;
        @copy($source, $large);
        create_img($large, 640, 480);

        if ($keepFull) {
            @copy($source, $path . $id . '_full.' . $extension);
        }

        Db::update('item', $id, ['image' => $extension]);
    }
}
