-- Private overrides for remote LLM providers (HIL-2536).
CREATE TABLE `hilos_llm_provider_key` (
    `provider` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `api_key` VARBINARY(4096) NULL DEFAULT NULL,
    PRIMARY KEY (`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
