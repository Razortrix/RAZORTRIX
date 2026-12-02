-- MedCare CRM - PHP 8 target DB (medcare_php8_XX): RabbitMQ outbox + audit dedup.
--
-- Apply ONCE to the PHP 8 database, as your traineeXX account, BEFORE setting
-- RABBITMQ_ENABLED=1 (with events enabled, a payment or new patient whose
-- outbox row cannot be written is rolled back):
--   mysql -h "$DB_HOST" -u traineeXX -p medcare_php8_XX < database/migrations/2026_12_02_event_outbox.sql
-- Never apply it to the legacy database. Fresh installs get the same objects
-- from database/schema_php8_tables.sql.

-- Events are written here in the SAME transaction as the payment / patient, so an
-- event exists exactly when its write committed. They are sent to RabbitMQ right
-- after the commit, or later by bin/outbox-relay.php if the broker was down.
-- payload: the full JSON message (ids and amounts only, already redacted).
CREATE TABLE IF NOT EXISTS event_outbox (
  id BIGINT NOT NULL AUTO_INCREMENT,
  tenant_id INT NOT NULL,
  message_id CHAR(32) NOT NULL,
  event VARCHAR(64) NOT NULL,
  payload TEXT NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  published_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_outbox_message (message_id),
  KEY idx_outbox_pending (published_at, id),
  KEY idx_outbox_tenant (tenant_id, created_at),
  CONSTRAINT fk_outbox_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The audit worker writes one row per RabbitMQ message: a redelivered message
-- hits this unique key and is ignored instead of creating a duplicate row.
-- Existing rows keep message_id NULL (a unique key allows many NULLs).
ALTER TABLE audit_logs
  ADD COLUMN message_id CHAR(32) DEFAULT NULL AFTER ip_address,
  ADD UNIQUE KEY uq_audit_message (message_id);
