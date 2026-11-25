-- 1.6.0: Module und Benutzeranzahl je Lizenzpaket (z. B. SafetyHub Basic + Module)
-- products.modules: Modulkatalog des Produkts, eine Zeile je Modul "CODE = Name"
-- license_packages.modules: freigeschaltete Module (JSON-Liste der Codes), max_users: erlaubte Benutzerkonten je Installation
ALTER TABLE products ADD COLUMN modules TEXT NULL;
ALTER TABLE license_packages ADD COLUMN modules TEXT NULL, ADD COLUMN max_users INT UNSIGNED NULL;
UPDATE products SET modules = 'ARBEITSMITTEL = Arbeitsmittel & Prüfungen\nUNTERWEISUNG = Unterweisung & Lernbereich\nMONTEURE = Monteure & Baustellen-Portal\nBAU = Sicherheit am Bau\nUNFAELLE = Unfälle & AUVA-Nachweis\nNACHWEISE = Nachweise, Arbeitsstoffe & PSA\nSVP = SVP-Paket\nKI = KI-Assistent' WHERE code = 'SAFETYHUB' AND modules IS NULL;
