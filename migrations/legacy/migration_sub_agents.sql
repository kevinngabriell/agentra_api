-- =============================================================================
-- Migration: Sub-agent / referral network (v1.7.0)
-- =============================================================================
-- sub_agents              one row per sub-agent of a company. A sub-agent is a
--                         contact record, not a login: customers.referred_by_agent_id
--                         and policies.issuing_agent_id now hold sub_agents.sub_agent_id
--                         (NULL = the main agent directly).
-- sub_agent_insurer_rates optional per-insurer override of the sub-agent's split.
-- commissions             gains sub_agent_id, sub_agent_split_rate and
--                         sub_agent_amount: the share of the gross commission that is
--                         passed on to the sub-agent, snapshotted when the commission
--                         row is created. The main agent keeps
--                         expected_amount - sub_agent_amount.
--
-- split_rate is a percentage (0-100) of the gross commission handed to the
-- sub-agent. Resolution order: per-insurer rate, then the sub-agent default, then 0.
--
-- Run against the Agentra app schema, once. The ALTER is not idempotent.
-- Existing rows whose issuing_agent_id/referred_by_agent_id are app_user ids are left
-- as they are: they simply match no sub-agent.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `sub_agents` (
  `sub_agent_id`       varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id`         varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK → app_company.company_id (tenant scope)',
  `agent_code`         varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Unique per company',
  `full_name`          varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `phone_number`       varchar(30)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `whatsapp_number`    varchar(30)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email`              varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `joined_date`        date         DEFAULT NULL,
  `status`             enum('active','inactive') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `default_split_rate` decimal(5,2) NOT NULL DEFAULT '0.00' COMMENT '% of the gross commission paid to the sub-agent',
  `notes`              text         COLLATE utf8mb4_unicode_ci,
  `created_by`         varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at`         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by`         varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at`         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`sub_agent_id`),
  UNIQUE KEY `uq_sub_agent_code` (`company_id`, `agent_code`),
  KEY `idx_sub_agent_company_status` (`company_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sub_agent_insurer_rates` (
  `sub_agent_id` varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `insurer_id`   varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
  `split_rate`   decimal(5,2) NOT NULL,
  `updated_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`sub_agent_id`, `insurer_id`),
  CONSTRAINT `fk_sair_sub_agent` FOREIGN KEY (`sub_agent_id`) REFERENCES `sub_agents` (`sub_agent_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sair_insurer`   FOREIGN KEY (`insurer_id`)   REFERENCES `insurers` (`insurer_id`)     ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `commissions`
  ADD COLUMN `sub_agent_id`         varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Sub-agent who issued the policy, snapshot',
  ADD COLUMN `sub_agent_split_rate` decimal(5,2) DEFAULT NULL COMMENT '% of expected_amount passed to the sub-agent, snapshot',
  ADD COLUMN `sub_agent_amount`     bigint       NOT NULL DEFAULT '0' COMMENT 'IDR owed to the sub-agent: expected_amount × split rate',
  ADD KEY `idx_commission_sub_agent` (`sub_agent_id`);
