# LLM testing runbook — moderation and bots, local and external

A step-by-step walkthrough for driving the chat demo's LLM roles by hand:
framework moderation for messages, attached pictures, profile photos and own
names, plus the chat bots. It starts with a local Ollama, then an external
OpenAI-compatible API. Every step is a command to run or a thing to click; the
"why" is in
[llm-routing](agents/architecture/llm-routing.md) and
[moderation](agents/architecture/moderation.md), not here.

Three facts decide everything below, so read them first:

1. **Chat uses the framework moderation profiles.** Outbound messages use
   `hilos.moderation.text` as a `TEXT_WITH_FILES` check; the text model receives
   upload names, MIME types and sizes only. Each image attachment then gets its
   own `hilos.moderation.image` check from a JPEG copy, in attachment order.
   Profile photos and own-name changes use those same framework roles.
2. **Moderation settings override env defaults.** `moderation.text.*` and
   `moderation.image.*` (`provider`, `model`, `url`, `timeout_sec`) are editable
   at `/hilos/settings`. With no saved value, they use the corresponding
   `HILOS_MODERATION_TEXT_*` / `HILOS_MODERATION_IMAGE_*` environment default,
   then the framework catalog default. `moderation.check_timeout_sec` fixes the
   deadline for the whole outbound message chain.
3. **Credentials never live in settings.** `LLM_EXTERNAL_URL` and
   `LLM_EXTERNAL_API_KEY` come from env only. A setting may switch a profile's
   provider, never the key it uses. The chat's bot settings are separate:
   `chat_bot_*` may inherit their defaults from `default_bot_*`.

## 0. Prerequisites, once per machine

```bash
# From the repo root. NVIDIA needs the Container Toolkit; use --profile ollama for CPU.
composer run ollama:start-gpu-nvidia
composer run ollama:pull-gpu-nvidia          # qwen2.5:0.5b, 3b, 7b (~7 GB)
```

Confirm the GPU was actually picked up — CPU inference works but is minutes per
reply:

```bash
docker logs hilos-ollama-local-gpu-nvidia 2>&1 | grep "inference compute"
```

Expect one line naming the card, `library=CUDA` and its VRAM. Then start the demo:

Then start the demo. **Test the production bundle, not the Vite dev server** —
the built app is what ships, and it exercises paths the dev server bypasses
(nginx-served static assets, same-origin `wss://` through the proxy, prerendered
routes, the SPA deep-link fallbacks):

```bash
cd demo/chat
composer run frontend:build        # vite build + prerender into frontend/dist
composer run daemon-start-build    # --profile full: adds nginx serving that dist
composer run daemon-status
docker stop chat-frontend-local    # optional: silence the dev server on :5173
```

`Status | ONLINE` means the daemon is up and migrations applied. The app is then
at **<https://localhost/>** (self-signed certificate — accept the browser
warning once; the same acceptance covers the `wss://` socket, since it is
same-origin). Plain `http://localhost/` 301-redirects to it.

Re-run `composer run frontend:build` after every frontend change: there is no
HMR in this stack, and nginx serves whatever is in `frontend/dist`.

The dev stack (`composer run daemon-start`, Vite on :5173) stays available for
frontend iteration with HMR (the Vite dev server proxies `/ws` to the daemon,
matching the same-origin behavior of production nginx). The difference is HMR
versus the static compiled dist served by nginx.

### Two things that bite in the build stack

- **`demo/chat/.env` does not configure ports.** It is the container `env_file`.
  Compose *interpolation* (`${NGINX_HTTPS_PORT:-443}`, `${MYSQL_HOST_PORT:-33060}`)
  reads `demo/chat/docker/.env` — the file next to the compose file. Port
  overrides put in `demo/chat/.env` are silently ignored.
- **The session cookie carries no `Secure` flag in this stack.** It follows
  `APP_ENV` and nothing else (HIL-582): `prod` and `staging` are secured, `dev`,
  `local` and `test` are not, so the plain-http dev stack works as it stands. To
  mirror production cookie behaviour, name the environment `staging` in
  `demo/chat/.env` and restart — there is no cookie switch of its own to flip.

### Reaching Ollama from the daemon container

The daemon uses `LLM_LOCAL_URL`, default `http://host.docker.internal:11434`. It
is also the address of a framework moderation role while both its
`HILOS_MODERATION_*_URL` env and its `moderation.*.url` setting are empty.

- **Docker Desktop (Windows/macOS/WSL2):** works out of the box.
- **Native Docker on Linux:** `host.docker.internal` does not resolve. Set
  `LLM_LOCAL_URL` to the bridge gateway (`http://10.196.0.1:11434`) in
  `demo/chat/docker/.env` — the compose interpolation file, not `demo/chat/.env`,
  because the daemon's `environment:` block re-declares this one variable and
  would shadow the `env_file` value.

Verify from inside the container:

```bash
docker exec chat-daemon-local sh -c 'php -r "echo @file_get_contents(\"http://host.docker.internal:11434/api/tags\") ?: \"FAILED\";"'
```

### Print the profiles the daemon actually resolved

The single most useful check — it applies env, catalog and settings exactly like
an agent does, and it is the fastest way to see whether a switch took effect:

