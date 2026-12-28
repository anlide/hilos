-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261227022138731023_HIL-2748_visit_publication","unit":"analytics","upSha256":"5fe1894d98a0103f3792ee046928b3d94387eb0a161f267fd05a459a3df9895e","downSha256":"4a4c99f18eef67d67e0d933f2103b849ea21c5993c316f3e546afc86c755dd4a"}],"upSha256":"5fe1894d98a0103f3792ee046928b3d94387eb0a161f267fd05a459a3df9895e","downSha256":"4a4c99f18eef67d67e0d933f2103b849ea21c5993c316f3e546afc86c755dd4a"}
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

CREATE TABLE `hilos_analytics_visit_head` (
    `id` BIGINT UNSIGNED NOT NULL,
    `leader_node_id` VARCHAR(64) DEFAULT NULL,
    `placement_term` BIGINT UNSIGNED DEFAULT NULL,
    `placement_sequence` BIGINT UNSIGNED DEFAULT NULL,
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
    `next_visit_no` BIGINT UNSIGNED NOT NULL,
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
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_anchor_connection` (`record_id`, `connection_id`),
    KEY `idx_ha_visit_anchor_connection` (`connection_id`, `record_id`),
    CONSTRAINT `fk_ha_visit_anchor_record` FOREIGN KEY (`record_id`) REFERENCES `hilos_analytics_visit_record` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO `hilos_analytics_visit_input` (`id`, `kind`) VALUES (1, 'guard');
