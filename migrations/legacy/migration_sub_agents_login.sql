-- =============================================================================
-- Migration: Sub-agent login and WhatsApp digest opt-out (v1.7.1)
-- =============================================================================
-- sub_agents.user_id            the sub-agent's login (movira_core.app_user.user_id).
--                               NULL = no login. A user linked here is a sub-agent: the API
--                               limits it to GET /sub-agents/me/* and /users/me
--                               (helpers/access.php). The account reuses the creating
--                               agent's app_role_id, so no new row in the shared app_role
--                               table is needed.
-- sub_agents.wa_digest_enabled  1 = the renewal-reminder digest for this sub-agent's
--                               policies goes to the sub-agent's own WhatsApp number;
--                               0 = it goes to the company number instead.
--
-- Run against the Agentra app schema, once. The ALTER is not idempotent.
-- Deploy the API after running it: the access check reads sub_agents.user_id on every request.
-- =============================================================================

ALTER TABLE `sub_agents`
  ADD COLUMN `user_id`           varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Login: movira_core.app_user.user_id',
  ADD COLUMN `wa_digest_enabled` tinyint(1)  NOT NULL DEFAULT '1' COMMENT 'Renewal digest goes to the sub-agent own WhatsApp',
  ADD UNIQUE KEY `uq_sub_agent_user` (`user_id`);
