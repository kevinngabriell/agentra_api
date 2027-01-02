-- Migration: subscription checkout via SumoPod (plans & payment)
--
-- subscription_payment      one row per SumoPod checkout attempt. pending_company_key is a generated
--                           column with a UNIQUE index, so a company has at most one pending payment.
-- payment_webhook_event     id is the Svix `svix-id` header; its PRIMARY KEY is the webhook idempotency guard.
--
-- Replace `agentra_dev` with the APP_SCHEMA of the target environment. Safe to re-run.

CREATE TABLE IF NOT EXISTS subscription_payment (
  id                   VARCHAR(50)  NOT NULL,
  company_id           VARCHAR(50)  NOT NULL,
  service_id           VARCHAR(50)  NOT NULL,
  subscription_id      VARCHAR(50)  NULL,
  order_id             VARCHAR(100) NOT NULL,
  gateway_payment_id   VARCHAR(100) NULL,
  payment_link_url     VARCHAR(500) NULL,
  amount               BIGINT       NOT NULL,
  fee                  BIGINT       NULL,
  net_amount           BIGINT       NULL,
  billing_cycle        ENUM('monthly','yearly') NOT NULL,
  status               ENUM('pending','completed','failed','expired') NOT NULL DEFAULT 'pending',
  pending_company_key  VARCHAR(50) GENERATED ALWAYS AS (IF(status = 'pending', company_id, NULL)) STORED,
  expires_at           DATETIME     NULL,
  paid_at              DATETIME     NULL,
  activated_at         DATETIME     NULL,
  created_by           VARCHAR(50)  NULL,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subscription_payment_order (order_id),
  UNIQUE KEY uq_subscription_payment_pending (pending_company_key),
  KEY idx_company_created (company_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_webhook_event (
  id           VARCHAR(100) NOT NULL,
  event_type   VARCHAR(50)  NOT NULL,
  order_id     VARCHAR(100) NULL,
  received_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
