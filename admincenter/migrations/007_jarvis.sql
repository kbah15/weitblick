-- 1.5.0: JARVIS – Vorschläge, die JARVIS ans Admincenter schickt. Nichts wird ohne Freigabe ausgeführt.
CREATE TABLE jarvis_suggestions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(20) NOT NULL,
    title VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    inquiry_id INT UNSIGNED NULL,
    customer_id INT UNSIGNED NULL,
    sources TEXT NULL,
    ref VARCHAR(100) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL,
    decided_at DATETIME NULL,
    decided_by INT UNSIGNED NULL,
    UNIQUE KEY uq_jarvis_ref (ref),
    KEY idx_jarvis_status (status),
    KEY idx_jarvis_inquiry (inquiry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