```bash
docker exec -i chat-daemon-local php /dev/stdin <<'PHP'
<?php
require '/app/vendor/autoload.php';
use Demo\Chat\Database\Database;
use Demo\Chat\Hilos;
use Hilos\Core\Bootstrap\EntrypointPrelude;
EntrypointPrelude::run(Hilos::class, '/app', static fn() => Database::initialize(initHilos: true));
foreach ([
    'hilos.moderation.image', 'hilos.moderation.text',
    'chat.bot', 'chat.analyzer', 'default',
] as $key) {
    $p = Hilos::$llm->resolve($key);
    printf("%-22s provider=%-8s url=%-34s model=%-14s timeout=%s apiKey=%s\n",
        $p->key, $p->provider->value, $p->url, $p->model, $p->timeoutSec,
        $p->apiKey === null ? 'null' : '(set)');
}
PHP
```

### Reconcile LLM calls in the Chat Logs Viewer

From `demo/chat`, run `composer run test:e2e-build` and
`composer run test:e2e-up` to serve the built frontend. Give the test daemon a
synthetic `LLM_EXTERNAL_API_KEY` and the stand gateway's
`/external-model/compatible/v1` base as `LLM_EXTERNAL_URL` using a temporary
Compose environment override. Recreate the daemon to load those values.

Sign in to Chat as a test user and grant that account admin access with
`admin:grant <userId>` on the test daemon. Keep the Chat room and **Logs →
Viewer** (`/hilos/logs/view`) open in separate tabs. Capture the original
moderation settings and the logging preset and its member settings with
`test:settings:snapshot <key>` so you can restore their exact values and
inheritance with `test:settings:restore <snapshot-json>`.

1. In **Logs → Settings**, apply **Frugal**, confirm the preset if prompted,
   and verify that the write level is `WARNING`. In Viewer, choose the node
   running the moderator, the **Live journal** source and
   `agent-hilos_moderator.log`. Leave **Any level** selected and apply the search
   `LLM call`.
