# What Only a Person Checks

A green run proves what automation can reach. This page is the single list of
what it cannot. HIL-658 is the case behind it: Windows stopped offering "this
computer" in its passkey window while every suite stayed green. Every demo's
Playwright config (`demo/*/tests/e2e/playwright.config.ts`) runs only Chromium;
Safari and Firefox are checked by hand.

## A change that touches a listed surface

A change touching a surface listed below names the affected item numbers in its
hand-over for acceptance. The surface's paths identify what touches it. A person
runs those items on the devices available and records the result in one line
in that change's acceptance record:

```text
<surface> by hand: <platform>, <browser> — items <N–M> ok
```

Name failures and items not checked just as explicitly. The one-line entries
under **Other surfaces** are a map, not an obligation to run unwritten steps;
the change that reaches one writes its steps here and names them in its hand-over.

There is no calendar-based run. This is the owner's decision of September 26,
2026 (HIL-659): an OS or browser update breaking the ceremony without a change
on our side will be caught only by the next change to this surface. Revisit a
regular run when there are live installations.

## Passkey

The ceremony has three layers:

- **Request:** `framework/frontend/e2e/passkeyCreation.ts` records what the page
  hands to `navigator.credentials.create` and judges its algorithms against the
  promised platform table. The [Tasks passkey tests](../../demo/tasks/tests/e2e/tests/passkey.spec.ts)
  use it both to add a key in the profile and to start an account on a key.
- **Outcome:** `framework/frontend/core/test/auth/passkeyCeremony.test.ts`
  covers the browser-result/error interpretation. The full key path for each
  declared algorithm — enrollment, stored database row, assertion — is covered
  by `framework/tests/Integration/PasskeyAlgorithmRoundTripIntegrationTest.php`.
- **Between them:** the OS window, its authenticator list, PIN/biometrics, key
  storage, synchronization and phone handoff are the person's checks below.

The CDP virtual authenticator has no algorithm-set option
(`VirtualAuthenticatorOptions`, Playwright 1.64.1), so it cannot replace the
platform table. That table is our knowledge, not a live device measurement;
a change in a platform's behavior is caught only by a manual run.

Paths that touch this surface:

- `framework/backend/Auth/WebAuthn/**`
- `framework/backend/Auth/AuthenticatorName.php`
- `framework/backend/Auth/Library/Command/PasskeyCommands.php`
- `framework/frontend/core/src/auth/passkey.ts`
- `framework/frontend/core/src/auth/passkeyCeremony.ts`
- `framework/frontend/core/src/auth/stepUp.ts`
- `HILOS_ORIGINS` and `HILOS_WEBAUTHN_*` in `framework/backend/Environment/EnvCatalogStub.php`

### Before the manual run

Include every browser address you will use in `HILOS_ORIGINS`, including
language addresses and any localhost address. The browser's origin must match
a canonical entry exactly, including the scheme and any non-default port.

