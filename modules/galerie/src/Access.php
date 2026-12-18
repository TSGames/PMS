<?php

namespace Pms\Modules\Galerie;

use Pms\Data\Db;
use Pms\Support\Auth;
use Pms\Support\Url;

/**
 * The shared access code for internal albums.
 *
 * Whoever enters the code (or opens the QR link) gets a cookie for a year.
 * The cookie holds an HMAC with a random secret; a new code replaces the
 * secret, so every earlier access ends at once. Logged-in backend users
 * always see internal albums.
 *
 * The code is stored readable on purpose: it is one code for a group, and
 * the backend shows it with link and QR code for printing at any time.
 */
final class Access
{
    public const COOKIE = 'pms_galerie';

    /** Failed attempts per address and hour before entries are refused. */
    public const MAX_ATTEMPTS = 10;

    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public static function code(): string
    {
        return Albums::setting('code');
    }

    public static function canSeeInternal(): bool
    {
        // Administrators and moderators who may maintain the gallery
        if (self::mayMaintain()) {
            return true;
        }
        $secret = Albums::setting('secret');
        $cookie = $_COOKIE[self::COOKIE] ?? '';

        return self::code() !== '' && $secret !== '' && is_string($cookie)
            && hash_equals(self::token($secret), $cookie);
    }

    /**
     * May the logged-in user maintain the gallery? Module rights for
     * moderators came with a later PMS core; on an older one (Docker image
     * not updated yet) only administrators count - calling the missing
     * method broke every page with internal albums.
     */
    public static function mayMaintain(): bool
    {
        return method_exists(Auth::class, 'mayUseModule') ? Auth::mayUseModule('galerie') : Auth::isLoggedIn();
    }

    /** Sets a new code; every cookie handed out so far stops working. */
    public static function setCode(string $code): void
    {
        Albums::setSetting('code', $code);
        Albums::setSetting('secret', bin2hex(random_bytes(32)));
    }

    /** A code that is easy to type: 8 characters without 0/o, 1/l/i. */
    public static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        return $code;
    }

    /** Codes are compared without case and spaces (typed from paper). */
    public static function normalize(string $code): string
    {
        return strtolower((string)preg_replace('/\s+/', '', $code));
    }

    /**
     * Checks an entered code and grants access by cookie.
     *
     * @return string Empty on success, otherwise a message
     */
    public static function grant(string $entered, string $ip): string
    {
        // Only a keyed hash of the address is kept, and only for an hour
        $ip = hash_hmac('sha256', $ip, Albums::setting('secret') ?: 'pms-galerie');
        Db::execute('DELETE FROM ' . Db::table(Albums::ATTEMPT) . ' WHERE time < :time', ['time' => time() - 3600]);
        $attempts = (int)Db::value(
            'SELECT COUNT(*) FROM ' . Db::table(Albums::ATTEMPT) . ' WHERE ip = :ip',
            ['ip' => $ip]
        );
        if ($attempts >= self::MAX_ATTEMPTS) {
            return 'Zu viele Versuche. Bitte in einer Stunde erneut probieren.';
        }

        $code = self::code();
        if ($code === '' || !hash_equals(self::normalize($code), self::normalize($entered))) {
            Db::execute(
                'INSERT INTO ' . Db::table(Albums::ATTEMPT) . ' (ip, time) VALUES (:ip, :time)',
                ['ip' => $ip, 'time' => time()]
            );
            return 'Der Zugangscode stimmt nicht.';
        }

        self::setCookie(self::token(Albums::setting('secret')));
        return '';
    }

    private static function setCookie(string $value): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => time() + 365 * 86400,
            'path' => Url::base() . '/',
            'secure' => self::https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * The value the browser may keep (localStorage) to get the cookie back
     * when it was lost, e.g. in an installed web app or after the browser
     * cleaned up. It is the cookie value: it only opens internal albums and
     * stops working when the code is changed.
     */
    public static function currentToken(): string
    {
        $secret = Albums::setting('secret');
        return self::code() !== '' && $secret !== '' ? self::token($secret) : '';
    }

    /**
     * Sets the cookie again for a token kept in the browser.
     *
     * @return bool False if the token is outdated (code was changed)
     */
    public static function restore(string $token): bool
    {
        $current = self::currentToken();
        if ($current === '' || !hash_equals($current, $token)) {
            return false;
        }
        self::setCookie($current);
        return true;
    }

    /** Ends the access of this browser. */
    public static function revoke(): void
    {
        setcookie(self::COOKIE, '', [
            'expires' => time() - 3600,
            'path' => Url::base() . '/',
            'secure' => self::https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Absolute address of the QR link (opens access, then the gallery page). */
    public static function link(string $code): string
    {
        return self::origin() . \Pms\Module\Registry::endpointUrl('galerie', 'zugang', ['code' => $code]);
    }

    public static function origin(): string
    {
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return (self::https() ? 'https://' : 'http://') . $host;
    }

    private static function token(string $secret): string
    {
        return hash_hmac('sha256', 'galerie-zugang', $secret);
    }

    private static function https(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }
}
