-- hilos-framework: {"format":1,"kind":"install","units":["llm_provider_key"],"parts":[{"changeId":"20261213230907443119_HIL-2536_llm_provider_key","unit":"llm_provider_key","upSha256":"efdf90ef9c5640a642757745c735e408d58b6301b15965d1a51df5c017d53a87","downSha256":"cfe954cbd0f3f164ba732f72e0eebc0b93e07a26c0e2d837b1ea40406ec926e7"}],"upSha256":"efdf90ef9c5640a642757745c735e408d58b6301b15965d1a51df5c017d53a87","downSha256":"cfe954cbd0f3f164ba732f72e0eebc0b93e07a26c0e2d837b1ea40406ec926e7"}
-- Private overrides for remote LLM providers (HIL-2536).
CREATE TABLE `hilos_llm_provider_key` (
    `provider` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `api_key` VARBINARY(4096) NULL DEFAULT NULL,
    PRIMARY KEY (`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
