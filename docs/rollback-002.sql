-- Återställning av migrering 002_payments.sql.
-- ENDAST OM INGA BETALNINGAR HAR GENOMFÖRTS. Annars förloras betalningshistoriken.
-- Ta alltid en databasdump först (mysqldump). Kör manuellt, filen körs inte av bin/install.php.
--
-- Utkast (status 'draft') måste hanteras innan enumen kan krympas:
-- UPDATE documents SET status = 'cancelled' WHERE status = 'draft';

DROP TABLE IF EXISTS registration_attempts;
DROP TABLE IF EXISTS user_consents;
DROP TABLE IF EXISTS webhook_events;
DROP TABLE IF EXISTS payment_refunds;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS tier_changes;

ALTER TABLE documents
    MODIFY status ENUM('pending', 'completed', 'declined', 'cancelled') NOT NULL DEFAULT 'pending',
    DROP COLUMN payment_required;

ALTER TABLE users
    DROP KEY idx_users_verify,
    DROP COLUMN verify_expires,
    DROP COLUMN verify_token_hash,
    DROP COLUMN email_verified_at,
    DROP COLUMN tier_changed_by,
    DROP COLUMN tier_changed_at,
    DROP COLUMN tier;

DELETE FROM migrations WHERE name = '002_payments.sql';
