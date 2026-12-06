<?php

namespace Pms\Module;

use Pms\Data\Db;

/**
 * Which moderators may maintain which modules.
 *
 * Administrators see every module anyway. A moderator with at least one
 * module here may log into the backend and sees nothing but those modules
 * (see Support\Auth::isModuleUser()). Only enabled modules count: a
 * disabled module's rights stay stored but grant nothing.
 */
final class Access
{
    public const TABLE = 'module_access';

    /** For sites from before this table; init() creates it on start. */
    public static function ensureTable(): void
    {
        Db::execute(
            'CREATE TABLE IF NOT EXISTS ' . Db::table(self::TABLE)
            . ' (user INTEGER NOT NULL, module TEXT NOT NULL, PRIMARY KEY (user, module))'
        );
    }

    /**
     * Enabled modules with a backend area that this user may maintain.
     *
     * @return list<string>
     */
    public static function modulesOf(int $user): array
    {
        if ($user <= 0) {
            return [];
        }
        $rows = Db::select('SELECT module FROM ' . Db::table(self::TABLE) . ' WHERE user = :user', ['user' => $user]);
        $granted = array_map(static fn(object $row): string => (string)$row->module, $rows);

        $result = [];
        foreach (Registry::active() as $id => $manifest) {
            if ($manifest->controller !== '' && in_array((string)$id, $granted, true)) {
                $result[] = (string)$id;
            }
        }
        return $result;
    }

    /**
     * Replaces the rights of a user; unknown modules are dropped.
     *
     * @param list<string> $modules
     */
    public static function set(int $user, array $modules): void
    {
        self::ensureTable();
        Db::execute('DELETE FROM ' . Db::table(self::TABLE) . ' WHERE user = :user', ['user' => $user]);
        foreach (array_unique($modules) as $module) {
            if (Registry::validId($module) && Registry::find($module) !== null) {
                Db::execute(
                    'INSERT INTO ' . Db::table(self::TABLE) . ' (user, module) VALUES (:user, :module)',
                    ['user' => $user, 'module' => $module]
                );
            }
        }
    }

    public static function forget(int $user): void
    {
        Db::execute('DELETE FROM ' . Db::table(self::TABLE) . ' WHERE user = :user', ['user' => $user]);
    }
}
