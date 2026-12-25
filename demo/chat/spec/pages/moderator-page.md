# Moderation Page and Other Pages

## Retired project moderator page

Chat has no project-owned moderator console or `PageConstants::MODERATOR` page.
The common Moderation section is framework-owned; see the canonical
[moderation guide](../../../../docs/agents/architecture/moderation.md) and its
[activation recipe](../../../../docs/agents/architecture/admin-feature-scaffold.md#moderation--the-moderation-section).

---

## ProfilePage

**Page constant:** `PageConstants::HILOS_PROFILE` | **Agent:** `UserAgent` of the signed-in person

The root of the person's own profile, on the framework's `AbstractHilosProfilePage`.
A guest is refused with 401 by `UsersLibraryAgent`. The subscription is answered with
the tab's own connection, the sign-in methods, the photo flag, the second factor, the
account deletion state and the time zones. The page hosts no actions.
`READS_RT` names `hilosUploads`: the tab's connection state names a refused picture by
the file name of its upload.

---

## ProfileSessionsPage

**Page constant:** `HilosPageConstants::HILOS_PROFILE_SESSIONS` | **Agent:** `UserAgent` of the signed-in person

The person's sessions section, on `AbstractHilosProfileSessionsPage`; a guest gets 401
from `UsersLibraryAgent`. The name in `selfConnection`, sign-in methods (`profileIdentities`)
and `secondFactor` come from `UserAgent`'s memory (with the `profilePhoto` flag), while
durable sessions (`sessions` in DB, added to `READS_DB`) and live tabs (`connections` in RT)
stay with their sources. `READS_RT` names `hilosUploads`. The page hosts no actions;
`hilos_session_end` and `hilos_sessions_end_others` stay on `SessionsLibraryAgent`.

---

## UserPage (chat-level)

**Page constant:** `PageConstants::USER` | **Agent:** `ChatAgent`

View another user's profile (admin usage).
`onSubscribe`: sends target user entity.

---

## Admin pages

Admin pages are split by ownership:

| Page constant | Agent | Route | Content |
|---|---|---|---|
| `ADMIN` | `ChatAgent` | `/admin` | Admin dashboard |
| `ADMIN_BOTS` | `LibraryAgent` | `/admin/bots` | Bot management table |

Each admin page `onSubscribe` sends the relevant `Table` data.

---

## Hilos system pages

| Page constant | Agent | Route |
|---|---|---|
| `HILOS_DASHBOARD` | `HILOS_INDEX` | `/hilos` |
| `HILOS_SETTINGS` | `HILOS_INDEX` | `/hilos/settings` |
| `HILOS_I18N` | `HILOS_INDEX` | `/hilos/i18n` |
| `HILOS_SUPERFANS` | `HILOS_SUPERFANS` | `/hilos/superfans` |
| `HILOS_ANALYTICS` | `HILOS_ANALYTICS` | `/hilos/analytics` |
| `HILOS_LOGS` | `HILOS_LOGS` | `/hilos/logs` |
| `HILOS_USER` | `HILOS_INDEX` | `/hilos/users/:id` |
| `HILOS_USERS` | `HILOS_INDEX` | `/hilos/users` |
| `SIL_REQUESTS` | `HILOS_INDEX` | `/hilos/sil/requests` |
| `SIL_USER_HISTORY` | `HILOS_INDEX` | `/hilos/sil/:id` |
