-- Migration: Create Hilos analytics tables (stub/reference)
-- Copy this SQL to project migration (e.g. 015_create_hilos_analytics.sql)

CREATE TABLE `hilos_analytics_user_agent` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `sha1_hash` BINARY(20) NOT NULL,
    `value` TEXT NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_ua_hash` (`sha1_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_accept_language` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `sha1_hash` BINARY(20) NOT NULL,
    `value` TEXT NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_al_hash` (`sha1_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_page` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `page_name` VARCHAR(100) NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_page_name` (`page_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_page_params` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `sha1_hash` BINARY(20) NOT NULL,
    `params_json` JSON NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_page_params_hash` (`sha1_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_action_name` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_action_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_signal_name` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_signal_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_cron_name` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_cron_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_payload_json` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `sha1_hash` BINARY(20) NOT NULL,
    `payload_json` JSON NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_payload_hash` (`sha1_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_browser_session` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_token` VARCHAR(100) NOT NULL,
    `user_identity_type` VARCHAR(50) DEFAULT NULL,
    `user_identity_value` VARCHAR(255) DEFAULT NULL,
    `current_user_agent_id` BIGINT UNSIGNED DEFAULT NULL,
    `current_accept_language_id` BIGINT UNSIGNED DEFAULT NULL,
    `first_seen_ts` BIGINT NOT NULL,
    `last_seen_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_browser_session_token` (`session_token`),
    KEY `idx_ha_browser_identity` (`user_identity_type`, `user_identity_value`),
    KEY `idx_ha_browser_last_seen` (`last_seen_ts`),
    KEY `idx_ha_browser_user_agent` (`current_user_agent_id`),
    KEY `idx_ha_browser_accept_language` (`current_accept_language_id`),
    CONSTRAINT `fk_ha_browser_user_agent` FOREIGN KEY (`current_user_agent_id`) REFERENCES `hilos_analytics_user_agent` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_browser_accept_language` FOREIGN KEY (`current_accept_language_id`) REFERENCES `hilos_analytics_accept_language` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_browser_session_alias` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `old_token` VARCHAR(100) NOT NULL,
    `new_token` VARCHAR(100) NOT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_browser_alias_old_token` (`old_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_browser_session_user_agent_change` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `browser_session_id` BIGINT UNSIGNED NOT NULL,
    `old_user_agent_id` BIGINT UNSIGNED DEFAULT NULL,
    `new_user_agent_id` BIGINT UNSIGNED NOT NULL,
    `changed_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_browser_ua_change_session_ts` (`browser_session_id`, `changed_ts`),
    KEY `idx_ha_browser_ua_change_old` (`old_user_agent_id`),
    KEY `idx_ha_browser_ua_change_new` (`new_user_agent_id`),
    CONSTRAINT `fk_ha_browser_ua_change_session` FOREIGN KEY (`browser_session_id`) REFERENCES `hilos_analytics_browser_session` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_browser_ua_change_old` FOREIGN KEY (`old_user_agent_id`) REFERENCES `hilos_analytics_user_agent` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_browser_ua_change_new` FOREIGN KEY (`new_user_agent_id`) REFERENCES `hilos_analytics_user_agent` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_browser_session_accept_language_change` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `browser_session_id` BIGINT UNSIGNED NOT NULL,
    `old_accept_language_id` BIGINT UNSIGNED DEFAULT NULL,
    `new_accept_language_id` BIGINT UNSIGNED NOT NULL,
    `changed_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_browser_al_change_session_ts` (`browser_session_id`, `changed_ts`),
    KEY `idx_ha_browser_al_change_old` (`old_accept_language_id`),
    KEY `idx_ha_browser_al_change_new` (`new_accept_language_id`),
    CONSTRAINT `fk_ha_browser_al_change_session` FOREIGN KEY (`browser_session_id`) REFERENCES `hilos_analytics_browser_session` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_browser_al_change_old` FOREIGN KEY (`old_accept_language_id`) REFERENCES `hilos_analytics_accept_language` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_browser_al_change_new` FOREIGN KEY (`new_accept_language_id`) REFERENCES `hilos_analytics_accept_language` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_ws_connection` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `browser_session_id` BIGINT UNSIGNED DEFAULT NULL,
    `accept_key` VARCHAR(100) NOT NULL,
    `opened_ipv4` INT UNSIGNED DEFAULT NULL,
    `opened_ipv6` BINARY(16) DEFAULT NULL,
    `opened_ts` BIGINT NOT NULL,
    `closed_ts` BIGINT DEFAULT NULL,
    `node_id` VARCHAR(64) DEFAULT NULL,
    `run_key` BINARY(16) DEFAULT NULL,
    `last_present_ts` BIGINT DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_ws_accept_key` (`accept_key`),
    KEY `idx_ha_ws_browser_session` (`browser_session_id`),
    KEY `idx_ha_ws_opened_ts` (`opened_ts`),
    KEY `idx_ha_ws_run` (`node_id`, `run_key`),
    CONSTRAINT `fk_ha_ws_browser_session` FOREIGN KEY (`browser_session_id`) REFERENCES `hilos_analytics_browser_session` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_browser_entry` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `entry_key` BINARY(16) NOT NULL,
    `ws_connection_id` BIGINT UNSIGNED NOT NULL,
    `created_ts` BIGINT NOT NULL,
    `referrer_domain` VARCHAR(253) DEFAULT NULL,
    `utm_source` VARCHAR(255) DEFAULT NULL,
    `utm_medium` VARCHAR(255) DEFAULT NULL,
    `utm_campaign` VARCHAR(255) DEFAULT NULL,
    `utm_term` VARCHAR(255) DEFAULT NULL,
    `utm_content` VARCHAR(255) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_browser_entry_key` (`entry_key`),
    KEY `idx_ha_browser_entry_conn_ts` (`ws_connection_id`, `created_ts`),
    CONSTRAINT `fk_ha_browser_entry_conn` FOREIGN KEY (`ws_connection_id`) REFERENCES `hilos_analytics_ws_connection` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_ws_connection_ipv4_change` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ws_connection_id` BIGINT UNSIGNED NOT NULL,
    `old_ipv4` INT UNSIGNED DEFAULT NULL,
    `new_ipv4` INT UNSIGNED DEFAULT NULL,
    `changed_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_ws_ipv4_change_conn_ts` (`ws_connection_id`, `changed_ts`),
    CONSTRAINT `fk_ha_ws_ipv4_change_conn` FOREIGN KEY (`ws_connection_id`) REFERENCES `hilos_analytics_ws_connection` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_ws_connection_ipv6_change` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ws_connection_id` BIGINT UNSIGNED NOT NULL,
    `old_ipv6` BINARY(16) DEFAULT NULL,
    `new_ipv6` BINARY(16) DEFAULT NULL,
    `changed_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_ws_ipv6_change_conn_ts` (`ws_connection_id`, `changed_ts`),
    CONSTRAINT `fk_ha_ws_ipv6_change_conn` FOREIGN KEY (`ws_connection_id`) REFERENCES `hilos_analytics_ws_connection` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_page_session` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_key` BINARY(16) DEFAULT NULL,
    `ws_connection_id` BIGINT UNSIGNED NOT NULL,
    `page_id` BIGINT UNSIGNED NOT NULL,
    `page_params_id` BIGINT UNSIGNED DEFAULT NULL,
    `opened_ts` BIGINT NOT NULL,
    `closed_ts` BIGINT DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_page_session_key` (`session_key`),
    KEY `idx_ha_page_session_conn_ts` (`ws_connection_id`, `opened_ts`),
    KEY `idx_ha_page_session_page` (`page_id`),
    KEY `idx_ha_page_session_params` (`page_params_id`),
    CONSTRAINT `fk_ha_page_session_conn` FOREIGN KEY (`ws_connection_id`) REFERENCES `hilos_analytics_ws_connection` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_page_session_page` FOREIGN KEY (`page_id`) REFERENCES `hilos_analytics_page` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_page_session_params` FOREIGN KEY (`page_params_id`) REFERENCES `hilos_analytics_page_params` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_page_view` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `page_key` BINARY(16) NOT NULL,
    `view_no` INT UNSIGNED NOT NULL,
    `page_opening_key` BINARY(16) NOT NULL,
    `page_view_kind` VARCHAR(16) NOT NULL,
    `page_params_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_page_view_source` (`page_key`, `view_no`),
    KEY `idx_ha_page_view_opening` (`page_opening_key`),
    KEY `idx_ha_page_view_params` (`page_params_id`),
    CONSTRAINT `fk_ha_page_view_params` FOREIGN KEY (`page_params_id`) REFERENCES `hilos_analytics_page_params` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_person_event` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `subject_user_id` BIGINT UNSIGNED DEFAULT NULL,
    `session_id` BIGINT UNSIGNED DEFAULT NULL,
    `browser_session_id` BIGINT UNSIGNED DEFAULT NULL,
    `event_kind` VARCHAR(24) NOT NULL,
    `action_name_id` BIGINT UNSIGNED DEFAULT NULL,
    `page_id` BIGINT UNSIGNED DEFAULT NULL,
    `page_params_id` BIGINT UNSIGNED DEFAULT NULL,
    `ipv4` INT UNSIGNED DEFAULT NULL,
    `ipv6` BINARY(16) DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    `action_key` BINARY(16) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_person_event_action_key` (`action_key`),
    KEY `idx_ha_person_user_ts_id` (`user_id`, `created_ts`, `id`),
    KEY `idx_ha_person_session_ts_id` (`session_id`, `created_ts`, `id`),
    KEY `idx_ha_person_browser` (`browser_session_id`),
    KEY `idx_ha_person_action` (`action_name_id`),
    KEY `idx_ha_person_page` (`page_id`),
    KEY `idx_ha_person_params` (`page_params_id`),
    CONSTRAINT `fk_ha_person_browser` FOREIGN KEY (`browser_session_id`) REFERENCES `hilos_analytics_browser_session` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_person_action` FOREIGN KEY (`action_name_id`) REFERENCES `hilos_analytics_action_name` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_person_page` FOREIGN KEY (`page_id`) REFERENCES `hilos_analytics_page` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_person_params` FOREIGN KEY (`page_params_id`) REFERENCES `hilos_analytics_page_params` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_worker_session` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_key` BINARY(16) DEFAULT NULL,
    `worker_index` INT UNSIGNED NOT NULL,
    `is_monopolistic` TINYINT(1) NOT NULL DEFAULT 0,
    `started_ts` BIGINT NOT NULL,
    `stopped_ts` BIGINT DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_worker_session_key` (`session_key`),
    KEY `idx_ha_worker_index_started` (`worker_index`, `started_ts`),
    KEY `idx_ha_worker_started_ts` (`started_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_agent_session` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_key` BINARY(16) DEFAULT NULL,
    `worker_session_id` BIGINT UNSIGNED NOT NULL,
    `agent_type` VARCHAR(50) NOT NULL,
    `agent_index` VARCHAR(50) DEFAULT NULL,
    `started_ts` BIGINT NOT NULL,
    `stopped_ts` BIGINT DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_agent_session_key` (`session_key`),
    KEY `idx_ha_agent_worker` (`worker_session_id`),
    KEY `idx_ha_agent_type_index` (`agent_type`, `agent_index`),
    KEY `idx_ha_agent_started_ts` (`started_ts`),
    CONSTRAINT `fk_ha_agent_worker_session` FOREIGN KEY (`worker_session_id`) REFERENCES `hilos_analytics_worker_session` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_user_action` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `action_key` BINARY(16) DEFAULT NULL,
    `ws_connection_id` BIGINT UNSIGNED NOT NULL,
    `page_session_id` BIGINT UNSIGNED DEFAULT NULL,
    `action_name_id` BIGINT UNSIGNED NOT NULL,
    `payload_json_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    `page_key` BINARY(16) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_user_action_key` (`action_key`),
    KEY `idx_ha_user_action_conn_ts` (`ws_connection_id`, `created_ts`),
    KEY `idx_ha_user_action_page_session` (`page_session_id`),
    KEY `idx_ha_user_action_name` (`action_name_id`),
    KEY `idx_ha_user_action_payload` (`payload_json_id`),
    KEY `idx_ha_user_action_page_key` (`page_key`, `ws_connection_id`),
    CONSTRAINT `fk_ha_user_action_conn` FOREIGN KEY (`ws_connection_id`) REFERENCES `hilos_analytics_ws_connection` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_user_action_page_session` FOREIGN KEY (`page_session_id`) REFERENCES `hilos_analytics_page_session` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_user_action_name` FOREIGN KEY (`action_name_id`) REFERENCES `hilos_analytics_action_name` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_user_action_payload` FOREIGN KEY (`payload_json_id`) REFERENCES `hilos_analytics_payload_json` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_user_action_actor` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `action_key` BINARY(16) NOT NULL,
    `actor_kind` VARCHAR(16) NOT NULL,
    `user_id` BIGINT UNSIGNED DEFAULT NULL,
    `subject_user_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_user_action_actor_key` (`action_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_agent_user_action` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `agent_session_id` BIGINT UNSIGNED NOT NULL,
    `user_action_id` BIGINT UNSIGNED DEFAULT NULL,
    `user_action_key` BINARY(16) DEFAULT NULL,
    `signal_name_id` BIGINT UNSIGNED NOT NULL,
    `payload_json_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_agent_user_action_agent_ts` (`agent_session_id`, `created_ts`),
    KEY `idx_ha_agent_user_action_user_action` (`user_action_id`),
    KEY `idx_ha_agent_user_action_cause_key` (`user_action_key`),
    KEY `idx_ha_agent_user_action_signal` (`signal_name_id`),
    KEY `idx_ha_agent_user_action_payload` (`payload_json_id`),
    CONSTRAINT `fk_ha_agent_user_action_agent` FOREIGN KEY (`agent_session_id`) REFERENCES `hilos_analytics_agent_session` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_agent_user_action_user_action` FOREIGN KEY (`user_action_id`) REFERENCES `hilos_analytics_user_action` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_agent_user_action_signal` FOREIGN KEY (`signal_name_id`) REFERENCES `hilos_analytics_signal_name` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_agent_user_action_payload` FOREIGN KEY (`payload_json_id`) REFERENCES `hilos_analytics_payload_json` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_agent_system_signal` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `agent_session_id` BIGINT UNSIGNED NOT NULL,
    `signal_name_id` BIGINT UNSIGNED NOT NULL,
    `payload_json_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_agent_system_signal_agent_ts` (`agent_session_id`, `created_ts`),
    KEY `idx_ha_agent_system_signal_name` (`signal_name_id`),
    KEY `idx_ha_agent_system_signal_payload` (`payload_json_id`),
    CONSTRAINT `fk_ha_agent_system_signal_agent` FOREIGN KEY (`agent_session_id`) REFERENCES `hilos_analytics_agent_session` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_agent_system_signal_name` FOREIGN KEY (`signal_name_id`) REFERENCES `hilos_analytics_signal_name` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_agent_system_signal_payload` FOREIGN KEY (`payload_json_id`) REFERENCES `hilos_analytics_payload_json` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_agent_cron_signal` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `agent_session_id` BIGINT UNSIGNED NOT NULL,
    `cron_name_id` BIGINT UNSIGNED NOT NULL,
    `payload_json_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_agent_cron_signal_agent_ts` (`agent_session_id`, `created_ts`),
    KEY `idx_ha_agent_cron_signal_name` (`cron_name_id`),
    KEY `idx_ha_agent_cron_signal_payload` (`payload_json_id`),
    CONSTRAINT `fk_ha_agent_cron_signal_agent` FOREIGN KEY (`agent_session_id`) REFERENCES `hilos_analytics_agent_session` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_agent_cron_signal_name` FOREIGN KEY (`cron_name_id`) REFERENCES `hilos_analytics_cron_name` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_agent_cron_signal_payload` FOREIGN KEY (`payload_json_id`) REFERENCES `hilos_analytics_payload_json` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_worker_system_signal` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `worker_session_id` BIGINT UNSIGNED NOT NULL,
    `signal_name_id` BIGINT UNSIGNED NOT NULL,
    `payload_json_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_worker_system_signal_worker_ts` (`worker_session_id`, `created_ts`),
    KEY `idx_ha_worker_system_signal_name` (`signal_name_id`),
    KEY `idx_ha_worker_system_signal_payload` (`payload_json_id`),
    CONSTRAINT `fk_ha_worker_system_signal_worker` FOREIGN KEY (`worker_session_id`) REFERENCES `hilos_analytics_worker_session` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_worker_system_signal_name` FOREIGN KEY (`signal_name_id`) REFERENCES `hilos_analytics_signal_name` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_worker_system_signal_payload` FOREIGN KEY (`payload_json_id`) REFERENCES `hilos_analytics_payload_json` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_api_request` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_key` BINARY(16) DEFAULT NULL,
    `browser_session_id` BIGINT UNSIGNED DEFAULT NULL,
    `method` VARCHAR(10) NOT NULL,
    `path` VARCHAR(255) NOT NULL,
    `params_json_id` BIGINT UNSIGNED DEFAULT NULL,
    `status_code` SMALLINT UNSIGNED DEFAULT NULL,
    `duration_ms` INT UNSIGNED DEFAULT NULL,
    `started_ts` BIGINT NOT NULL,
    `finished_ts` BIGINT DEFAULT NULL,
    `ipv4` INT UNSIGNED DEFAULT NULL,
    `ipv6` BINARY(16) DEFAULT NULL,
    `user_agent_id` BIGINT UNSIGNED DEFAULT NULL,
    `accept_language_id` BIGINT UNSIGNED DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_api_request_key` (`request_key`),
    KEY `idx_ha_api_browser_ts` (`browser_session_id`, `started_ts`),
    KEY `idx_ha_api_path` (`path`),
    KEY `idx_ha_api_params` (`params_json_id`),
    KEY `idx_ha_api_user_agent` (`user_agent_id`),
    KEY `idx_ha_api_accept_language` (`accept_language_id`),
    CONSTRAINT `fk_ha_api_browser_session` FOREIGN KEY (`browser_session_id`) REFERENCES `hilos_analytics_browser_session` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_api_params` FOREIGN KEY (`params_json_id`) REFERENCES `hilos_analytics_page_params` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_api_user_agent` FOREIGN KEY (`user_agent_id`) REFERENCES `hilos_analytics_user_agent` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ha_api_accept_language` FOREIGN KEY (`accept_language_id`) REFERENCES `hilos_analytics_accept_language` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_api_agent_action` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `api_request_id` BIGINT UNSIGNED DEFAULT NULL,
    `api_request_key` BINARY(16) DEFAULT NULL,
    `agent_session_id` BIGINT UNSIGNED NOT NULL,
    `signal_name_id` BIGINT UNSIGNED NOT NULL,
    `payload_json_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_api_agent_action_api_ts` (`api_request_id`, `created_ts`),
    KEY `idx_ha_api_agent_action_cause_key` (`api_request_key`),
    KEY `idx_ha_api_agent_action_agent` (`agent_session_id`),
    KEY `idx_ha_api_agent_action_signal` (`signal_name_id`),
    KEY `idx_ha_api_agent_action_payload` (`payload_json_id`),
    CONSTRAINT `fk_ha_api_agent_action_api` FOREIGN KEY (`api_request_id`) REFERENCES `hilos_analytics_api_request` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_api_agent_action_agent` FOREIGN KEY (`agent_session_id`) REFERENCES `hilos_analytics_agent_session` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ha_api_agent_action_signal` FOREIGN KEY (`signal_name_id`) REFERENCES `hilos_analytics_signal_name` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_ha_api_agent_action_payload` FOREIGN KEY (`payload_json_id`) REFERENCES `hilos_analytics_payload_json` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_journal_file` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `node_id` VARCHAR(64) NOT NULL,
    `file_name` VARCHAR(100) NOT NULL,
    `record_count` INT UNSIGNED NOT NULL,
    `loaded_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_journal_file` (`node_id`, `file_name`),
    KEY `idx_ha_journal_file_loaded_ts` (`loaded_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_loss` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `node_id` VARCHAR(64) NOT NULL,
    `reason` VARCHAR(32) NOT NULL,
    `event_count` INT UNSIGNED NOT NULL,
    `from_ts` BIGINT NOT NULL,
    `to_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_loss_from_ts` (`from_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_setting_change` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `change_key` BINARY(16) NOT NULL,
    `setting_key` VARCHAR(100) NOT NULL,
    `operation` VARCHAR(16) NOT NULL,
    `changed_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_setting_change_key` (`change_key`),
    KEY `idx_ha_setting_change_setting_ts` (`setting_key`, `changed_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_ws_run_end` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `node_id` VARCHAR(64) NOT NULL,
    `run_key` BINARY(16) NOT NULL,
    `ended_by_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_ws_run_end` (`node_id`, `run_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_input` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `kind` VARCHAR(24) NOT NULL,
    `file_id` BIGINT UNSIGNED DEFAULT NULL,
    `browser_session_id` BIGINT UNSIGNED DEFAULT NULL,
    `target_session_id` BIGINT UNSIGNED DEFAULT NULL,
    `run_end_id` BIGINT UNSIGNED DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_visit_input_kind` (`kind`, `id`),
    KEY `idx_ha_visit_input_session` (`browser_session_id`, `id`),
    KEY `idx_ha_visit_input_target` (`target_session_id`, `id`),
    KEY `idx_ha_visit_input_file` (`file_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_journal_progress` (
    `node_id` VARCHAR(64) NOT NULL,
    `watch_key` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `covered_through_ts` BIGINT NULL DEFAULT NULL,
    `confirmed_ts` BIGINT NULL DEFAULT NULL,
    `quiet` TINYINT(1) NULL DEFAULT NULL,
    `gap_file` VARCHAR(100) NULL DEFAULT NULL,
    PRIMARY KEY (`node_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_head` (
    `id` BIGINT UNSIGNED NOT NULL,
    `leader_node_id` VARCHAR(64) DEFAULT NULL,
    `placement_term` BIGINT UNSIGNED DEFAULT NULL,
    `placement_sequence` BIGINT UNSIGNED DEFAULT NULL,
    `master_start` CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    `start_sequence` BIGINT UNSIGNED NOT NULL,
    `owner_epoch` BIGINT UNSIGNED NOT NULL,
    `owner_key` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `attempt` BIGINT UNSIGNED NOT NULL,
    `rule_version` BIGINT UNSIGNED NOT NULL,
    `gap_ms` BIGINT UNSIGNED NOT NULL,
    `phase` VARCHAR(24) NOT NULL,
    `build_generation` BIGINT UNSIGNED NOT NULL,
    `published_generation` BIGINT UNSIGNED DEFAULT NULL,
    `published_attempt` BIGINT UNSIGNED DEFAULT NULL,
    `through_input_id` BIGINT UNSIGNED DEFAULT NULL,
    `covered_through_ts` BIGINT DEFAULT NULL,
    `through_loss_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `next_visit_no` BIGINT UNSIGNED NOT NULL,
    `restore_attempt_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    `restore_freeze_id` TEXT NULL,
    PRIMARY KEY (`id`),
    CONSTRAINT `chk_ha_visit_head_one_row` CHECK (`id` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_snapshot` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `browser_session_id` BIGINT UNSIGNED DEFAULT NULL,
    `from_generation` BIGINT UNSIGNED NOT NULL,
    `until_generation` BIGINT UNSIGNED DEFAULT NULL,
    `observed_input_id` BIGINT UNSIGNED NOT NULL,
    `incomplete` TINYINT(1) NOT NULL,
    `undecided` TINYINT(1) NOT NULL,
    `needs_liveness` TINYINT(1) NOT NULL,
    `has_provisional` TINYINT(1) NOT NULL,
    `user_trace_count` BIGINT UNSIGNED NULL DEFAULT NULL,
    `cube_slice_count` BIGINT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_snapshot_session` (`browser_session_id`, `from_generation`),
    KEY `idx_ha_visit_snapshot_from` (`from_generation`, `browser_session_id`),
    KEY `idx_ha_visit_snapshot_until` (`until_generation`, `id`),
    KEY `idx_ha_visit_snapshot_liveness` (`needs_liveness`, `browser_session_id`),
    KEY `idx_ha_visit_snapshot_provisional` (`has_provisional`, `browser_session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_record` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `snapshot_id` BIGINT UNSIGNED NOT NULL,
    `visit_no` BIGINT UNSIGNED NOT NULL,
    `participant_kind` VARCHAR(24) NOT NULL,
    `user_id` BIGINT UNSIGNED DEFAULT NULL,
    `subject_user_id` BIGINT UNSIGNED DEFAULT NULL,
    `started_ts` BIGINT NOT NULL,
    `last_present_ts` BIGINT NOT NULL,
    `ended_by_ts` BIGINT DEFAULT NULL,
    `ended_ts` BIGINT DEFAULT NULL,
    `end_kind` VARCHAR(24) NOT NULL,
    `incomplete` TINYINT(1) NOT NULL,
    `view_count` BIGINT UNSIGNED NOT NULL,
    `action_count` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_record_number` (`snapshot_id`, `visit_no`),
    KEY `idx_ha_visit_record_number` (`visit_no`, `snapshot_id`),
    KEY `idx_ha_visit_record_start` (`started_ts`, `visit_no`),
    KEY `idx_ha_visit_record_user` (`user_id`, `started_ts`, `visit_no`),
    CONSTRAINT `fk_ha_visit_record_snapshot` FOREIGN KEY (`snapshot_id`) REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_event` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id` BIGINT UNSIGNED NOT NULL,
    `position` BIGINT UNSIGNED NOT NULL,
    `created_ts` BIGINT NOT NULL,
    `kind` VARCHAR(24) NOT NULL,
    `action_key` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `action_name` VARCHAR(100) DEFAULT NULL,
    `page_key` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `view_no` INT UNSIGNED DEFAULT NULL,
    `page_opening_key` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `page_name` VARCHAR(100) DEFAULT NULL,
    `session_id` BIGINT UNSIGNED DEFAULT NULL,
    `user_id` BIGINT UNSIGNED DEFAULT NULL,
    `subject_user_id` BIGINT UNSIGNED DEFAULT NULL,
    `occurrence` BIGINT UNSIGNED DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_event_position` (`record_id`, `position`),
    KEY `idx_ha_visit_event_action` (`action_key`, `record_id`),
    KEY `idx_ha_visit_event_view` (`page_key`, `view_no`),
    KEY `idx_ha_visit_event_time` (`record_id`, `created_ts`, `position`),
    CONSTRAINT `fk_ha_visit_event_record` FOREIGN KEY (`record_id`) REFERENCES `hilos_analytics_visit_record` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_anchor` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id` BIGINT UNSIGNED NOT NULL,
    `connection_id` BIGINT UNSIGNED NOT NULL,
    `started_ts` BIGINT NULL DEFAULT NULL,
    `last_present_ts` BIGINT NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_anchor_connection` (`record_id`, `connection_id`),
    KEY `idx_ha_visit_anchor_connection` (`connection_id`, `record_id`),
    CONSTRAINT `fk_ha_visit_anchor_record` FOREIGN KEY (`record_id`) REFERENCES `hilos_analytics_visit_record` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_hold` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `snapshot_id` BIGINT UNSIGNED NOT NULL,
    `visit_no` BIGINT UNSIGNED NOT NULL,
    `participant_kind` VARCHAR(24) NOT NULL,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `subject_user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `connection_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `started_ts` BIGINT NULL DEFAULT NULL,
    `last_present_ts` BIGINT NULL DEFAULT NULL,
    `source_key` VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_visit_hold_snapshot` (`snapshot_id`, `id`),
    KEY `idx_ha_visit_hold_number` (`visit_no`, `snapshot_id`),
    CONSTRAINT `fk_ha_visit_hold_snapshot` FOREIGN KEY (`snapshot_id`) REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_user_trace` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `snapshot_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_user_trace` (`snapshot_id`, `user_id`),
    CONSTRAINT `fk_ha_visit_user_trace_snapshot` FOREIGN KEY (`snapshot_id`) REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_visit_slice` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `snapshot_id` BIGINT UNSIGNED NOT NULL,
    `visit_seq` BIGINT UNSIGNED NOT NULL,
    `started_ts` BIGINT NOT NULL,
    `valid_from_ts` BIGINT NOT NULL,
    `valid_until_ts` BIGINT NULL DEFAULT NULL,
    `participant_group` VARCHAR(16) NOT NULL,
    `end_kind` VARCHAR(16) NOT NULL,
    `ended_ts` BIGINT NULL DEFAULT NULL,
    `last_present_ts` BIGINT NULL DEFAULT NULL,
    `ended_by_ts` BIGINT NULL DEFAULT NULL,
    `incomplete` TINYINT(1) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_slice_from` (`snapshot_id`, `visit_seq`, `valid_from_ts`),
    KEY `idx_ha_visit_slice_read` (`valid_from_ts`, `id`),
    CONSTRAINT `fk_ha_visit_slice_snapshot` FOREIGN KEY (`snapshot_id`) REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO `hilos_analytics_visit_input` (`id`, `kind`) VALUES (1, 'guard');
