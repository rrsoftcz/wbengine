<?php
namespace Wbengine\Analytics;

use Wbengine\Config;

/**
 * Counting from the page ("analytics.counting": "script" or "image"). The server writes what the page
 * contains (the page, its articles and boxes) into the page as a signed token. Once the page is shown,
 * the browser sends the token back: a small script with navigator.sendBeacon, or an image request for a
 * site without scripts. Clients that only download the HTML, the scrapers, never send it.
 * The token names content, never the request, so a page in the page cache carries a valid one.
 */
final class Beacon
{
    /** With the slash: the usual WBengine rewrite adds one with a 301, which turns a POST into a GET without its body. */
    public const PATH = '/_wbe/count/';
    public const SCRIPT_PATH = '/_wbe/count.js';
    private const MAX_TOKEN = 6000;
    private const TYPES = ['page' => 'p', 'article' => 'a', 'box' => 'b'];
    /** A transparent 1x1 GIF, the answer to an image request. */
    private const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    /** The script of "script" counting. It waits until the page is shown: a prerendered or hidden page is not a view. */
    public const SCRIPT = <<<'JS'
(function (s) {
    var t = s && s.getAttribute('data-wbe-count');
    if (!t || !navigator.sendBeacon) { return; }
    function send() {
        if (document.prerendering || document.visibilityState !== 'visible') { return false; }
        navigator.sendBeacon('/_wbe/count/', t);
        return true;
    }
    function wait() {
        if (send()) {
            document.removeEventListener('visibilitychange', wait);
            document.removeEventListener('prerenderingchange', wait);
        }
    }
    if (!send()) {
        document.addEventListener('visibilitychange', wait);
        document.addEventListener('prerenderingchange', wait);
    }
})(document.currentScript);
JS;

    /** The HTML that reports the view, or '' when there is nothing to report. */
    public static function snippet(array $events, string $mode): string
    {
        $token = self::token($events);
        if (null === $token) { return ''; }
        return 'image' === $mode
            ? '<img src="' . self::PATH . '?t=' . $token . '" alt="" width="1" height="1" hidden>'
            : '<script src="' . self::SCRIPT_PATH . '" data-wbe-count="' . $token . '" defer></script>';
    }

    /** Put the snippet in front of the last </body>. A page without one is left as it is. */
    public static function inject(string $html, array $events, string $mode): string
    {
        $at = strripos($html, '</body>');
        if (false === $at) { return $html; }
        $snippet = self::snippet($events, $mode);
        return '' === $snippet ? $html : substr($html, 0, $at) . $snippet . substr($html, $at);
    }

    /** The signed token of the tracker metadata: the page first, then its articles and boxes. */
    public static function token(array $events): ?string
    {
        $locale = '';
        $list = [];
        foreach ($events as $event) {
            if (!is_array($event) || !isset(self::TYPES[$event['entity_type'] ?? ''])) { continue; }
            if ('page' === $event['entity_type']) { $locale = (string) ($event['locale'] ?? ''); }
            $list[] = [(int) ($event['site_id'] ?? 0), self::TYPES[$event['entity_type']], (int) ($event['entity_id'] ?? 0), max(1, (int) ($event['views'] ?? 1))];
        }
        if (!$list || 'p' !== $list[0][1]) { return null; }
        $body = self::encode((string) json_encode(['l' => $locale, 'e' => $list]));
        $token = $body . '.' . self::encode(self::signature($body));
        return strlen($token) > self::MAX_TOKEN ? null : $token;
    }

    /** The tracker metadata of a valid token, or null for a forged, damaged or foreign one. */
    public static function events(string $token): ?array
    {
        if (strlen($token) > self::MAX_TOKEN || !preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/D', $token, $parts)) { return null; }
        if (!hash_equals(self::encode(self::signature($parts[1])), $parts[2])) { return null; }
        $data = json_decode((string) self::decode($parts[1]), true);
        if (!is_array($data) || !is_string($data['l'] ?? null) || !is_array($data['e'] ?? null)) { return null; }
        $types = array_flip(self::TYPES);
        $events = [];
        foreach ($data['e'] as $entry) {
            if (!is_array($entry) || 4 !== count($entry) || !isset($types[$entry[1] ?? ''])) { return null; }
            $events[] = ['site_id' => (int) $entry[0], 'entity_type' => $types[$entry[1]], 'entity_id' => (int) $entry[2], 'views' => (int) $entry[3], 'locale' => Schema::cleanLocale($data['l'])];
        }
        return $events ?: null;
    }

    /**
     * Answer the counting requests. Returns false for any other request, and for all of them while the
     * site counts on the server: they then get the site's ordinary "not found".
     */
    public static function dispatch(): bool
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if ('/_wbe/count' === $path) { $path = self::PATH; }
        if ((self::PATH !== $path && self::SCRIPT_PATH !== $path) || !Counting::fromPage()) { return false; }
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        header('X-Robots-Tag: noindex', true);
        if (self::SCRIPT_PATH === $path) {
            if ('GET' !== $method && 'HEAD' !== $method) { return self::status(405, 'GET, HEAD'); }
            header('Content-Type: text/javascript; charset=UTF-8', true);
            header('Cache-Control: public, max-age=86400', true);
            if ('GET' === $method) { echo self::SCRIPT; }
            return true;
        }
        header('Cache-Control: no-store', true);
        if ('POST' === $method) {
            $token = (string) file_get_contents('php://input', false, null, 0, self::MAX_TOKEN + 1);
            self::count($token);
            return self::status(204);
        }
        if ('GET' === $method) {
            $token = $_GET['t'] ?? '';
            self::count(is_string($token) ? $token : '');
            header('Content-Type: image/gif', true);
            echo base64_decode(self::PIXEL);
            return true;
        }
        return self::status(405, 'GET, POST');
    }

    private static function count(string $token): void
    {
        if (Bots::isBotRequest()) { return; }
        $events = self::events(trim($token));
        if (null === $events) { return; }
        Tracker::flushMetadata($events, null, Counting::visitor());
    }

    private static function status(int $code, ?string $allow = null): bool
    {
        http_response_code($code);
        if (null !== $allow) { header('Allow: ' . $allow, true); }
        return true;
    }

    /** The signing key: "analytics.signingKey", or one derived from the database credentials, which are secret too. */
    private static function signature(string $body): string
    {
        $key = Config::getAnalyticsSettings()['signingKey'] ?? null;
        if (null === $key) {
            $db = is_object(Config::$config) ? (Config::$config->dbAdapterDefinition ?? null) : null;
            $key = hash('sha256', 'wbengine-analytics-count|' . json_encode($db), true);
        }
        return substr(hash_hmac('sha256', $body, $key, true), 0, 16);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string|false
    {
        return base64_decode(strtr($text, '-_', '+/'), true);
    }
}
