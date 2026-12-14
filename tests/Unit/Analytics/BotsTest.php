<?php
namespace Wbengine\Tests\Unit\Analytics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wbengine\Analytics\Bots;

final class BotsTest extends TestCase
{
    /** Clients seen in the access log of a live WBengine site. */
    public static function bots(): array
    {
        return [
            'nothing' => [null], 'dash' => ['-'], 'bare' => ['Mozilla/5.0'], 'compatible only' => ['Mozilla/5.0 (compatible)'],
            'googlebot' => ['Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.204 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
            'bing' => ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)'],
            'semrush' => ['Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)'],
            'majestic' => ['Mozilla/5.0 (compatible; MJ12bot/v2.0.7; http://mj12bot.com/)'],
            'scrape central' => ['Mozilla/5.0 (compatible; scrape_central/1.0)'],
            'censys' => ['Mozilla/5.0 (compatible; CensysInspect/1.1; +https://about.censys.io/)'],
            'chatgpt' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot'],
            'claude' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)'],
            'python' => ['Python/3.11 aiohttp/3.14.3'], 'requests' => ['python-requests/2.32.3'], 'go' => ['Go-http-client/2.0'],
            'curl' => ['curl/7.68.0'], 'zgrab' => ['Mozilla/5.0 zgrab/0.x'],
            'palo alto' => ['Hello from Palo Alto Networks, find out more about our scans in https://docs-cortex.paloaltonetworks.com/r/1/Cortex-Xpanse/Scanning-activity'],
            'lighthouse' => ['Mozilla/5.0 (Linux; Android 11; moto g power (2022)) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 Chrome-Lighthouse'],
            'facebook' => ['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'],
            'genome' => ['Mozilla/5.0 (compatible; GenomeCrawlerd/1.0; +https://www.nokia.com/genomecrawler)'],
            'infrawatch' => ['Mozilla/5.0 (compatible; Infrawatch/1.0; +https://infrawat.ch/)'],
        ];
    }

    public static function browsers(): array
    {
        return [
            'chrome windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'],
            'firefox' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:134.0) Gecko/20100101 Firefox/134.0'],
            'safari mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15'],
            'iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'],
            'android chrome' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'],
            'edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0'],
            'duckduckgo browser' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 DuckDuckGo/7 Safari/605.1.15'],
            'linkedin app' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [LinkedInApp]/9.30.1'],
            'samsung' => ['Mozilla/5.0 (Linux; Android 14; SAMSUNG SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36'],
            'seznam browser' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 SznProhlizec/12.0.1'],
        ];
    }

    #[DataProvider('bots')]
    public function testDeclaredBotsAndNamelessClientsAreBots(?string $agent): void
    {
        self::assertTrue(Bots::isBot($agent));
    }

    #[DataProvider('browsers')]
    public function testBrowsersArePeople(string $agent): void
    {
        self::assertFalse(Bots::isBot($agent));
    }
}
