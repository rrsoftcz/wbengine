<?php
namespace Wbengine\Analytics;

use Wbengine\Db;

/**
 * Daily visitors without cookies and without storing who they are. A visitor is a one-way fingerprint of
 * the client address and browser name, keyed with a random secret of the day. When a day begins, the
 * secrets and fingerprints of the days before are deleted: nobody can then recompute or link them.
 * A visitor is counted once a day, under the language of the first page they saw that day.
 */
final class Visitors
{
    /** Count the visitor of this request. Runs inside the caller's transaction. */
    public static function count(string $day, string $locale, string $address, string $userAgent): void
    {
        if ('' === $address || !Schema::hasVisitors()) { return; }
        $salt = self::salt($day);
        $fingerprint = substr(hash_hmac('sha256', $address . "\n" . $userAgent, $salt), 0, 32);
        Db::query('INSERT IGNORE INTO cms_analytics_seen (day, fingerprint) VALUES (?, ?)', [$day, $fingerprint]);
        if (1 !== (int) Db::getAffected()) { return; }
        Db::query('INSERT INTO cms_analytics_visitors (day, locale, visitors) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE visitors = visitors + 1', [$day, Schema::cleanLocale($locale)]);
        Db::query('UPDATE cms_analytics_meta SET visitors = visitors + 1 WHERE id = 1');
    }

    /** The secret of the day, created by the first visit of the day, which also forgets the days before. */
    private static function salt(string $day): string
    {
        Db::query('INSERT IGNORE INTO cms_analytics_salt (day, salt) VALUES (?, ?)', [$day, bin2hex(random_bytes(32))]);
        if (1 === (int) Db::getAffected()) {
            Db::query('DELETE FROM cms_analytics_salt WHERE day < ?', [$day]);
            Db::query('DELETE FROM cms_analytics_seen WHERE day < ?', [$day]);
        }
        $row = Db::fetchAssoc('SELECT salt FROM cms_analytics_salt WHERE day = ?', [$day]);
        if (!is_array($row) || !is_string($row['salt'] ?? null)) { throw new \RuntimeException('The visitor secret of the day is missing.'); }
        return $row['salt'];
    }
}
