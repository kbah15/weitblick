-- 1.3.0 Kalender: eigene Termine und abonnierte Kalender (Outlook, Google) über ICS-Adressen.
CREATE TABLE calendar_feeds (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    provider VARCHAR(20) NOT NULL DEFAULT 'ics',
    url_enc TEXT NOT NULL,
    color VARCHAR(7) NOT NULL DEFAULT '#1b6ca8',
    active TINYINT(1) NOT NULL DEFAULT 1,
    last_sync_at DATETIME NULL,
    last_error VARCHAR(255) NULL,
    event_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eigene Termine (feed_id NULL) und Termine aus abonnierten Kalendern (bei jedem Abgleich neu geschrieben).
-- Zeiten in UTC; ganztägige Termine beginnen um 00:00 Ortszeit.
CREATE TABLE calendar_events (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    feed_id INT UNSIGNED NULL,
    uid VARCHAR(255) NULL,
    title VARCHAR(255) NOT NULL,
    location VARCHAR(255) NULL,
    description TEXT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    all_day TINYINT(1) NOT NULL DEFAULT 0,
    customer_id INT UNSIGNED NULL,
    inquiry_id INT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_events_time (starts_at, ends_at),
    KEY idx_events_feed (feed_id),
    KEY idx_events_inquiry (inquiry_id),
    KEY idx_events_customer (customer_id),
    CONSTRAINT fk_calevents_feed FOREIGN KEY (feed_id) REFERENCES calendar_feeds (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
