CREATE TABLE IF NOT EXISTS tlypay_settings (
    id INTEGER PRIMARY KEY,
    generation BIGINT NOT NULL DEFAULT 0,
    bootstrap_key CHAR(64), bootstrap_context CHAR(64),
    site VARCHAR(16) NOT NULL DEFAULT 'standard',
    mode VARCHAR(16) NOT NULL DEFAULT 'embedded',
    icons TEXT, coin_names SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS tlypay_connection (
    id INTEGER PRIMARY KEY,
    revision BIGINT NOT NULL DEFAULT 0,
    client_ref CHAR(23) NOT NULL,
    store_id VARCHAR(18) NOT NULL DEFAULT '',
    api_origin VARCHAR(261) NOT NULL DEFAULT '',
    widget_origin VARCHAR(261) NOT NULL DEFAULT '',
    api_key TEXT NOT NULL, secret_current TEXT, secret_pending TEXT,
    webhook_url TEXT NOT NULL, endpoint_id CHAR(18),
    display_name VARCHAR(255) NOT NULL DEFAULT '',
    store_status VARCHAR(32) NOT NULL DEFAULT '',
    currency VARCHAR(16) NOT NULL DEFAULT '', source_decimals SMALLINT,
    merchant_domain VARCHAR(255) NOT NULL DEFAULT '',
    payments_ready SMALLINT NOT NULL DEFAULT 0, payment_assets TEXT,
    ready SMALLINT NOT NULL DEFAULT 0, last_err VARCHAR(64) NOT NULL DEFAULT '',
    validated_at DATETIME, next_check_at DATETIME, created_at DATETIME, updated_at DATETIME
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS tlypay_payments (
    id INTEGER PRIMARY KEY AUTO_INCREMENT, invoice_id BIGINT NOT NULL, client_id BIGINT NOT NULL,
    gateway_id BIGINT NOT NULL, invoice_digest CHAR(64) NOT NULL,
    order_ref VARCHAR(128) NOT NULL, attempt_no INTEGER NOT NULL,
    api_origin VARCHAR(261) NOT NULL, console_origin VARCHAR(261) NOT NULL,
    store_id CHAR(18) NOT NULL, payment_id CHAR(22) UNIQUE,
    idempotency_key CHAR(64) NOT NULL UNIQUE, request_json TEXT NOT NULL,
    currency CHAR(3) NOT NULL, amount_raw VARCHAR(78) NOT NULL, source_decimals SMALLINT NOT NULL,
    status VARCHAR(32), status_version BIGINT NOT NULL DEFAULT 0, creation_err VARCHAR(64),
    credited SMALLINT NOT NULL DEFAULT 0, note VARCHAR(255), receipt_state VARCHAR(16),
    due_at DATETIME, retry_after DATETIME, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
    UNIQUE(invoice_id, attempt_no), INDEX tlypay_due(due_at, id), INDEX tlypay_order(store_id, order_ref)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS tlypay_events (
    id INTEGER PRIMARY KEY AUTO_INCREMENT, event_id CHAR(22) NOT NULL UNIQUE, payment_id CHAR(22) NOT NULL,
    body_digest CHAR(64) NOT NULL, conflict SMALLINT NOT NULL DEFAULT 0,
    signed_status VARCHAR(32) NOT NULL, signed_status_version BIGINT NOT NULL,
    processing_state VARCHAR(24) NOT NULL, attempt_count INTEGER NOT NULL,
    received_at DATETIME NOT NULL, retry_at DATETIME NOT NULL, lease_at DATETIME, lease_token CHAR(32),
    processed_at DATETIME, outcome VARCHAR(32), last_err_code VARCHAR(32),
    INDEX tlypay_event_payment(payment_id), INDEX tlypay_retry(processing_state, retry_at)
) ENGINE=InnoDB;
