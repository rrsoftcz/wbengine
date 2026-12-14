<?php
namespace Wbengine\Tests\Unit\Analytics;

use PHPUnit\Framework\TestCase;
use Wbengine\Analytics\Beacon;
use Wbengine\Config;

final class BeaconTest extends TestCase
{
    private mixed $previous;
    private array $events = [
        ['site_id' => 7, 'entity_type' => 'page', 'entity_id' => 7, 'views' => 1, 'locale' => 'cs'],
        ['site_id' => 7, 'entity_type' => 'article', 'entity_id' => 41, 'views' => 1, 'locale' => 'cs'],
        ['site_id' => 7, 'entity_type' => 'box', 'entity_id' => 82, 'views' => 3, 'locale' => 'cs'],
    ];

    protected function setUp(): void
    {
        $this->previous = Config::$config;
        Config::$config = (object) ['dbAdapterDefinition' => (object) ['password' => 'one'], 'analytics' => (object) ['enabled' => true, 'counting' => 'script']];
    }

    protected function tearDown(): void { Config::$config = $this->previous; }

    public function testATokenCarriesThePageItsArticlesAndBoxes(): void
    {
        $token = Beacon::token($this->events);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', (string) $token);
        self::assertSame($this->events, Beacon::events((string) $token));
    }

    public function testAChangedForeignOrDamagedTokenIsRefused(): void
    {
        $token = (string) Beacon::token($this->events);
        [$body, $signature] = explode('.', $token);
        $forged = rtrim(strtr(base64_encode((string) json_encode(['l' => 'cs', 'e' => [[7, 'p', 7, 1], [7, 'a', 41, 999]]])), '+/', '-_'), '=');
        self::assertNull(Beacon::events($forged . '.' . $signature));
        self::assertNull(Beacon::events($body . '.' . strrev($signature)));
        self::assertNull(Beacon::events($body));
        self::assertNull(Beacon::events(''));
        Config::$config->dbAdapterDefinition->password = 'two';
        self::assertNull(Beacon::events($token), 'a token of another site (other credentials) is refused');
        Config::$config->analytics->signingKey = str_repeat('k', 32);
        self::assertNull(Beacon::events($token));
        self::assertNotNull(Beacon::events((string) Beacon::token($this->events)));
    }

    public function testOnlyAPageGetsAToken(): void
    {
        self::assertNull(Beacon::token([]));
        self::assertNull(Beacon::token([$this->events[2]]), 'boxes without their page are not a view');
    }

    public function testTheSnippetGoesInFrontOfTheLastBodyEnd(): void
    {
        $html = Beacon::inject("<html><body><p>&lt;/body&gt;</p></BODY>\n</html>", $this->events, 'script');
        self::assertMatchesRegularExpression('#^<html><body><p>&lt;/body&gt;</p><script src="/_wbe/count\.js" data-wbe-count="[^"]+" defer></script></BODY>\n</html>$#', $html);
        self::assertMatchesRegularExpression('#<img src="/_wbe/count/\?t=[^"]+" alt="" width="1" height="1" hidden></body>$#', Beacon::inject('<body></body>', $this->events, 'image'));
        self::assertSame('<p>fragment</p>', Beacon::inject('<p>fragment</p>', $this->events, 'script'));
    }

    public function testCountingSettingIsValidated(): void
    {
        Config::$config->analytics->counting = 'pixel';
        $this->expectException(\InvalidArgumentException::class);
        Config::getAnalyticsSettings();
    }
}
