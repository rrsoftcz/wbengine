<?php
namespace Wbengine\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Wbengine\Analytics\Overview;
use Wbengine\Analytics\Schema;
use Wbengine\Analytics\Tracker;
use Wbengine\Config;
use Wbengine\Db;

class AnalyticsVisitorsTest extends TestCase
{
    private mixed $oldConfig;
    private const TABLES = 'cms_analytics_daily,cms_analytics_totals,cms_analytics_meta,cms_analytics_visitors,cms_analytics_seen,cms_analytics_salt,cms_articles,cms_sites,cms_boxes';

    protected function setUp(): void
    {
        try { Db::query('SELECT 1'); } catch (\Throwable) { $this->markTestSkipped('MySQL unavailable.'); }
        $this->oldConfig = Config::$config;
        Config::$config = (object) ['analytics' => (object) ['enabled' => true, 'timezone' => 'UTC', 'retentionDays' => 62]];
        Db::query("CREATE TEMPORARY TABLE cms_analytics_daily (day DATE NOT NULL, site_id INT UNSIGNED NOT NULL, entity_type ENUM('page','article','box') NOT NULL, entity_id INT UNSIGNED NOT NULL, locale VARCHAR(10) NOT NULL DEFAULT '', views BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY(day,site_id,entity_type,entity_id,locale)) ENGINE=InnoDB");
        Db::query("CREATE TEMPORARY TABLE cms_analytics_totals (site_id INT UNSIGNED NOT NULL, entity_type ENUM('page','box') NOT NULL, entity_id INT UNSIGNED NOT NULL, locale VARCHAR(10) NOT NULL DEFAULT '', views BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY(site_id,entity_type,entity_id,locale)) ENGINE=InnoDB");
        Db::query('CREATE TEMPORARY TABLE cms_analytics_meta (id TINYINT UNSIGNED PRIMARY KEY, tracking_started_on DATE NOT NULL, visitors BIGINT UNSIGNED NOT NULL DEFAULT 0) ENGINE=InnoDB');
        Db::query("CREATE TEMPORARY TABLE cms_analytics_visitors (day DATE NOT NULL, locale VARCHAR(10) NOT NULL DEFAULT '', visitors BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (day, locale)) ENGINE=InnoDB");
        Db::query('CREATE TEMPORARY TABLE cms_analytics_seen (day DATE NOT NULL, fingerprint CHAR(32) CHARACTER SET ascii NOT NULL, PRIMARY KEY (day, fingerprint)) ENGINE=InnoDB');
        Db::query('CREATE TEMPORARY TABLE cms_analytics_salt (day DATE NOT NULL PRIMARY KEY, salt CHAR(64) CHARACTER SET ascii NOT NULL) ENGINE=InnoDB');
        Db::query('CREATE TEMPORARY TABLE cms_articles (id INT PRIMARY KEY, site_id INT, title VARCHAR(50), views BIGINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
        Db::query('CREATE TEMPORARY TABLE cms_sites (site_id INT PRIMARY KEY, title VARCHAR(50)) ENGINE=InnoDB');
        Db::query('CREATE TEMPORARY TABLE cms_boxes (id INT PRIMARY KEY, name VARCHAR(50)) ENGINE=InnoDB');
        Db::insert('cms_sites', ['site_id' => 7, 'title' => 'Home']);
        Schema::reset();
    }

    protected function tearDown(): void
    {
        Schema::reset();
        Db::query('DROP TEMPORARY TABLE IF EXISTS ' . self::TABLES);
        Config::$config = $this->oldConfig;
    }

    private function view(string $at, string $address, string $agent = 'Browser A', string $locale = 'en'): void
    {
        $tracker = new Tracker();
        $tracker->beginPublicPage(7, $locale);
        $tracker->flush(new \DateTimeImmutable($at, new \DateTimeZone('UTC')), ['address' => $address, 'userAgent' => $agent]);
    }

    private function visitors(string $day): array
    {
        return array_map('intval', array_column(Db::fetchAllAssoc('SELECT locale, visitors FROM cms_analytics_visitors WHERE day = ? ORDER BY locale', [$day]), 'visitors', 'locale'));
    }

    public function testAVisitorIsCountedOnceADayUnderTheLanguageOfTheFirstPage(): void
    {
        $this->view('2026-10-27 08:00', '203.0.113.5', 'Browser A', 'en');
        $this->view('2026-10-27 09:00', '203.0.113.5', 'Browser A', 'cs');
        $this->view('2026-10-27 10:00', '203.0.113.5', 'Browser B', 'cs');
        $this->view('2026-10-27 11:00', '198.51.100.7', 'Browser A', 'cs');
        self::assertSame(['cs' => 2, 'en' => 1], $this->visitors('2026-10-27'));
        self::assertSame(4, (int) Db::fetchAssoc('SELECT SUM(views) AS v FROM cms_analytics_daily WHERE entity_type = ?', ['page'])['v']);
        self::assertSame(3, (int) Db::fetchAssoc('SELECT visitors FROM cms_analytics_meta WHERE id = 1')['visitors']);
        $stored = Db::fetchAllAssoc('SELECT fingerprint FROM cms_analytics_seen');
        self::assertCount(3, $stored);
        foreach ($stored as $row) { self::assertStringNotContainsString('203', $row['fingerprint']); }
    }

    public function testANewDayForgetsTheSecretAndTheVisitorsOfTheDaysBefore(): void
    {
        $this->view('2026-10-27 08:00', '203.0.113.5');
        $yesterday = Db::fetchAssoc('SELECT salt FROM cms_analytics_salt')['salt'];
        $this->view('2026-10-28 08:00', '203.0.113.5');
        self::assertSame(['en' => 1], $this->visitors('2026-10-28'), 'the same person on another day is a visitor of that day');
        self::assertSame(['2026-10-28'], array_column(Db::fetchAllAssoc('SELECT day FROM cms_analytics_salt'), 'day'));
        self::assertNotSame($yesterday, Db::fetchAssoc('SELECT salt FROM cms_analytics_salt')['salt']);
        self::assertSame(['2026-10-28'], array_column(Db::fetchAllAssoc('SELECT DISTINCT day FROM cms_analytics_seen'), 'day'));
        self::assertSame(['en' => 1], $this->visitors('2026-10-27'), 'the count of a day stays');
    }

    public function testWithoutAVisitorOnlyViewsAreCounted(): void
    {
        $tracker = new Tracker();
        $tracker->beginPublicPage(7, 'en');
        $tracker->flush(new \DateTimeImmutable('2026-10-27 08:00', new \DateTimeZone('UTC')));
        self::assertSame([], $this->visitors('2026-10-27'));
        self::assertSame(1, (int) Db::fetchAssoc('SELECT SUM(views) AS v FROM cms_analytics_daily')['v']);
    }

    public function testTheOverviewReportsDailyVisitorsAndAddsThemUpForAWeek(): void
    {
        $this->view('2026-10-26 08:00', '203.0.113.5');
        $this->view('2026-10-27 08:00', '203.0.113.5');
        $this->view('2026-10-27 09:00', '198.51.100.7', 'Browser A', 'cs');
        $now = new \DateTimeImmutable('2026-10-28 12:00', new \DateTimeZone('UTC'));
        $day = (new Overview($now))->overview(['from' => '2026-10-26', 'to' => '2026-10-27']);
        self::assertTrue($day['visitors']);
        self::assertSame([1, 2], array_column($day['series'], 'visitors'));
        self::assertSame(3, $day['totals']['visitors']);
        self::assertSame(3, $day['lifetime_totals']['visitors']);
        self::assertSame(['en' => 2, 'cs' => 1], array_column($day['by_locale'], 'visitors', 'locale'));
        $week = (new Overview($now))->overview(['from' => '2026-10-26', 'to' => '2026-10-27', 'granularity' => 'week']);
        self::assertSame([3], array_column($week['series'], 'visitors'));
        $czech = (new Overview($now))->overview(['from' => '2026-10-26', 'to' => '2026-10-27', 'locale' => 'cs']);
        self::assertSame(1, $czech['totals']['visitors']);
    }
}
