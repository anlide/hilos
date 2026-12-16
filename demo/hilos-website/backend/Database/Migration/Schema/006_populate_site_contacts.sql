-- Migration: Move the author's contacts into the Contacts section (HIL-2505)
-- Created: 2026-12-16
-- Index: 006
--
-- Until now the site carried the author's contact links in its frontend code. Contacts are
-- now rows of the framework's two tables, edited from /hilos/contacts and shown on /contacts,
-- so this migration writes the links the site showed into them: the block Author with
-- LinkedIn, email, Telegram and GitHub, and the block Project with the source repository.
--
-- The rows are the installation's data, not a framework table's: they come with a project
-- migration of their own after the install pair, and not with a seed - seeds never run on a
-- production environment, and a rollout has to come up with its contacts without a step by
-- hand.
--
-- The migration writes once. Whether hilos_contact_block holds any row is read a single time
-- at the top, before the first insert, and every insert below waits on that answer: when the
-- table already holds a block - one the author added, or one this file wrote before - nothing
-- is written. The runner sends the file statement by statement over one connection, so the
-- answer lives in a session variable.
--
-- Each value is stored in the form the contact type keeps it in after its own check: the
-- guest list builds the link from the stored value through that same check, and a value in
-- another form would break the page.

SET @site_contacts_empty = (SELECT COUNT(*) = 0 FROM `hilos_contact_block`);

INSERT INTO `hilos_contact_block` (`title`, `description`, `position`)
SELECT 'Author', 'Oleksandr Baranov', 1 FROM DUAL WHERE @site_contacts_empty = 1;

INSERT INTO `hilos_contact_block` (`title`, `description`, `position`)
SELECT 'Project', NULL, 2 FROM DUAL WHERE @site_contacts_empty = 1;

INSERT INTO `hilos_contact` (`block_id`, `type`, `label`, `value`, `position`, `visible`)
SELECT b.`id`, c.`type`, c.`label`, c.`value`, c.`position`, 1
FROM (
    SELECT 1 AS `block_position`, 'linkedin' AS `type`, 'LinkedIn' AS `label`, 'in/anlide' AS `value`, 1 AS `position`
    UNION ALL SELECT 1, 'email', NULL, 'elfanlide@gmail.com', 2
    UNION ALL SELECT 1, 'telegram', 'Telegram', '@alexander_baranov_kharkiv', 3
    UNION ALL SELECT 1, 'github', 'GitHub', 'anlide', 4
    UNION ALL SELECT 2, 'github', 'Source code', 'anlide/hilos', 1
) c
JOIN `hilos_contact_block` b ON b.`position` = c.`block_position`
WHERE @site_contacts_empty = 1
ORDER BY c.`block_position`, c.`position`;
