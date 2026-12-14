-- Apply explicitly during the upgrade to WBengine 6.9, only on a site that uses analytics (migration 006).
-- Safe to run more than once. No runtime DDL is performed.
-- Daily visitors: a visitor is a one-way fingerprint of the address and browser name, made with a secret
-- of the day. The secret and the fingerprints of a day are deleted when the next day begins, so a visitor
-- can never be recognised again, on another day or by anyone reading the database.
CREATE TABLE IF NOT EXISTS cms_analytics_visitors (
    day DATE NOT NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    visitors BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, locale)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cms_analytics_seen (
    day DATE NOT NULL,
    fingerprint CHAR(32) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY (day, fingerprint)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cms_analytics_salt (
    day DATE NOT NULL PRIMARY KEY,
    salt CHAR(64) CHARACTER SET ascii NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Visitors since measuring began: the daily visitors added up.
SET @wb_av_meta = (SELECT COUNT(*) = 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_analytics_meta') AND (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_analytics_meta' AND COLUMN_NAME = 'visitors');
SET @wb_av_meta_sql = IF(@wb_av_meta, 'ALTER TABLE cms_analytics_meta ADD COLUMN visitors BIGINT UNSIGNED NOT NULL DEFAULT 0', 'DO 0');
PREPARE wb_av_meta_stmt FROM @wb_av_meta_sql;
EXECUTE wb_av_meta_stmt;
DEALLOCATE PREPARE wb_av_meta_stmt;
