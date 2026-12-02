-- Select the intended database first. No order/payment values are changed.
CREATE TABLE IF NOT EXISTS card_payment_intents (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    request_key CHAR(64) NOT NULL,
    request_json LONGTEXT NOT NULL,
    expected_amount BIGINT UNSIGNED NOT NULL,
    livemode TINYINT(1) NOT NULL,
    merchant_key_hash CHAR(64) NOT NULL,
    intent_id VARCHAR(100) NULL,
    client_key VARCHAR(512) NULL,
    confirmed_payment_id VARCHAR(100) NULL,
    verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_inline_card_request (request_key),
    UNIQUE KEY uq_inline_card_intent (intent_id),
    UNIQUE KEY uq_inline_card_payment (confirmed_payment_id),
    CONSTRAINT fk_inline_card_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB;
