-- hilos-framework: {"format":1,"kind":"install","units":["webauthn_rp"],"parts":[{"changeId":"20261223220330382632_HIL-2819_webauthn_rp","unit":"webauthn_rp","upSha256":"001b1df2243806ad5b10cc6758dd1fee3527e581e8f4a0439c8cafb706172e4a","downSha256":"eadc8213abb429602cbd8a66fa45a0460bd3919e8fba093d04f19708b0444e42"}],"upSha256":"001b1df2243806ad5b10cc6758dd1fee3527e581e8f4a0439c8cafb706172e4a","downSha256":"eadc8213abb429602cbd8a66fa45a0460bd3919e8fba093d04f19708b0444e42"}
-- Migration: Create hilos_webauthn_rp table (stub/reference)
-- Copy this SQL to project migration (e.g. 0NN_create_hilos_webauthn_rp.sql)
--
-- The domain this installation registers passkeys under, the WebAuthn rpId (HIL-2819).
-- One row, id always 1. Only the users library writes it: once when the installation first
-- needs the value, and again when the database is opened in another environment.
--
-- A passkey answers only to the domain it was registered under, so the value has to outlive
-- a change of the public address: it is stored, not derived from HILOS_ORIGINS on each read.
-- It lives in the database beside the credentials it belongs to, so a restore into the same
-- environment brings both back together. The environment column names where the value was
-- written: a copy of the database opened in another environment takes a domain of its own.
CREATE TABLE `hilos_webauthn_rp` (
    `id` TINYINT UNSIGNED NOT NULL,
    `rp_id` VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `environment` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (`id`),
    CONSTRAINT `chk_webauthn_rp_one_row` CHECK (`id` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
