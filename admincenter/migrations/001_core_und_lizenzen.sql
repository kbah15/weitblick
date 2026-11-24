-- WEITBLICK Admincenter 1.0.0 – Erstanlage
-- Kern (Benutzer, Protokoll, Einstellungen), Kunden, Produkte, Lizenzen.

CREATE TABLE users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    name VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'admin',
    totp_secret VARCHAR(64) NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    action VARCHAR(80) NOT NULL,
    entity VARCHAR(40) NULL,
    entity_id INT UNSIGNED NULL,
    details TEXT NULL,
    ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL,
    KEY idx_audit_created (created_at),
    KEY idx_audit_entity (entity, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE settings (
    name VARCHAR(80) NOT NULL PRIMARY KEY,
    value TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    scope VARCHAR(20) NOT NULL,
    ip VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_attempts (scope, ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    contact_person VARCHAR(190) NULL,
    email VARCHAR(190) NULL,
    phone VARCHAR(60) NULL,
    address TEXT NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_customers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(190) NOT NULL,
    description TEXT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_products_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ein Paket = z. B. "5 Lizenzen SafetyHub für Kunde X bis 31.12.2027"
CREATE TABLE license_packages (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    seats INT UNSIGNED NOT NULL,
    edition VARCHAR(20) NOT NULL DEFAULT 'STANDARD',
    max_activations INT UNSIGNED NOT NULL DEFAULT 3,
    valid_from DATE NOT NULL,
    valid_until DATE NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    note TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_packages_customer (customer_id),
    KEY idx_packages_product (product_id),
    CONSTRAINT fk_packages_customer FOREIGN KEY (customer_id) REFERENCES customers (id),
    CONSTRAINT fk_packages_product FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eine Lizenz = ein Schlüssel, gebunden an genau eine E-Mail-Adresse.
-- Der Schlüssel wird nie im Klartext gespeichert, nur als HMAC-SHA256.
CREATE TABLE licenses (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    package_id INT UNSIGNED NOT NULL,
    email VARCHAR(190) NOT NULL,
    key_hash CHAR(64) NOT NULL,
    key_hint VARCHAR(16) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    sent_at DATETIME NULL,
    last_check_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_licenses_key (key_hash),
    UNIQUE KEY uq_licenses_package_email (package_id, email),
    KEY idx_licenses_email (email),
    CONSTRAINT fk_licenses_package FOREIGN KEY (package_id) REFERENCES license_packages (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE activations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    license_id INT UNSIGNED NOT NULL,
    installation_id VARCHAR(100) NOT NULL,
    label VARCHAR(190) NULL,
    ip VARCHAR(45) NULL,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    UNIQUE KEY uq_activation (license_id, installation_id),
    CONSTRAINT fk_activations_license FOREIGN KEY (license_id) REFERENCES licenses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO products (code, name, description, active, created_at) VALUES
    ('SAFETYHUB', 'SafetyHub', 'Arbeitssicherheitsdokumentation', 1, UTC_TIMESTAMP()),
    ('ELINA', 'ELINA', 'Bootsakte und Logbuch', 1, UTC_TIMESTAMP()),
    ('LOGIGPRO', 'LOGIG-PRO', 'Logistik', 1, UTC_TIMESTAMP()),
    ('JARVIS', 'JARVIS', 'KI-Assistent', 1, UTC_TIMESTAMP()),
    ('TICKETCENTER', 'WEITBLICK Ticketcenter', 'Zentrales Ticketsystem', 1, UTC_TIMESTAMP());