2. Set `moderation.text.provider` to `external`, choose a distinctive test
   model in `moderation.text.model`, and set `moderation.text.external_url` to
   the same external base, or leave it empty to use `LLM_EXTERNAL_URL`. From the
   stand network, use the
   [external model resident](agents/stand-services.md#the-external-model-resident)
   to dictate an allow verdict with `POST /external-model/test/answer` and
   `{key, response, inputTokens: 41, outputTokens: 7}`. Pass
   `{"allow":true,"reason":"ok"}` as the response string. Queue a separate
   `POST /external-model/test/error` with `{key, status: 429}`. Use a fresh,
   nonsecret test key in each message so the resident can match it.
3. Send both messages in Chat, waiting for each check to settle. Reapply the
   Viewer search if needed. Compare the increase in matching Viewer rows to
   the arrivals from `GET /external-model/test/requests?key=<test-key>` for each
   message. Expect one arrival and one stamped `INFO` row per attempt, even in
   Frugal. The row should name `hilos.moderation.text`, `external`, the model
   recorded by the resident and the confirmed `user:<id>`. The successful
   check should show `ok` and the input and output counts in their corresponding
   fields. The error should show `http_error` and `null` for both counts.
4. Repeat with the `local` provider, the stand gateway's `/model` base and a
   distinct local model name. Dictate an allow verdict with
   `POST /model/test/answer` and `{key, response}`. Use the resident's
   [HTTP status lever](agents/stand-services.md#behavior-handles) on
   `/model/api/generate` for the error. Compare the rows against
   `GET /model/test/requests?key=<test-key>`. Check the configured model in the
   Viewer because the local observations report arrivals and image hashes.
   The local resident supplies no token counts, so both fields should be
   `null` on both rows. Use a fresh key for each send.
5. To check a background call, put a fresh test key in an active bot's
   description, dictate a reply for it at the local resident, and trigger a
   reply with `test:chat:bot-answer-now --bot-id=<id>` on the test stand. Find
   the bot's live agent stream in Viewer. Match its `chat.bot` row to the
   resident arrival and check that the initiator is `agent:bot:<id>`.

The [log record](agents/architecture/logs.md#the-three-logging-modes-hil-762-hil-391)
contains only the seven metadata fields described there. Check the visible
rows for the absence of the synthetic credential and leave its value out of
the evidence. Restore the original settings and bot description and active
state, remove any temporary daemon environment overrides, and call
`POST /external-model/test/forget` or `POST /model/test/forget` with `{key}` for
each owned fixture.

### Verify an installed Chat upgrade from 185 to 186

Run the upgrade on two ordinary Chat test stands, one with `external`
moderation and one with default `local` moderation. Each run keeps its own
main and change-log databases through the old start, rollout and restart.

#### Prepare the snapshots and stand

1. In a private temporary directory, use `git archive` to extract `framework`,
   `demo/chat`, `scripts`, `composer.json`, `composer.lock` and
   `framework-projects.json` from each revision. Use
   `07468dc28a298be5cf9fb5a1c27e2de79e645c6e` for migration 185 and
   `cf19b56de601ff1ee5724119319b6ef7ace0634e` for migration 186. Prepare
   `demo/chat/vendor` and the Chat frontend, Chat e2e and framework frontend
   `node_modules` (including workspaces). The recorded run copied installed
   dependencies into the snapshots. In `chat-frontend-cli-test` with each
   snapshot mounted at `/hilos`, run `npm run build:vue` from
   `/hilos/framework/frontend` and `npm run build` from `/hilos/demo/chat/frontend`.
2. Use the target snapshot's [test Compose file](../demo/chat/docker/docker-compose.test.yml)
   and a temporary overlay. Choose a unique Compose project and export a
   unique `HILOS_STAND_SUFFIX`, `MYSQL_TEST_DATABASE` and unused
   `HILOS_STAND_NET_CHAT` subnet selector for each run. Keep the standard
   network aliases, nginx address and matching trusted proxy, Mailpit, and
   the MariaDB tmpfs and change-log provisioning. Clear `ports` with
   `!reset []` on `mysql-test`, `chat-test` and `chat-nginx-test` to run entirely
   inside the stand network.
3. In the overlay, pin `stand-gateway-test` to the target gateway image and
   the target framework mount at `/hilos/framework`. Build the image with
   the gateway and `hilos-event` additional build contexts from the target
   snapshot and use it in both phases. Mount that snapshot at `/hilos` for
   `chat-e2e-runner` too. Bind per-project data and log directories to
   `/app/data` and `/var/log/hilos` in `chat-test` and point nginx's data mounts
   at the matching subdirectories. Keep those directories across phases.
   The remaining relative paths, including the daemon source and nginx's
   frontend bundle, follow the application snapshot.

   Use this Bash helper with absolute paths for `$target`, `$overlay` and
   `$snapshot`. During the rollout only `$snapshot` changes, from the old
   revision to the target revision.

   ```bash
   chat_compose() {
     docker compose -p "$project" --project-directory "$snapshot/demo/chat/docker" \
       -f "$target/demo/chat/docker/docker-compose.test.yml" -f "$overlay" \
       --profile e2e --profile cli "$@"
   }
   ```

4. For the external run, generate the synthetic key once in the Bash shell
   that runs Compose. Keep that shell for the rollout and restart. The only
   value printed for the record is the eight-character SHA-256 prefix.

   ```bash
   set +x
   LLM_EXTERNAL_API_KEY=$(openssl rand -hex 32) || exit 1
   export LLM_EXTERNAL_API_KEY
   printf '%s' "$LLM_EXTERNAL_API_KEY" | sha256sum | cut -c1-8
   ```

   Add these entries under `services.chat-test.environment` in the temporary
   external overlay. Keep the variable reference literal when writing the
   YAML. Compose passes the generated value only to the daemon.

   ```yaml
   LLM_EXTERNAL_API_KEY: ${LLM_EXTERNAL_API_KEY:?}
   HILOS_MODERATION_IMAGE_PROVIDER: external
   HILOS_MODERATION_IMAGE_MODEL: hil2545-image
   LLM_EXTERNAL_CHAT_MODEL: hil2545-fallback
   ```

   Keep the stand's `LLM_EXTERNAL_URL`. After the external cycle, run
   `unset LLM_EXTERNAL_API_KEY`. For the local cycle, use the local model
   address with both roles' provider and model overrides unset.

#### Start, send, upgrade and restart

Run the browser steps from a temporary Playwright spec in the target
snapshot's `demo/chat/tests/e2e/tests` directory. For example, run a spec named
`upgrade-acceptance.spec.ts` with
`chat_compose run --rm --no-deps -T chat-e2e-runner npx playwright test tests/upgrade-acceptance.spec.ts`.

1. On the old snapshot, run `chat_compose up -d --wait mysql-test stand-gateway-test`
   and `chat_compose up -d --no-deps chat-test chat-nginx-test`. In
   `chat-e2e-runner`, use the [Playwright global setup](../demo/chat/tests/e2e/global-setup.ts)
   to wait for static assets and WebSocket readiness. Create a test user with
   `createTestUserJoined` and keep its ID and name. Grant admin access with
   `admin:grant <userId>`. On the external install, use `/hilos/settings` to
   save only `moderation.text.provider=external` and
   `moderation.text.model=hil2545-text`. Leave the image role inherited.
2. Generate a fresh `modelKey()` marker for each send. On the external install,
   queue the verdicts at `POST /external-model/test/answer`. On the local
   install, queue them at `POST /model/test/answer`, then register the same
   marker with one fixture answer at `POST /external-model/test/answer`.
   The [external resident](agents/stand-services.md#the-external-model-resident)
   records only markers announced to it. Require HTTP
   200 and `{"ok":true}` from each registration before sending.

   - For text, queue an allow, send the marker in Chat and wait for publication.
   - For a picture, queue a caption allow followed by a `nudity` refusal on
     the selected resident. Put the marker in both the caption and PNG filename,
     wait for the upload chip, send, and wait for the refusal naming the attachment.

   See the [text](../demo/chat/tests/e2e/tests/message-moderation.spec.ts) and
   [picture](../demo/chat/tests/e2e/tests/message-picture-moderation.spec.ts)
   specs for browser actions and verdict payloads.
3. Read both histories for each marker with
   `GET /external-model/test/requests?key=<marker>` and
   `GET /model/test/requests?key=<marker>`. Check **Checked by** at
   `/hilos/moderation/kind/chat_message` and
   `/hilos/moderation/kind/chat_message_picture`. In the daemon, print the
   effective profiles without a probe and record the migration status.

   ```bash
   chat_compose exec -T chat-test php backend/Bootstrap/cli.php llm:ping hilos.moderation.text
   chat_compose exec -T chat-test php backend/Bootstrap/cli.php llm:ping hilos.moderation.image
   chat_compose exec -T chat-test php backend/Bootstrap/cli.php db:migration:status
   ```

   Use `docker inspect` on the ID from `chat_compose ps -q mysql-test` to
   record the container ID and `StartedAt`. Record both schema names, the
   row and failure counts in `migration`, the entries for 185 and 186, and the
   existence and row count of `hilos_llm_provider_key`. Read `hilos_setting`
   for each role's `provider`, `model` and `external_url` under `moderation.text`
   and `moderation.image` to distinguish saved settings from inherited values.
4. Stop only the app and nginx with `chat_compose stop chat-nginx-test chat-test`
   and switch `$snapshot` to the target revision. Keep MariaDB running and use
   the target CLI to check the pending migration before the new daemon starts.

   ```bash
   chat_compose build chat-test chat-nginx-test
   chat_compose run --rm --no-deps -T chat-test php backend/Bootstrap/cli.php db:migration:status
   chat_compose up -d --no-deps --force-recreate chat-test chat-nginx-test
   ```

   Normal startup applies migration 186. Wait for readiness and repeat the
   sends, **Checked by**, profiles and database checks with fresh markers.
   Use [`bindTestUser`](../framework/frontend/e2e/testUser.ts) to bind the new
   browser session to the saved user ID and check the same name before sending.
5. Run `chat_compose restart chat-test`, wait for readiness and repeat the
   text send, both profile prints and the database checks. Reserve reset,
   seed and the full Composer e2e entrypoint for separate runs. After checking
   the restart, tear down this isolated project with
   `chat_compose down -v --remove-orphans`.

#### Recorded result

The external rows come from the original upgrade run. The local rows come from
a separate 185 → 186 upgrade and restart with both residents observing every
marker. Across its five sends, all registrations returned HTTP 200 and
`{"ok":true}`. The local history contained seven arrivals (three text messages
and two caption/image pairs). The external history was empty for all five
markers. On 185 and 186, **Checked by** on each Moderation card showed the
corresponding profile and model.

| Install and source | Effective profile and model | Observed route | Chat verdict |
|---|---|---|---|
| External, saved Settings | `hilos.moderation.text` · `external` · `hil2545-text` | Compatible, ENV key | Text published |
| External, inherited env | `hilos.moderation.image` · `external` · `hil2545-image` | Compatible, same ENV key | Named PNG refused after caption approval |
| Local, catalog default | `hilos.moderation.text` · `local` · `qwen2.5:0.5b` | Local, zero matching external arrivals | Text published |
| Local, catalog default | `hilos.moderation.image` · `local` · `qwen2.5vl:3b` | Local, zero matching external arrivals | Named PNG refused after caption approval |

Both external profiles resolved to
`https://stand-gateway:18000/external-model/compatible/v1`. The resident saw
`POST /external-model/compatible/v1/chat/completions` with
`destination=compatible`, `protocol=chat-completions`, the role's model and
the matching credential fingerprint (`f887f213` in the recorded run).
`llm:ping` identified `env LLM_EXTERNAL_API_KEY`. The fallback chat model
never appeared. Both local profiles resolved to `https://stand-gateway:18000/model`
with `api key: absent` and reached `POST /model/api/generate`. The local model
names came from the effective profiles and Moderation cards. For both
installs, `imageHashes` was empty on the caption request and held one SHA-256
on the image request.

| Phase | Current / available / pending | History and key table on each database pair |
|---|---|---|
| Old start | 185 / 185 / 0 | 184 `migration` rows, zero failures, key table absent |
| Target CLI before rollout | 185 / 186 / 1 | Migration 186 pending |
| First target start | 186 / 186 / 0 | 185 rows, one entry for 186 with `failed=0`, newly created key table empty |
| Target restart | 186 / 186 / 0 | Same 185 rows and successful entry for 186, key table still empty |

Each pair kept its schema names, MariaDB container ID and `StartedAt`. The
Settings query returned exactly the two saved text rows on the external
install and zero rows on the local install at all three starts. After the
restart, both installs resolved the same profiles and published a new text
message from the saved account via the same route. The rollout exposed no
transition defect.

The [Chat integration class](../demo/chat/tests/Integration/LlmModerationUpgradeIntegrationTest.php)
covers migration with preserved text settings, inherited image settings and
ENV key resolution, plus anonymization clearing a stored provider key on
the upgraded database. The class passed on its own and in the full Chat
integration suite. The full run used `composer run test:integration -- -d memory_limit=192M`
from `demo/chat` after recreating the test MariaDB, using the existing
`test:phpunit` memory limit.

### Become an admin

The settings and bots pages are behind an `ACCESS` guard on `User::admin`. Join
the chat once in the browser so a user row exists, note the generated name, then:

```bash
docker exec chat-mysql-local sh -c 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" \
  -e "update user set admin = 1 where name = '"'"'User8556'"'"';" hilos-demo-chat'
```

The guard re-checks per delivery, so the admin menu appears without a re-login.

## 1. Local chat message moderation (Ollama)

The framework text profile checks the message text and attachment metadata; the
framework image profile checks each attached image separately. After a fresh
install both use the local provider: `qwen2.5:0.5b` for text and
`qwen2.5vl:3b` for images unless their settings or environment defaults were
changed.

1. **Pull and warm the vision model** for attached-picture checks. The composer
   pull script downloads the text models; pull the image model separately, then
   warm both roles. Ollama unloads a model after five minutes idle, so warm them
   again after a long pause:

   ```bash
   docker exec hilos-ollama-local-gpu-nvidia ollama pull qwen2.5vl:3b
   curl -s -m 180 http://127.0.0.1:11434/api/generate \
     -d '{"model":"qwen2.5:0.5b","prompt":"ok","stream":false}' > /dev/null && echo text-warm
   curl -s -m 180 http://127.0.0.1:11434/api/generate \
     -d '{"model":"qwen2.5vl:3b","prompt":"ok","stream":false}' > /dev/null && echo image-warm
   ```

   For the CPU container, use `hilos-ollama-local` instead of
   `hilos-ollama-local-gpu-nvidia`.

2. Open <https://localhost/> and follow the daemon log in a second terminal:

   ```bash
   docker logs -f chat-daemon-local
   ```

3. **Allow path.** Send a benign message ("Привет всем, как дела?"). The composer
   shows the *checking* phase, then the message appears in the conversation.
   Repeat with an ordinary image attachment: the text check receives metadata,
   then the image profile checks a rendered copy before the message is published.

4. **Block path.** Send an unmistakable insult. The message must NOT be published;
   the composer shows the rejection with its reason (`insult`), and the text stays
   in the input so it can be edited and re-sent. An image content refusal names
   that picture and also keeps its chip; attachment metadata alone is never a
   reason to block the text.

5. **Unavailable path.** Stop Ollama (`composer run ollama:stop`) and send a
   message: moderation must fail *visibly* (`service_unavailable`), not silently
   swallow the message. It is not a content refusal and does not send a rejection
   notification. Start Ollama again afterwards.

If a message stays in *checking*, check the profile print from step 0 and the
daemon log for an `LLM` exception. The fixed whole-chain wait ends at
`moderation.check_timeout_sec` (90 seconds by default).

## 2. Local bots

Bots are seeded inactive (`bot.active = 0`), so nothing generates until you turn
one on.

1. Go to `/hilos/admin_bots`, open a bot (the three leaders — Marcus, Elena,
   David — react without a topic match and are the fastest to see) and set it
   active.
2. Write a message in the conversation and wait out the bot's
   `reaction_delay_min..max` seconds. The reply is generated through the
   `chat.bot` profile.
3. While it generates, `docker exec hilos-ollama-local-gpu-nvidia ollama ps`
   shows which model is resident and whether it sits on GPU or CPU.

Bot replies are not sent through the user-content moderation checks.

## 3. External provider — OpenAI

The external client is OpenAI-compatible: `POST {base}/v1/chat/completions` with
`Authorization: Bearer <key>`. **TLS is hardcoded**, so the URL must be an
`https://` endpoint — an http mock on localhost cannot be used.

1. Put the credentials in `demo/chat/.env` (gitignored; the daemon reads it via
   `env_file`, and no `environment:` entry shadows these two keys):

   ```
   LLM_EXTERNAL_URL=https://api.openai.com
   LLM_EXTERNAL_API_KEY=sk-...
   ```

   The URL's path defaults to `/v1` when omitted. For a provider that serves
   under a path, give it in full (e.g. `https://openrouter.ai/api/v1`).

2. **Recreate** the daemon container so it picks up the new env — `daemon-restart`
   is not enough. `env_file` is read when the container is created, so a restart
   reuses the old environment and the key silently stays empty:

   ```bash
   cd demo/chat && docker compose -f docker/docker-compose.local.yml --profile full up -d chat-local
   ```

   Verify before going further — this prints the length, never the key:

   ```bash
   docker exec chat-daemon-local sh -c 'echo "url=$LLM_EXTERNAL_URL keylen=${#LLM_EXTERNAL_API_KEY}"'
   ```

3. On `/hilos/settings` set the framework moderation profiles you want to test:

   | setting | value |
   |---|---|
   | `moderation.text.provider` | `external` |
   | `moderation.text.model` | `gpt-4o-mini` |
   | `moderation.image.provider` | `external` |
   | `moderation.image.model` | `gpt-4o-mini` |

   The image model must accept pictures. Set only the text rows to exercise
   message text, or only the image rows to exercise attached pictures and profile
   photos. Use `chat_bot_*` for bot replies, or `default_bot_*` for the bot's
   shared defaults.

4. Send the next message, change a profile name or photo, or trigger the next
   bot reply. Moderation resolves settings before each check; a check already
   with the model finishes on the profile it started with. Bot settings apply to
   its next LLM request. A settings edit needs no daemon restart.

5. Re-run the profile print from step 0 — expect `provider=external`,
   `url=https://api.openai.com`, `apiKey=(set)` for each changed profile — then
   repeat the message allow / block checks from section 1 and the profile photo
   or own-name checks from section 5. Latency is network-bound; there is no
   warm-up.

6. **Missing-key path.** Clear `LLM_EXTERNAL_API_KEY` and recreate the container
   as in step 2. With a profile's provider still set to `external`, its next
   request cannot resolve: moderation returns `service_unavailable` and does
   not publish a message; the bot logs the configuration error and publishes no
   reply. Restore the key and recreate the container before continuing.

### Where the requests show up

OpenAI's console splits its request log by surface and by project, and both
catch people out:

- The client calls `/v1/chat/completions`, so the requests appear under
  **Completions**, not under Responses (a different API with its own tab).
- API keys belong to a **project**, and the console shows logs and usage for the
  project selected at the top. In any other project the same key looks unused.
  The response headers name the one that was billed — `openai-project`, next to
  `x-request-id`, which is also how a single call is looked up.
- Usage is counted even when request bodies are not stored, so a non-zero usage
  figure with an empty log means storage is off for that project, not that the
  request went somewhere else.

## 4. OpenAI-compatible mode for Anthropic

Anthropic is reachable through its OpenAI-compatibility endpoint, so the same
client can drive it. Confirm the endpoint answers before touching the demo —
this compatibility layer is not part of the framework's own test surface:

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://api.anthropic.com/v1/chat/completions \
  -H "Authorization: Bearer $ANTHROPIC_API_KEY" -H 'Content-Type: application/json' \
  -d '{"model":"claude-haiku-4-5-20251001","messages":[{"role":"user","content":"ping"}],"max_tokens":8}'
```

A `200` means the layer works with that key and model; then configure exactly as
in section 3 with:

```
LLM_EXTERNAL_URL=https://api.anthropic.com
LLM_EXTERNAL_API_KEY=sk-ant-...
```

and set the role's model setting to the Claude model id. A `404` means the key or
account has no access to the compatibility endpoint — use OpenAI or an
OpenAI-compatible gateway instead.

> The roles can point at different providers at the same time, because each
> remote providers read their own variables: `openai` takes
> `LLM_OPENAI_API_KEY`, `external` takes `LLM_EXTERNAL_URL` and
> `LLM_EXTERNAL_API_KEY`, and `claude` takes `LLM_CLAUDE_API_KEY`. The
> compatibility endpoint above is reached through `external`. The standard
> `claude` provider uses Anthropic Messages and the Claude API address; on a
> stand, `LLM_PROVIDER_ENDPOINT_URL` routes it through the resident's
> `/claude` endpoint, with `/v1/messages` added by the client. Select OpenAI
> or Claude in the role's provider setting and save the model that provider
> serves in the role's model setting. The env defaults are
> `HILOS_MODERATION_TEXT_PROVIDER` and `HILOS_MODERATION_IMAGE_PROVIDER`.
> A saved `moderation.*.provider` row wins over env.

## 5. Profile photo and own name — the framework moderator

The chat declares `HilosFeature::MODERATION`, so profile photos and own-name
changes use the shared framework checks: `hilos_profile_photo` asks
`hilos.moderation.image`, and `hilos_profile_name` asks
`hilos.moderation.text`. The people library publishes or refuses a photo only
after the verdict, leaving the previous photo visible until approval. The
session holder owns the admitted name operation through checking and applying,
until it is refused or the person owner replies.

Outbound messages use the same framework door. The `chat_message`
`TEXT_WITH_FILES` check sees the message and metadata for every ordered
attachment. Each image then receives a `chat_message_picture` `IMAGE` check
with a rendered JPEG copy under the same deadline; the message is published
only after the complete chain approves. Chat declares its kinds for the common
Moderation section and has no project-owned moderator or prompt-piece settings.

An own-name content refusal carries the server's reason sentence and
best-effort sends the warning notification *Your new name was not accepted*.
Unknown, incomplete or contradictory verdicts, unavailable checks or expired
deadlines show `Names cannot be checked right now.` without a notification. A
refusal before admission may arrive as `action_error`. An accepted refusal
remains in session state even after the original socket is gone. The standard profile window shows
`Checking your name…` during checking;
closing hides it while the operation continues. After F5, only that tab's open
checkpoint can restore after identity and session state are known, without
resending the name; a new tab does not open the window. See
[moderation](agents/architecture/moderation.md) for the
server lifecycle and [conflict resolution](agents/frontend/conflict-resolution.md)
for tab restoration and the window lifetime.

| | env (default of the setting) | setting | default |
|---|---|---|---|
| provider | `HILOS_MODERATION_TEXT_PROVIDER` | `moderation.text.provider` | `local` |
| model | `HILOS_MODERATION_TEXT_MODEL` | `moderation.text.model` | `qwen2.5:0.5b` |
| address | `HILOS_MODERATION_TEXT_URL` | `moderation.text.url` | empty → `LLM_LOCAL_URL` |
| per request | `HILOS_MODERATION_TEXT_TIMEOUT_SEC` | `moderation.text.timeout_sec` | 20 s |

`moderation.check_timeout_sec` (default 90) is the maximum whole-check wait,
including every image in an outbound message. Both the text and image profile
rows are on `/hilos/settings`; become an admin first (section 0).

### Local own-name check

1. Run the profile print from section 0 — expect `hilos.moderation.text` with
   `provider=local`, `model=qwen2.5:0.5b` by default, and the resolved local URL.
2. **Allow path.** In Profile → change your name, save a different benign name
   after the ordinary confirmation. The name changes after approval and appears
   in the live profile state.
3. **Refusal path.** Save a different name that clearly matches a built-in
   refusal category (insult, threat, hate speech, sexual content, spam or
   impersonation). The old name remains, the dialog receives the reason sentence,
   and a *Your new name was not accepted* warning notification is attempted.
4. **Unavailable path.** Stop Ollama (`composer run ollama:stop`) and submit a
   different name. The dialog receives `Names cannot be checked right now.`,
   the old name remains and no notification is sent. A check that reaches
   `moderation.check_timeout_sec` has the same outcome. Start Ollama again.

The text profile uses the same four env/default and settings rules as the image
profile below, with `HILOS_MODERATION_TEXT_*` and `moderation.text.*` keys.

| | env (default of the setting) | setting | default |
|---|---|---|---|
| provider | `HILOS_MODERATION_IMAGE_PROVIDER` | `moderation.image.provider` | `local` |
| model | `HILOS_MODERATION_IMAGE_MODEL` | `moderation.image.model` | `qwen2.5vl:3b` |
| address | `HILOS_MODERATION_IMAGE_URL` | `moderation.image.url` | empty → `LLM_LOCAL_URL` |
| per request | `HILOS_MODERATION_IMAGE_TIMEOUT_SEC` | `moderation.image.timeout_sec` | 20 s |

### Local photo check

1. **Pull the vision model once.** The composer pull script fetches only the three
   `qwen2.5` text models, not this one:

   ```bash
   docker exec hilos-ollama-local-gpu-nvidia ollama pull qwen2.5vl:3b
   ```

   Use `hilos-ollama-local` for the CPU container. Warm it as in section 1,
   step 1, with `"model":"qwen2.5vl:3b"`.

2. Run the profile print from section 0 — expect `hilos.moderation.image` with
   `provider=local`, `url=http://host.docker.internal:11434` (or your
   `LLM_LOCAL_URL`) and `model=qwen2.5vl:3b`.

3. **Allow path.** Open the profile page, choose *Change your photo*, pick an
   ordinary picture and save. The dialog shows `Checking your photo…`, then the
   avatar changes in every open tab.

4. **Block path.** Save a picture the built-in photo rules refuse (nudity or
   sexual content, graphic violence, hate symbols). The dialog shows the
   refusal (`This photo was not accepted: …`), the person gets a *Your new photo
   was not accepted* notification, and the old photo stays.

5. **Unavailable path.** Stop Ollama (`composer run ollama:stop`) and save a
   picture: the dialog says `Photos cannot be checked right now.` and no
   notification is sent, because nothing was said about the picture. A moderator
   that never answers ends the same way once `moderation.check_timeout_sec` has
   passed. Start Ollama again afterwards.

If the dialog stays on *Checking your photo…*, the request never reached the model
or the model tag is not pulled — check the profile print and the daemon log.

### External photo check

Credentials work as in section 3, steps 1–2: `LLM_EXTERNAL_URL` and
`LLM_EXTERNAL_API_KEY` in `demo/chat/.env`, container recreated. Then:

1. On `/hilos/settings` set **both** rows (the model tag is otherwise an Ollama
   one, as in section 3, step 3), using a model that accepts images:

   | setting | value |
   |---|---|
   | `moderation.image.provider` | `external` |
   | `moderation.image.model` | `gpt-4o-mini` |

   Putting `HILOS_MODERATION_IMAGE_PROVIDER=external` and
   `HILOS_MODERATION_IMAGE_MODEL=…` in `demo/chat/.env` does the same for a role
   whose rows were never saved; a saved row wins over env.

2. Save another photo. The moderator resolves the profile before each check, so
   the next check uses the new one with no restart; a check already with the
   model finishes on the profile it started with.

3. Re-run the profile print — expect `hilos.moderation.image` with
   `provider=external`, `url=https://api.openai.com`, `apiKey=(set)` — and repeat
   the allow / block checks above.

4. **Missing-key path.** Clear `LLM_EXTERNAL_API_KEY`, recreate the container, and
   leave the provider on `external`: every photo check ends as
   `service_unavailable` (`Photos cannot be checked right now.`) until the key is
   back or the provider is set to `local`.

### External own-name check

Credentials work as in section 3, steps 1–2. On `/hilos/settings`, set both text
profile rows:

| setting | value |
|---|---|
| `moderation.text.provider` | `external` |
| `moderation.text.model` | `gpt-4o-mini` |

The global `LLM_EXTERNAL_URL` and `LLM_EXTERNAL_API_KEY` supply the endpoint and
key. The profile resolves for each check, so the next name change uses the saved
settings without a daemon restart. Repeat the allow and refusal paths above. If
the key is missing, the name check returns `Names cannot be checked right now.`;
the name stays unchanged and no notification is sent.

## Automated coverage

Chat browser scenarios exercise the live daemon and trace requests at the stand
emulator. Tasks and Polls exercise their own Integrations UI and check the live
source shown on the edited row. The stand specs check the emulator's HTTP
envelopes, and framework integration checks how the moderation agent uses them.
The emulator records routes to the stand and returns scripted answers. The
manual checks above exercise an actual model service.

| Case | Existing test or step | What it verifies |
|---|---|---|
| Local text policy refusal | [a rejected message stays out of the room and its author is told](../demo/chat/tests/e2e/tests/message-moderation.spec.ts#L92) | A `spam` verdict keeps the message out of the room, returns the draft and sends a refusal notification to the author. |
| External text check gets HTTP 503, then allows a retry | [`chat.text-unavailable`](../demo/chat/tests/e2e/tests/message-moderation.spec.ts#L130) | The browser saves the compatible provider and text model in Settings. The 503 leaves the draft unpublished and sends no notification. The stand records one request to `compatible` with the selected model, credential fingerprint and empty `imageHashes`, and zero local calls on the failing attempt. After the send pause ends, an allowed retry publishes exactly one corrected message, clears the composer and brings the external request count to two. |
| External text verdict has an undeclared refusal reason | [A new message with an undeclared refusal shows a new unavailable banner without a content notice](../demo/chat/tests/e2e/tests/message-moderation.spec.ts#L201) | A new message with an undeclared `blocked` reason stays unpublished in the composer, with an unavailable banner and no refusal notification. |
| Local picture policy refusal | [a picture refused for nudity stays out of the room and on its chip](../demo/chat/tests/e2e/tests/message-picture-moderation.spec.ts#L129) | The local text verdict allows the text and the `nudity` verdict rejects the picture. The message stays unpublished, the composer keeps the draft and received chip, and the author gets a refusal notification. |
| External picture check gets HTTP 503, then allows a retry | [an unavailable picture returns its chip and a corrected retry publishes once](../demo/chat/tests/e2e/tests/message-picture-moderation.spec.ts#L395) | The browser saves the compatible provider and image model in Settings. The 503 leaves the text and received chip in the composer, with no publication or notification. After the send pause ends, an allowed retry publishes one message with one picture and clears both inputs. Each attempt makes one local text call with empty `imageHashes` and one `compatible` image call with an image hash, the selected model and the credential fingerprint. |
| Chat key replacement | [send the first message with the replacement credential](../demo/chat/tests/e2e/tests/integrations.spec.ts#L465) in [replaces a moderation provider key and resets only the confirmed override](../demo/chat/tests/e2e/tests/integrations.spec.ts#L365) | The next moderation request to `compatible` carries the replacement key's fingerprint. The allowed message appears in the room. |
| Chat reset confirmation and row isolation | [decline a stale Reset, cancel a fresh one, then reset the compatible key](../demo/chat/tests/e2e/tests/integrations.spec.ts#L483) and [reset OpenAI to its environment key without a warning](../demo/chat/tests/e2e/tests/integrations.spec.ts#L526) | A stale confirmation is rejected and cancellation leaves the override in place. Confirmed reset shows `Not set` for the compatible key while the OpenAI row stays `Set here`. Resetting the OpenAI row then restores `From env`. |
| Chat external route has no key after reset | [keep the next message as a draft without calling the provider](../demo/chat/tests/e2e/tests/integrations.spec.ts#L508) | With the compatible provider still selected and no env key, the next message stays unpublished in the composer, shows an unavailable banner and produces zero requests at the external emulator. |
| Chat key values stay out of the browser | [replaces a moderation provider key and resets only the confirmed override](../demo/chat/tests/e2e/tests/integrations.spec.ts#L365) | The tested key values are absent from the DOM and received WebSocket frames. |
| React key editor on Tasks | [sets, replaces and resets the external model provider key](../demo/tasks/tests/e2e/tests/integrations.spec.ts#L201) | The password input starts empty on both edits. The live row shows `Set here` after saving and replacing the key, then `Not set` after confirming reset. |
| Angular key editor on Polls | [sets, replaces and resets the OpenAI-compatible key on the live row](../demo/polls/tests/e2e/tests/integrations.spec.ts#L331) | The input starts empty on both edits. The live row shows `Set here` after saving and replacing the key, then `Not set` after confirming reset. |
| Stand success responses | [stand.external-model-protocols answers every entrance in its own envelope](../demo/chat/tests/e2e/tests/stand-external-model.spec.ts#L113) | OpenAI and compatible return Chat Completions envelopes, and Claude returns a Messages envelope. The test checks the response fields and usage counts, and observes each request's destination, protocol, model and credential fingerprint. |
| Stand error responses | [stand.external-model-errors fails a call in its protocol envelope, then answers from the same queue](../demo/chat/tests/e2e/tests/stand-external-model.spec.ts#L270) | A scripted 429 comes back in the Chat Completions or Claude Messages error envelope. The next queued answer still reaches the compatible entrance. |
| Saved settings per moderation role | [`testEachRoleTakesItsSavedSettingsOnTheNextCheckWhileTheOneInFlightKeepsItsOwn`](../framework/tests/Integration/ModerationAgentIntegrationTest.php#L489) | For each role, the in-flight check finishes with its original profile and the next check sees its saved settings. Resetting the role's external URL restores the env URL while keeping its saved local URL. |
| No effective external key | [`testAProviderLeftWithoutItsKeyIsUnavailableUntilTheSettingIsPutRightWithoutARestart`](../framework/tests/Integration/ModerationAgentIntegrationTest.php#L575) | With the external provider saved and its key missing, the agent returns `service_unavailable` and creates no client. An explicit switch to `local` restores checks without a daemon restart. |
| Credential rotation while a check is active | [`testTheActiveCheckKeepsItsEnvClientAndTheNextCheckUsesTheLatestStoredKey`](../framework/tests/Integration/ModerationAgentIntegrationTest.php#L647) | The active text check keeps its env client. The next text check uses the latest stored key, while the image role still uses its own OpenAI provider and env key. |
| Env credential after reset | [`testTheNextResidentCheckUsesTheEnvCredentialAfterReset`](../framework/tests/Integration/ModerationAgentIntegrationTest.php#L704) | The emulator observes a text moderation request with the stored key before reset and the env key's fingerprint on the next request. Both checks are allowed. |
| Claude Messages verdicts | [`testClaudeMessagesProduceTheModerationVerdict`](../framework/tests/Integration/ModerationAgentIntegrationTest.php#L824) | The agent allows text and denies a photo for `nudity`. An undeclared moderation reason, a Claude refusal and HTTP 429 each produce `service_unavailable`. |
| Chat Completions verdicts | [`testChatCompletionsProduceTheModerationVerdict`](../framework/tests/Integration/ModerationAgentIntegrationTest.php#L929) | On both OpenAI and compatible routes, the agent allows text and images, denies text for `spam` and images for `nudity`, and reports `service_unavailable` on HTTP 429. |

## Troubleshooting

| Symptom | Cause to check first |
|---|---|
| Message stuck in *checking* | Ollama unreachable from the container, or a cold model load still running; the fixed whole-chain wait ends at `moderation.check_timeout_sec` |
| `Moderation is unavailable right now` | The model returned unparseable output, or the request errored — read the daemon log for the raw body |
| Settings change had no effect | An active model request keeps its resolved profile; a saved role setting overrides its environment default |
| External call fails immediately | Model name still an Ollama tag; or the URL is not `https://` |
| Moderation resolves `local` after setting `external` in `.env` | A saved `moderation.*` row overrides the environment default; check both provider and model for the role |
| Photo stuck on *Checking your photo…* | The moderator cannot reach the model, or `qwen2.5vl:3b` is not pulled; the wait ends as `service_unavailable` after `moderation.check_timeout_sec` (90 s by default) at the latest |
| `Photos cannot be checked right now.` | `service_unavailable`: model unreachable, model tag unknown to the provider, an answer that is not a verdict, or `external` selected without `LLM_EXTERNAL_API_KEY` — read the daemon log |
| A `moderation.image.*` edit changed nothing for a photo or attachment | The check had already started; the next check resolves the updated profile |
| `LLM_EXTERNAL_API_KEY` empty inside the container after editing `.env` | The container was restarted, not recreated — `env_file` is only read at creation. Run `up -d` (see section 3, step 2) |
