-- Select the intended database first (locally: wbdv_db on port 3307).
-- New tables only; this migration does not change orders or move any funds.
CREATE TABLE IF NOT EXISTS card_checkout_sessions (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    request_key CHAR(64) NOT NULL,
    request_json LONGTEXT NOT NULL,
    expected_amount BIGINT UNSIGNED NOT NULL,
    livemode TINYINT(1) NOT NULL,
    session_id VARCHAR(100) NULL,
    checkout_url TEXT NULL,
    confirmed_payment_id VARCHAR(100) NULL,
    verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_card_request (request_key),
    UNIQUE KEY uq_card_session (session_id),
    UNIQUE KEY uq_card_payment (confirmed_payment_id),
    CONSTRAINT fk_card_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS card_webhook_payments (
    payment_id VARCHAR(100) NOT NULL PRIMARY KEY,
    event_id VARCHAR(100) NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    session_id VARCHAR(100) NOT NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_card_webhook_event (event_id),
    CONSTRAINT fk_card_webhook_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;
