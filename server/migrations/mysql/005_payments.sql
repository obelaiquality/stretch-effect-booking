-- Provider codes, references and event keys compare case-sensitively (ascii_bin), the same as SQLite.
-- 005: online payments and membership (Paystack example, docs/PAYMENTS.md section 5). 004 is kept free for another branch.
CREATE TABLE payment_checkouts (
  reference       VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  user_id         CHAR(16)     NOT NULL,
  kind            VARCHAR(12)  NOT NULL,                   -- pack | membership
  pack_request_id CHAR(16)     NULL,
  amount_cents    INT          NOT NULL,
  status          VARCHAR(12)  NOT NULL DEFAULT 'pending', -- pending | success | failed | abandoned
  created_at      DATETIME     NOT NULL,
  completed_at    DATETIME     NULL,
  KEY ix_checkout_user (user_id),
  KEY ix_checkout_status (status, created_at),
  CONSTRAINT fk_checkout_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_checkout_pack FOREIGN KEY (pack_request_id) REFERENCES pack_requests(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE memberships (
  user_id           CHAR(16)     NOT NULL PRIMARY KEY,
  status            VARCHAR(12)  NOT NULL DEFAULT 'pending', -- pending | active | cancelled | attention | lapsed
  paid_until        DATETIME     NULL,
  renews            TINYINT(1)   NOT NULL DEFAULT 0,
  paid_months       INT          NOT NULL DEFAULT 0,
  started_at        DATETIME     NULL,
  customer_code     VARCHAR(60)  CHARACTER SET ascii COLLATE ascii_bin NULL,
  subscription_code VARCHAR(60)  CHARACTER SET ascii COLLATE ascii_bin NULL,
  email_token_enc   TEXT         NULL,                       -- sodium secretbox, base64
  card_last4        CHAR(4)      NULL,
  last_failure_at   DATETIME     NULL,
  updated_at        DATETIME     NOT NULL,
  UNIQUE KEY uq_member_subscription (subscription_code),
  KEY ix_member_customer (customer_code),
  CONSTRAINT fk_member_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_events (
  id           INT          AUTO_INCREMENT PRIMARY KEY,
  provider     VARCHAR(20)  NOT NULL,
  event_key    VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  type         VARCHAR(60)  NOT NULL,
  reference    VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
  user_id      CHAR(16)     NULL,
  amount_cents INT          NULL,
  outcome      VARCHAR(12)  NOT NULL,                        -- applied | duplicate | ignored | rejected
  note         VARCHAR(255) NULL,
  received_at  DATETIME     NOT NULL,
  UNIQUE KEY uq_payment_event_key (event_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE pack_requests ADD COLUMN pay_method VARCHAR(10) NOT NULL DEFAULT 'manual';
ALTER TABLE users ADD COLUMN offers_opt_in_at DATETIME NULL, ADD COLUMN offers_opt_in_source VARCHAR(30) NULL, ADD COLUMN offers_consent_version VARCHAR(10) NULL, ADD COLUMN offers_opt_out_at DATETIME NULL;

-- Demo defaults for the member price (an owner setting, a business decision): 10 % off, from the first paid month.
INSERT IGNORE INTO settings (k, v, updated_at) VALUES ('member_discount_percent', '10', UTC_TIMESTAMP());
INSERT IGNORE INTO settings (k, v, updated_at) VALUES ('member_price_after_paid_months', '1', UTC_TIMESTAMP());
