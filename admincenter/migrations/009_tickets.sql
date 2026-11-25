-- 1.7.0 Tickets: zentrale Anlaufstelle für Meldungen aus allen Systemen (ELINA, JARVIS, SafetyHub, Website …).
-- Jedes System hat einen eigenen Schlüssel; gespeichert wird nur der SHA-256-Hash.
CREATE TABLE ticket_systems (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(30) NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(255) NULL,
    color VARCHAR(7) NOT NULL DEFAULT '#0f6cbd',
    product_id INT UNSIGNED NULL,
    default_assignee INT UNSIGNED NULL,
    notify_email VARCHAR(500) NULL,
    key_hash CHAR(64) NULL,
    key_hint VARCHAR(20) NULL,
    key_created_at DATETIME NULL,
    last_used_at DATETIME NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    jarvis_visible TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_ticket_systems_code (code),
    UNIQUE KEY uq_ticket_systems_key (key_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tickets (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(20) NULL,
    system_id INT UNSIGNED NULL,
    external_ref VARCHAR(190) NULL,
    type VARCHAR(20) NOT NULL DEFAULT 'other',
    priority VARCHAR(10) NOT NULL DEFAULT 'normal',
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    title VARCHAR(255) NOT NULL,
    description MEDIUMTEXT NOT NULL,
    category VARCHAR(60) NULL,
    reporter_name VARCHAR(190) NULL,
    reporter_email VARCHAR(190) NULL,
    customer_id INT UNSIGNED NULL,
    product_id INT UNSIGNED NULL,
    assigned_to INT UNSIGNED NULL,
    context TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    first_response_at DATETIME NULL,
    resolved_at DATETIME NULL,
    UNIQUE KEY uq_tickets_number (number),
    UNIQUE KEY uq_tickets_ref (system_id, external_ref),
    KEY idx_tickets_status (status, priority, created_at),
    KEY idx_tickets_system (system_id, status),
    KEY idx_tickets_assigned (assigned_to, status),
    KEY idx_tickets_email (reporter_email),
    CONSTRAINT fk_tickets_system FOREIGN KEY (system_id) REFERENCES ticket_systems (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verlauf: Notizen (intern), Antworten (öffentlich), Nachträge der Systeme, Status-/Prioritäts-/Zuständigkeitswechsel
CREATE TABLE ticket_events (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    system_id INT UNSIGNED NULL,
    type VARCHAR(20) NOT NULL,
    public TINYINT(1) NOT NULL DEFAULT 0,
    author VARCHAR(190) NULL,
    body MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_ticket_events (ticket_id, id),
    CONSTRAINT fk_ticket_events_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Die bekannten Systeme schon anlegen (ohne Schlüssel; den erzeugt man unter Tickets → Systeme).
-- ELINA ist im JARVIS-Dienst ein eigener Kontext, darum gehen ELINA-Tickets vorerst nicht an JARVIS (umschaltbar).
INSERT INTO ticket_systems (code, name, description, color, jarvis_visible, created_at, updated_at) VALUES
    ('ELINA', 'ELINA', 'Meldungen aus ELINA', '#7a4fb5', 0, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
    ('JARVIS', 'JARVIS', 'Meldungen vom JARVIS-Dienst', '#1f7a6d', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
    ('SAFETYHUB', 'SafetyHub', 'Meldungen aus SafetyHub', '#c2410c', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
    ('WEBSITE', 'WEITBLICK Website', 'Support-Formular auf weitblick.at', '#0f6cbd', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP());
