<?php
namespace Wbengine\Analytics;

use DateTimeImmutable;
use DateTimeZone;
use Wbengine\Config;
use Wbengine\Db;

/** Request-local, identity-free analytics collector with one batch flush. */
class Tracker
{
    private const MAX_EVENTS = 250;
    private array $events = [];
    private int $eventCount = 0;
    private bool $flushed = false;
    private ?int $publicSiteId = null;
    private string $locale = '';
    /** Articles and boxes seen before the page was confirmed: [site, type, id] in order. */
    private array $pending = [];

    /**
     * Begin counting only after the application confirms an anonymous public HTML response.
     * The boxes and articles of the page run while the CMS initializes, before this confirmation,
     * so what they recorded is held until now and counted only when it belongs to the confirmed page.
     */
    public function beginPublicPage(int $siteId, string $locale = ''): void
    {
        if ($this->flushed || $siteId < 1) { return; }
        $this->publicSiteId = $siteId;
        $this->locale = Schema::cleanLocale($locale);
        $this->record($siteId, 'page', $siteId);
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as [$pendingSite, $type, $entityId]) { $this->record($pendingSite, $type, $entityId); }
    }

    public function record(int $siteId, string $type, int $entityId): void
    {
        if ($this->flushed || $siteId < 1 || $entityId < 1 || !in_array($type, ['page', 'article', 'box'], true)) { return; }
        if (null === $this->publicSiteId) {
            // Not confirmed yet (and maybe never: a private, logged in or failed response). A page is
            // only ever recorded by beginPublicPage, and nothing held here is stored without it.
            if ('page' !== $type && count($this->pending) < self::MAX_EVENTS) { $this->pending[] = [$siteId, $type, $entityId]; }
            return;
        }
        if ($siteId !== $this->publicSiteId) { return; }
        try { if (!Config::getAnalyticsSettings()['enabled']) { return; } }
        catch (\Throwable) { $this->logFailure(); return; }
        $key = $siteId . ':' . $type . ':' . $entityId;
        if (isset($this->events[$key])) {
            if ('box' === $type) {
                if ($this->eventCount >= self::MAX_EVENTS) { $this->logFailure(); return; }
                $this->events[$key]['views']++;
                $this->eventCount++;
            }
            return;
        }
        if ($this->eventCount >= self::MAX_EVENTS) { $this->logFailure(); return; }
        $this->events[$key] = ['site_id' => $siteId, 'entity_type' => $type, 'entity_id' => $entityId, 'views' => 1, 'locale' => $this->locale];
        $this->eventCount++;
    }

    /** True once the application confirmed an anonymous public HTML page. */
    public function isPublicPage(): bool
    {
        return null !== $this->publicSiteId;
    }

    /** Cache payload is limited to public content identifiers, never request metadata. */
    public function metadata(): array
    {
        return array_values($this->events);
    }

    /**
     * Store the views of this request. Counting::onServer() decides whether the caller flushes at all.
     * @param array|null $visitor ['address' => ..., 'userAgent' => ...] to count the daily visitor, see Counting::visitor()
     */
    public function flush(?DateTimeImmutable $now = null, ?array $visitor = null): void
    {
        if ($this->flushed) { return; }
        $this->flushed = true;
        self::persist($this->metadata(), $now, false, $visitor);
    }

    /**
     * A cached page hit, or the browser's report of a shown page, replays the same validated content dimensions.
     * Both also add the article views to cms_articles, which a page built on the server does itself.
     */
    public static function flushMetadata(array $events, ?DateTimeImmutable $now = null, ?array $visitor = null): void
    {
        $page = null;
        $locale = '';
        foreach ($events as $event) {
            if (is_array($event) && 'page' === ($event['entity_type'] ?? null)) {
                $siteId = (int) ($event['site_id'] ?? 0);
                $entityId = (int) ($event['entity_id'] ?? 0);
                if ($siteId > 0 && $entityId === $siteId) { $page = $siteId; $locale = Schema::cleanLocale((string) ($event['locale'] ?? '')); break; }
            }
        }
        if (null === $page) { return; }
        $tracker = new self();
        $tracker->publicSiteId = $page;
        // The language of the cached page travels with it, an entry stored before 6.7 has none.
        $tracker->locale = $locale;
        $budget = self::MAX_EVENTS;
        foreach (array_slice($events, 0, self::MAX_EVENTS) as $event) {
            if ($budget < 1) { break; }
            if (!is_array($event)) { continue; }
            $type = (string) ($event['entity_type'] ?? '');
            $repeat = 'box' === $type ? min($budget, max(1, (int) ($event['views'] ?? 1))) : 1;
            for ($i = 0; $i < $repeat; $i++) { $tracker->record((int) ($event['site_id'] ?? 0), $type, (int) ($event['entity_id'] ?? 0)); }
            $budget -= $repeat;
        }
        $tracker->flushed = true;
        self::persist($tracker->metadata(), $now, true, $visitor);
    }

    private static function persist(array $events, ?DateTimeImmutable $now, bool $cachedHit, ?array $visitor = null): void
    {
        if (!$events) { return; }
        try {
            $settings = Config::getAnalyticsSettings();
            if (!$settings['enabled']) { return; }
            $zone = new DateTimeZone($settings['timezone']);
            $day = ($now ?? new DateTimeImmutable('now', $zone))->setTimezone($zone)->format('Y-m-d');
            $connection = Db::getConnection();
            // MySQL refuses SET TRANSACTION inside an active transaction instead of
            // implicitly committing caller-owned work.
            $connection->query('SET TRANSACTION READ WRITE');
            if (!$connection->begin_transaction()) { self::logFailure(); return; }
            try {
                self::markTrackingStarted($day);
                self::upsertDaily($events, $day);
                self::upsertLifetime($events);
                if ($cachedHit) { self::incrementCachedArticleViews($events); }
                if (null !== $visitor && 'page' === ($events[0]['entity_type'] ?? null)) {
                    Visitors::count($day, (string) ($events[0]['locale'] ?? ''), (string) ($visitor['address'] ?? ''), (string) ($visitor['userAgent'] ?? ''));
                }
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollback();
                throw $e;
            }
        } catch (\Throwable $e) {
            self::logFailure(get_class($e) . ':' . $e->getCode());
        }
    }

    private static function markTrackingStarted(string $day): void
    {
        Db::query('INSERT INTO cms_analytics_meta (id, tracking_started_on) VALUES (1, ?) ON DUPLICATE KEY UPDATE tracking_started_on = LEAST(tracking_started_on, VALUES(tracking_started_on))', [$day]);
    }

    private static function upsertDaily(array $events, string $day): void
    {
        $rows = [];
        foreach ($events as $event) {
            $key = implode(':', [$day, $event['site_id'], $event['entity_type'], $event['entity_id'], $event['locale'] ?? '']);
            if (!isset($rows[$key])) { $rows[$key] = ['day' => $day] + $event; }
            else { $rows[$key]['views'] += $event['views']; }
        }
        $withLocale = Schema::hasLocale();
        $values = [];
        $params = [];
        foreach ($rows as $row) {
            $values[] = $withLocale ? '(?, ?, ?, ?, ?, ?)' : '(?, ?, ?, ?, ?)';
            array_push($params, $row['day'], $row['site_id'], $row['entity_type'], $row['entity_id']);
            if ($withLocale) { $params[] = $row['locale'] ?? ''; }
            $params[] = $row['views'];
        }
        Db::query('INSERT INTO cms_analytics_daily (day, site_id, entity_type, entity_id, ' . ($withLocale ? 'locale, ' : '') . 'views) VALUES ' . implode(', ', $values) . ' ON DUPLICATE KEY UPDATE views = views + VALUES(views)', $params);
    }

    private static function upsertLifetime(array $events): void
    {
        $rows = [];
        foreach ($events as $event) {
            if (!in_array($event['entity_type'], ['page', 'box'], true)) { continue; }
            $key = implode(':', [$event['site_id'], $event['entity_type'], $event['entity_id'], $event['locale'] ?? '']);
            if (!isset($rows[$key])) { $rows[$key] = $event; }
            else { $rows[$key]['views'] += $event['views']; }
        }
        if (!$rows) { return; }
        $withLocale = Schema::hasLocale();
        $values = [];
        $params = [];
        foreach ($rows as $row) {
            $values[] = $withLocale ? '(?, ?, ?, ?, ?)' : '(?, ?, ?, ?)';
            array_push($params, $row['site_id'], $row['entity_type'], $row['entity_id']);
            if ($withLocale) { $params[] = $row['locale'] ?? ''; }
            $params[] = $row['views'];
        }
        Db::query('INSERT INTO cms_analytics_totals (site_id, entity_type, entity_id, ' . ($withLocale ? 'locale, ' : '') . 'views) VALUES ' . implode(', ', $values) . ' ON DUPLICATE KEY UPDATE views = views + VALUES(views)', $params);
    }

    private static function incrementCachedArticleViews(array $events): void
    {
        $bySite = [];
        foreach ($events as $event) {
            if ('article' === $event['entity_type']) {
                $bySite[$event['site_id']][$event['entity_id']] = $event['views'];
            }
        }
        foreach ($bySite as $siteId => $articles) {
            $cases = []; $ids = []; $params = [];
            foreach ($articles as $id => $views) { $cases[] = 'WHEN ? THEN ?'; $ids[] = '?'; array_push($params, $id, $views); }
            $params[] = $siteId;
            array_push($params, ...array_keys($articles));
            Db::query('UPDATE cms_articles SET views = views + CASE id ' . implode(' ', $cases) . ' ELSE 0 END WHERE site_id = ? AND id IN (' . implode(', ', $ids) . ')', $params);
        }
    }

    private static function logFailure(?string $reason = null): void
    {
        error_log(__CLASS__ . ': analytics aggregation was skipped because storage or configuration was unavailable.' . (null === $reason ? '' : ' (' . $reason . ').'));
    }
}
