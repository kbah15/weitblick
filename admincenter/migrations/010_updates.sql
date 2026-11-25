-- 1.8.0: Updates an installierte Produkte ankündigen und ausliefern
-- releases: eine Version eines Produkts (ZIP liegt in storage/releases/, nicht öffentlich)
-- release_installs: Rückmeldungen der Installationen (heruntergeladen, installiert, fehlgeschlagen)
-- activations.version: zuletzt gemeldete Version der Installation
CREATE TABLE releases (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    version VARCHAR(40) NOT NULL,
    kind VARCHAR(20) NOT NULL DEFAULT 'funktion',
    title VARCHAR(190) NOT NULL,
    notes TEXT NULL,
    priority VARCHAR(20) NOT NULL DEFAULT 'normal',
    min_version VARCHAR(40) NULL,
    auto_install TINYINT(1) NOT NULL DEFAULT 0,
    rollout_percent TINYINT UNSIGNED NOT NULL DEFAULT 100,
    status VARCHAR(20) NOT NULL DEFAULT 'draft',
    available_at DATETIME NULL,
    announced_at DATETIME NULL,
    released_at DATETIME NULL,
    withdrawn_at DATETIME NULL,
    file_name VARCHAR(190) NULL,
    file_size BIGINT UNSIGNED NULL,
    file_sha256 CHAR(64) NULL,
    mail_sent_at DATETIME NULL,
    mail_count INT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_releases_version (product_id, version),
    KEY idx_releases_status (status),
    CONSTRAINT fk_releases_product FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE release_installs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    release_id INT UNSIGNED NOT NULL,
    license_id INT UNSIGNED NOT NULL,
    installation_id VARCHAR(100) NOT NULL,
    from_version VARCHAR(40) NULL,
    status VARCHAR(20) NOT NULL,
    message VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_release_install (release_id, license_id, installation_id),
    CONSTRAINT fk_release_installs_release FOREIGN KEY (release_id) REFERENCES releases (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE activations ADD COLUMN version VARCHAR(40) NULL, ADD COLUMN version_seen_at DATETIME NULL;
