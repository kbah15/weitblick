-- 1.4.0: Preisliste für Lizenzen (Staffelpreise je Produkt, Edition und Abrechnung)
CREATE TABLE product_prices (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    edition VARCHAR(20) NOT NULL,
    billing VARCHAR(10) NOT NULL DEFAULT 'year',
    min_seats INT UNSIGNED NOT NULL DEFAULT 1,
    unit_price DECIMAL(12,2) NOT NULL,
    UNIQUE KEY uq_product_prices (product_id, edition, billing, min_seats),
    KEY idx_product_prices_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE products ADD COLUMN setup_fee DECIMAL(12,2) NULL;
