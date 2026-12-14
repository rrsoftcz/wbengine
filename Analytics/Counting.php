<?php
namespace Wbengine\Analytics;

use Wbengine\Application\Env\RequestContext;
use Wbengine\Config;

/** Where and for whom a view is counted: the "analytics.counting" setting and the declared bots. */
final class Counting
{
    /** "server", "script" or "image". A broken configuration counts as before: on the server. */
    public static function mode(): string
    {
        try {
            $settings = Config::getAnalyticsSettings();
            return $settings['enabled'] ? $settings['counting'] : 'server';
        } catch (\Throwable) {
            return 'server';
        }
    }

    /** True when the page reports its own view from the browser (script or image). */
    public static function fromPage(): bool
    {
        return 'server' !== self::mode();
    }

    /**
     * Whether this request counts views on the server: the "server" mode and a client that is not a declared bot.
     * The page is built the same for everyone either way, because the page cache shares what it stores.
     */
    public static function onServer(): bool
    {
        return !self::fromPage() && !Bots::isBotRequest();
    }

    /** The visitor of this request for the daily visitor count: the client address and browser name. */
    public static function visitor(?RequestContext $context = null): ?array
    {
        try { $address = ($context ?? new RequestContext())->getClientIp(); }
        catch (\Throwable) { return null; }
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        return '' === $address ? null : ['address' => $address, 'userAgent' => is_string($agent) ? substr($agent, 0, 512) : ''];
    }
}