Check the [recorded passkey domain](../new-project/installation-addresses.md#passkeys-webauthn)
(`rpId`). A new stand records the host of the first entry and keeps it when
the list changes. For a phone check, start a fresh stand with the phone's
reachable HTTPS address first if the existing stand recorded `localhost`.

For a move to an unrelated domain, enroll a key before the move and keep the
same database and environment. Verify that `https://<rpId>/.well-known/webauthn`
returns the updated list without a session. In a client supporting Related
Origin Requests, repeat item 3 at the new address with the original key.
Record separately whether it opened the same account without re-enrollment.

A passkey works only at a secure address: HTTPS with a domain the device trusts,
or localhost. The local stand publishes its ports only on the machine it runs
on (`HILOS_BIND_HOST` defaults to `127.0.0.1` in
`demo/chat/docker/docker-compose.local.yml`). A Mac can reach that stand through
an SSH tunnel to its own localhost, keeping the same origin and RP id; an iPhone
cannot use that localhost tunnel. Items 4 and 5 require an HTTPS address
accessible from the phone. Without it, record **"not checked: no HTTPS address
for the phone"** for those items rather than silently skipping them.

### Promised platforms

| Platform | Browsers | Promised | Checked by hand |
|---|---|---|---|
| Windows + Windows Hello | Chrome | yes | refused 2026-08-22 at the acceptance of HIL-418 ("this computer" missing, fixed by HIL-658); not checked since; 2026-09-27 (HIL-659): not reached — Chrome kept the key in Google Password Manager and refused a second one before any Windows window |
| Mac — Touch ID, iCloud Keychain | Safari, Chrome | yes | never |
| iPhone — iCloud Keychain | Safari | yes | never |
| A phone by QR from a computer (hybrid) | Chrome | yes | never |
| Android — Google Password Manager | Chrome | yes | never |
| Windows — Google Password Manager (Chrome's own store) | Chrome | yes | 2026-09-27 at HIL-659: items 3, 8, 9 ok |
| FIDO2 security key (USB/NFC) | Chrome | yes | never |
| U2F-only key without discoverable credentials | — | no — sign-in names no account, so the key must hold a discoverable credential (`buildRegistrationOptions()` in `framework/backend/Auth/Library/Command/PasskeyCommands.php` requires `residentKey: 'required'`) | — |

### Manual items

Keep these numbers stable: hand-overs refer to them.

1. Windows + Windows Hello, Chrome — Profile → Ways to sign in → Add a way to sign in → Passkey: the Windows window offers this computer; the key enrolls; "Passkey added." shows.
2. Same machine — Profile → Ways to sign in → Add a way to sign in → Passkey again, press Cancel in the Windows window: the dialog shows the cancellation in its refusal row and stays open.
3. Same machine — sign out, then "Sign in with a passkey" on an empty field: the Windows window offers the key; the sign-in completes.
4. iPhone, Safari — items 1 and 3; the key is saved to iCloud Keychain.
5. Mac, Safari — "Sign in with a passkey" with the key enrolled on the iPhone: the sign-in completes without enrolling a new key.
6. Windows or Mac, Chrome — "Sign in with a passkey" → use a phone → scan the QR with the iPhone → confirm on the phone: the sign-in completes on the computer.
7. Sign-up — "Create it with a passkey" on "Choose a password" (HIL-1104): the OS window enrolls the key; the account exists and signs in by it.
8. Step-up — an action that asks for confirmation, confirmed with the device key: the OS window appears and the action completes.
9. Sign-up without an address — "Create an account with a passkey" on an empty field (HIL-1106), on a device with a platform key: the terms screen, then the OS window enrolls the key; the account is named User + six digits and signs in by the key. On a machine without a platform key the line is absent.

## TOTP

Automation covers the code calculation and enrolment flow (`framework/frontend/scripts/totp.mjs`).
A real authenticator app scanning the enrollment QR, displaying the installation name, and keeping the
entry in its list cannot be automated.

Paths that touch this surface:

- `framework/backend/Auth/SecondFactor/**`
- `framework/backend/Auth/AuthenticatorName.php`
- `startEnrolment()` in `framework/backend/Auth/Library/Command/SecondFactorCommands.php`
- `HILOS_WEBAUTHN_RP_NAME` and `APP_ENV` in `framework/backend/Environment/EnvCatalogStub.php`

### Manual items

Keep these numbers stable: hand-overs refer to them.

1. Any phone, an authenticator app — on a stand (APP_ENV=local), /profile/security → Add an app, scan the QR: the new entry reads "Hilos (local): <address>"; the code it shows confirms the app.

## Mail

Automation captures MIME and HTML, including the frame and plain-text alternative;
it does not reproduce a real mail client's HTML renderer. Paths that touch this surface:
`framework/backend/Mail/Frame/**`, `framework/backend/Mail/Delivery/MailDeliveryChannelAgent.php`,
`framework/backend/Mail/SmtpMailTransport.php` and the Communications Letter frame pages.
The preview is synthetic and sends no letter. Use an actual HTML-bearing letter for
these checks; the framework password-reset template is plain text.

### Manual items

Keep these numbers stable: hand-overs refer to them. These items have not been checked by hand.

1. A real mail client — receive an HTML letter with neither a project frame nor an installation override: its content appears once inside the framework frame, and the text alternative is readable.
2. The same client — receive an HTML letter with a project frame and no override: its header, footer and styles appear around the content without losing it.
3. Communications → Email → Letter frame — save an installation override, receive a new HTML letter and check that the override replaces the project frame. Confirm Reset, receive another letter and check that the project frame returns; repeat with no project frame and check the framework default.
4. Receive HTML letters whose content languages are English, Arabic and Hebrew: inspect the received HTML's `lang` and `dir`, then check reading order and layout in the mail client. English is ltr; Arabic and Hebrew are rtl. The template's own words remain unchanged.
5. Receive a plain-text-only letter while a frame override is active: it stays plain text with no frame or literal placeholders. Compare an HTML letter's text alternative too: it retains the original unframed text.

## Other surfaces — one line each until a change reaches them

- Mail (Mailpit, real SMTP; `framework/backend/Mail/SmtpMailTransport.php`): how the HTML letter renders in a real mail client — specs read only the text part (`framework/frontend/scripts/mail.mjs`); deliverability (SPF/DKIM, the spam folder); the link opened on another device.
- SMS (stand gateway `/sms/send`; `framework/backend/Sms/HttpSmsProvider.php`): a real vendor driver, the sender name, delivery to a real number in its country's format.
- Telegram codes (stand gateway `/telegram`; `framework/backend/Auth/CodeChannel/TelegramCodeChannel.php`): delivery into the Telegram app on a phone.
- OAuth (stand gateway `/oauth`; `framework/backend/Auth/OAuth/HttpOAuthProvider.php`): the real provider's account chooser and consent screen; the redirect URI registered at the provider.
- Local model (stand gateway `/model`; `framework/backend/LLM/Local/Chat/AsyncOllamaChatProvider.php`): a real model's own answer — the spec dictates the verdict.
- Watchdog alert mail (`WATCHDOG_ALERT_SMTP_*` in `framework/backend/Environment/EnvCatalogStub.php`): the letter reaching an operator's inbox — no stand wires these settings.
- Web Push (`framework/backend/Push/WebPushRequestFactory.php`,
  `framework/backend/Push/Delivery/PushEndpointSend.php`): a notification shown
  through a real browser push service — no double exists (HIL-918); see
  [Web Push permission](#web-push-permission) for permission checks.

## Web Push permission

These steps check the live permission state and subscription UI on the profile
pages. They apply to Vue, React and Angular; no frontend/demo or platform/browser
combination has been checked by hand yet. Record the frontend/demo, platform and
browser for each acceptance; name failures and items not checked explicitly.

1. In Firefox first (the browser of the original bug), then in an available
   Chromium browser, open `/profile/notifications` and `/profile/devices` with a
   push channel available. Keep both pages open for each browser.
2. Start with this site's browser permission set to `granted`. On Notifications,
   explicitly enable Push. On Devices, confirm the registration matching the
   browser's current endpoint is marked `this one`; the current row and
   `This browser · Not subscribed` placeholder do not appear together.
3. With both pages open, use the browser's real site permission controls to
   change `granted` → `denied` without reloading or navigating away from either
   profile page. Observe both pages: Notifications disables the switch
   immediately with `Push notifications are blocked in your browser settings.`;
   Devices stops marking the old endpoint current, keeps its prior row as
   `Registered · added` (or `Subscription expired` when already expired), and
   shows `This browser · Not subscribed` with the same blocked hint. The current
   row and placeholder do not appear together.
4. Change `denied` → `default` → `granted` through the browser's real site
   permission controls without refreshing or navigating away. Confirm the switch
   becomes available and the page rereads the actual browser subscription.
   Restoring permission does not subscribe again by itself; if the browser has no
   current subscription, explicitly enable Push.
5. Run steps 3–4 once with Notifications visible and once with Devices visible.
   Before the second run, restore `granted`; if the browser has no current
   subscription, explicitly enable Push. After explicit re-enabling, confirm the
   registration matching the browser's current endpoint is marked `this one` and
   the placeholder is gone. If the browser returns a different endpoint under
   the same device name, its new registration is separate; earlier rows remain
   available for Remove until manually removed. Do not expect automatic cleanup
   or merging by device name or user agent.
6. If the browser forces a reload or prevents a live transition, record that
   transition as not checked; do not count a navigation or reload as success.
   These steps check permission UI, not notification delivery or VAPID.

## Adding to this page

Add a new surface as one line when a change discovers something automation
cannot reach. Add numbered steps when a change touches that surface, preserving
existing item numbers. After the first manual run on a platform, update its
**Checked by hand** cell in a small change linked to that acceptance record.
A promised platform stays visibly untested until there is such a record.
