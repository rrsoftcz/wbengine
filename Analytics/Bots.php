<?php
namespace Wbengine\Analytics;

/**
 * Clients that say what they are: search engines, SEO tools, AI agents, scanners, scripts and monitors.
 * A client that pretends to be a browser is not caught here: counting from the page ("script" or "image")
 * leaves those out, because they never run the page's script or load its images.
 */
final class Bots
{
    private const PATTERN = '/bot\b|bot[\/;_-]|crawl|spider|slurp|scrap|archiver|indexer|fetcher|monitor|uptime|pingdom|statuscake|checker|scanner|scan\b|probe|preview|headless|phantomjs|puppeteer|playwright|selenium|lighthouse|pagespeed|gtmetrix|curl\/|wget\/|httpie|python|aiohttp|httpx|go-http|java\/|okhttp|apache-httpclient|libwww|lwp::|guzzle|axios|node-fetch|undici|ruby|perl|php\/|winhttp|zgrab|masscan|nmap|nuclei|censys|shodan|expanse|palo alto|netcraft|semrush|ahrefs|mj12|dotbot|petalbot|bytespider|qwantify|exabot|facebookexternalhit|meta-externalagent|embedly|gptbot|chatgpt|oai-searchbot|claude|anthropic|perplexity|cohere|ccbot|diffbot|amazonbot|google-extended|googleother|feedfetcher|validator|w3c_|genomecrawler|infrawatch/i';

    /** True for a client that declares itself as not a person, or sends no usable name at all. */
    public static function isBot(?string $userAgent): bool
    {
        $agent = trim((string) $userAgent);
        // Every browser names its engine: nothing, "-", a bare "Mozilla/5.0" or "Mozilla/5.0 (compatible)" is a script.
        if (strlen($agent) < 20 || !preg_match('/gecko|applewebkit|trident|presto|goanna/i', $agent)) { return true; }
        return 1 === preg_match(self::PATTERN, $agent);
    }

    public static function isBotRequest(): bool
    {
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        return self::isBot(is_string($agent) ? $agent : null);
    }
}
