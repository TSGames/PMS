<?php

namespace Pms\Modules\Mcp;

use Pms\Data\Db;

/**
 * The template files of the site: template.html, style.css and friends in
 * /var/template (served at template_files/).
 *
 * Only plain files directly in that folder with an editable extension can
 * be read or written; no sub folders, no "..". Every change keeps the old
 * file content in the log (restore), and the file is replaced atomically so
 * that a visitor never gets half a file. template.html must keep its
 * #content, else the site would show no content at all.
 */
final class Design
{
    /** Extensions of files the tools may touch. */
    private const EDITABLE = ['html', 'css', 'js', 'txt'];

    private const MAX_BYTES = 500_000;

    public static function directory(): string
    {
        return rtrim((string)(getenv('PMS_TEMPLATE_DIR') ?: '/var/template'), '/') . '/';
    }

    /**
     * @return list<array{name: string, bytes: int, changed: string, editable: bool}>
     */
    public static function files(): array
    {
        $files = [];
        foreach (glob(self::directory() . '*') ?: [] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $files[] = [
                'name' => basename($path),
                'bytes' => (int)filesize($path),
                'changed' => date('Y-m-d H:i', (int)filemtime($path)),
                'editable' => self::editable(basename($path)),
            ];
        }
        return $files;
    }

    /** @throws ToolError */
    public static function read(string $name): string
    {
        $path = self::path($name);
        if (!is_file($path)) {
            throw new ToolError('Die Datei ' . $name . ' gibt es nicht (list_template_files zeigt die vorhandenen).');
        }
        return (string)file_get_contents($path);
    }

    /**
     * Replaces (or creates) a file.
     *
     * @return array<string, mixed>
     * @throws ToolError
     */
    public static function write(object $token, string $tool, string $name, string $content): array
    {
        $path = self::path($name);
        $existed = is_file($path);
        $before = $existed ? (string)file_get_contents($path) : '';

        if (strlen($content) > self::MAX_BYTES) {
            throw new ToolError('Die Datei ist zu groß (höchstens ' . self::MAX_BYTES . ' Zeichen).');
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new ToolError('Die Datei muss UTF-8 sein.');
        }
        if ($name === 'template.html' && !str_contains($content, '#content')) {
            throw new ToolError('template.html muss den Platzhalter #content enthalten, sonst zeigt die Website keine Inhalte.');
        }

        // [php] in a template runs on every page: same rule as for content
        $code = Tools::hasCode($before) || Tools::hasCode($content);
        if ($code && (int)$token->level < Tokens::CODE) {
            $message = 'Die Datei enthält [php]- oder [code]-Blöcke. Dafür braucht das Token die Berechtigung „Schreiben mit Code“.';
            Tokens::log($token, $tool, 0, false, 'Datei: ' . $name, true);
            throw new ToolError($message);
        }

        if ($existed && $before === $content) {
            return ['file' => $name, 'changed' => false, 'hint' => 'Nichts geändert: der Inhalt ist schon so.'];
        }

        // Keep the old version first: the entry exists even if writing fails
        $version = Tokens::log($token, $tool, 0, true, 'Datei: ' . $name, $code, ['file' => $name, 'existed' => $existed, 'content' => $before]);

        $temporary = self::directory() . '.' . $name . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, $content) === false) {
            Db::update(Tokens::LOG, $version, ['ok' => 0, 'message' => 'Datei: ' . $name . ' (nicht beschreibbar)']);
            throw new ToolError('Die Datei ließ sich nicht schreiben: der Template-Ordner ist für den Webserver nicht beschreibbar.');
        }
        @chmod($temporary, $existed ? ((int)fileperms($path) & 0777) : 0644);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            Db::update(Tokens::LOG, $version, ['ok' => 0, 'message' => 'Datei: ' . $name . ' (nicht ersetzbar)']);
            throw new ToolError('Die Datei ließ sich nicht ersetzen (Rechte des Ordners?).');
        }

        return [
            'file' => $name,
            'changed' => true,
            'created' => !$existed,
            'version' => $version,
            'hint' => $existed ? 'Die frühere Fassung ist als version ' . $version . ' gesichert (restore_template_file).' : 'Neue Datei angelegt.',
        ];
    }

    /**
     * Changes and refusals of the template files, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function history(string $name, int $limit): array
    {
        self::path($name);
        $entries = [];
        foreach (Db::select(
            'SELECT l.id, l.time, l.tool, l.ok, l.code, l.snapshot != \'\' AS restorable, t.name AS token FROM ' . Db::table(Tokens::LOG)
            . ' l LEFT JOIN ' . Db::table(Tokens::TOKEN) . ' t ON t.id = l.token'
            . ' WHERE l.message LIKE :message ESCAPE \'\\\' AND l.tool IN (\'update_template_file\', \'restore_template_file\')'
            . ' ORDER BY l.id DESC LIMIT ' . max(1, min(100, $limit)),
            ['message' => addcslashes('Datei: ' . $name, '%_\\') . '%']
        ) as $entry) {
            $entries[] = [
                'version' => (int)$entry->id,
                'time' => date('Y-m-d H:i', (int)$entry->time),
                'tool' => (string)$entry->tool,
                'token' => (string)$entry->token,
                'ok' => (int)$entry->ok === 1,
                'restorable' => (int)$entry->restorable === 1,
            ];
        }
        return $entries;
    }

    /**
     * Puts a file back as it was before the logged change.
     *
     * @return array<string, mixed>
     * @throws ToolError
     */
    public static function restore(object $token, int $version): array
    {
        $entry = Db::first(
            'SELECT * FROM ' . Db::table(Tokens::LOG) . " WHERE id = :id AND snapshot != '' AND tool IN ('update_template_file', 'restore_template_file')",
            ['id' => $version]
        );
        $snapshot = $entry === null ? null : json_decode((string)$entry->snapshot, true);
        if (!is_array($snapshot) || !is_string($snapshot['file'] ?? null) || !is_string($snapshot['content'] ?? null)) {
            throw new ToolError('Zu dieser Nummer gibt es keine gesicherte Fassung einer Template-Datei.');
        }
        if (($snapshot['existed'] ?? true) !== true) {
            throw new ToolError('Die Datei wurde mit dieser Änderung neu angelegt, es gibt keinen früheren Stand. Sie lässt sich nur überschreiben.');
        }
        return self::write($token, 'restore_template_file', $snapshot['file'], $snapshot['content']);
    }

    private static function editable(string $name): bool
    {
        return in_array(strtolower((string)pathinfo($name, PATHINFO_EXTENSION)), self::EDITABLE, true);
    }

    /** @throws ToolError */
    private static function path(string $name): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) !== 1 || str_contains($name, '..') || !self::editable($name)) {
            throw new ToolError('Ungültiger Dateiname: erlaubt sind Dateien direkt im Template-Ordner mit der Endung ' . implode(', ', self::EDITABLE) . '.');
        }
        return self::directory() . $name;
    }
}
