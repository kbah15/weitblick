-- 1.2.0 Anfragen: Eingang aus Website-Formular, E-Mail-Postfach und manueller Erfassung.
-- Einstellungen (Benachrichtigung, Postfach, Formular-Schlüssel) stehen in `settings`.
CREATE TABLE inquiries (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(20) NULL,
    source VARCHAR(10) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    name VARCHAR(190) NOT NULL DEFAULT '',
    company VARCHAR(190) NULL,
    email VARCHAR(190) NULL,
    phone VARCHAR(60) NULL,
    subject VARCHAR(255) NOT NULL DEFAULT '',
    message MEDIUMTEXT NOT NULL,
    product_id INT UNSIGNED NULL,
    customer_id INT UNSIGNED NULL,
    assigned_to INT UNSIGNED NULL,
    page VARCHAR(255) NULL,
    message_id VARCHAR(255) NULL,
    received_at DATETIME NOT NULL,
    answered_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_inquiries_number (number),
    UNIQUE KEY uq_inquiries_message (message_id),
    KEY idx_inquiries_status (status, received_at),
    KEY idx_inquiries_email (email),
    KEY idx_inquiries_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verlauf je Anfrage: Notizen, Antworten, Statuswechsel, weitere Mails des Absenders
CREATE TABLE inquiry_events (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    inquiry_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    type VARCHAR(20) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    message_id VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    KEY idx_events_inquiry (inquiry_id, id),
    UNIQUE KEY uq_events_message (message_id),
    CONSTRAINT fk_events_inquiry FOREIGN KEY (inquiry_id) REFERENCES inquiries (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
