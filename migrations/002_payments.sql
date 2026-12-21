/* 002: användarkategorier (FREE/PAID), betalningar via PayPal, e-postverifiering och användarvillkor. */
/* Alla befintliga användare blir FREE och räknas som verifierade. Befintliga dokument får payment_required = 0. */
/* Inga semikolon i kommentarer: Db::migrate() delar filen på semikolon. Återställning: docs/rollback-002.sql */

ALTER TABLE users
    ADD COLUMN tier ENUM('free', 'paid') NOT NULL DEFAULT 'free' AFTER role,
    ADD COLUMN tier_changed_at DATETIME NULL,
    ADD COLUMN tier_changed_by INT UNSIGNED NULL,
    ADD COLUMN email_verified_at DATETIME NULL,
    ADD COLUMN verify_token_hash CHAR(64) NULL,
    ADD COLUMN verify_expires DATETIME NULL,
    ADD KEY idx_users_verify (verify_token_hash);

UPDATE users SET tier = 'free', email_verified_at = created_at;

ALTER TABLE users ALTER COLUMN tier SET DEFAULT 'paid';

ALTER TABLE documents
    MODIFY status ENUM('pending', 'completed', 'declined', 'cancelled', 'draft') NOT NULL DEFAULT 'pending',
    ADD COLUMN payment_required TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS tier_changes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    old_tier ENUM('free', 'paid') NOT NULL,
    new_tier ENUM('free', 'paid') NOT NULL,
    changed_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_tier_changes_user (user_id, created_at),
    CONSTRAINT fk_tier_changes_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reference CHAR(16) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    document_id INT UNSIGNED NOT NULL,
    provider VARCHAR(20) NOT NULL DEFAULT 'paypal',
    request_id CHAR(32) NOT NULL,
    provider_order_id VARCHAR(64) NULL,
    provider_capture_id VARCHAR(64) NULL,
    amount_ore INT UNSIGNED NOT NULL,
    currency CHAR(3) NOT NULL,
    fee_ore INT UNSIGNED NULL,
    refunded_ore INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('pending', 'approved', 'completed', 'failed', 'cancelled', 'refunded', 'reversed') NOT NULL DEFAULT 'pending',
    active_document_id INT UNSIGNED NULL,
    capturing_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    paid_at DATETIME NULL,
    status_changed_at DATETIME NOT NULL,
    UNIQUE KEY uq_payments_reference (reference),
    UNIQUE KEY uq_payments_request (request_id),
    UNIQUE KEY uq_payments_order (provider, provider_order_id),
    UNIQUE KEY uq_payments_capture (provider, provider_capture_id),
    UNIQUE KEY uq_payments_active_document (active_document_id),
    KEY idx_payments_user (user_id, created_at),
    KEY idx_payments_document (document_id),
    KEY idx_payments_status (status, created_at),
    CONSTRAINT fk_payments_user FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT fk_payments_document FOREIGN KEY (document_id) REFERENCES documents (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_refunds (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payment_id INT UNSIGNED NOT NULL,
    provider_refund_id VARCHAR(64) NOT NULL,
    amount_ore INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_refund_provider (provider_refund_id),
    KEY idx_refund_payment (payment_id),
    CONSTRAINT fk_refund_payment FOREIGN KEY (payment_id) REFERENCES payments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhook_events (
    event_id VARCHAR(64) NOT NULL PRIMARY KEY,
    event_type VARCHAR(64) NOT NULL,
    received_at DATETIME NOT NULL,
    processed_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_consents (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    document ENUM('terms', 'privacy') NOT NULL,
    version VARCHAR(40) NOT NULL,
    accepted_at DATETIME NOT NULL,
    ip VARCHAR(45) NULL,
    KEY idx_consents_user (user_id),
    CONSTRAINT fk_consents_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS registration_attempts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_registration_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
