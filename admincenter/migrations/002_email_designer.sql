-- 1.1.0 E-Mail-Designer: eigene Vorlagen je Anlass. Gestaltung (Logo, Farben, Fußzeile) steht in `settings`.
CREATE TABLE email_templates (
    template_key VARCHAR(60) NOT NULL PRIMARY KEY,
    subject VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    updated_at DATETIME NOT NULL,
    updated_by INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
