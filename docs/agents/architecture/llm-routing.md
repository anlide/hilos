# Architecture: LLM Routing

Read this before touching `framework/backend/LLM`, before adding an agent that
talks to an LLM, or before changing how a provider is chosen. This is the
normative design the bot-agents Phase-1 leaves build against (routing engine,
runtime bot-agent abstraction, Ollama hardening, per-token external API). It is
the ADR that replaces the single global provider switch with a named-profile
routing model.

HIL-256 defined the routing design and HIL-257 implemented the profile engine.
Markers identify the leaves that will land the remaining routing behavior.

## Why this exists — historical motivation

At the time of HIL-256, provider selection was a single process-wide env switch.
The branches below record that starting point, not instructions for adding a
moderator today. `ClientFactory` read `LLM_CHAT_PROVIDER` and returned one
provider for the whole daemon:

```php
$provider = Hilos::$env[EnvConstants::LLM_CHAT_PROVIDER]->string();
return $provider === LLMConstants::PROVIDER_EXTERNAL
    ? self::createExternalChatProvider()   // AsyncOpenAIChatProvider
    : self::createLocalChatProvider();     // AsyncOllamaChatProvider
```

That is wrong for bot-agents: different tasks want different backends at the
same time — a stronger external model writes a bot reply, an analyzer summarizes
context, and the former project-owned message moderator had its own provider
configuration.
At the time, the chat demo worked around the missing framework layer by
re-implementing provider choice three times, keyed by different config sources:

- `BotAgent` and the former message moderator used settings.
- `ChatContextAnalyzerAgent` used env.

Each duplicates `provider === external ? createChatClient() :
createChatClientWithConfig(url ?: LLM_LOCAL_URL, model)`. The only override seam,
`createChatClientWithConfig()`, picks the provider **implicitly from whether an
apiKey is non-empty** — so provider cannot be chosen independently of
credentials, and it only knows Ollama-vs-OpenAI. This copy-paste is the routing
model, unfactored, living in application code. This ADR lifts it into the
framework.

## Decision

Route by **named LLM profiles**. A caller asks for a profile by key; the
framework resolves the key to a concrete, immutable client configuration and
hands back a ready `AsyncChatLLMInterface`. Profiles are **defined in the env
catalog as defaults and overridable per-project via settings**. Provider is an
**explicit dimension** of a profile, decoupled from credentials. The model is
**task-oriented now** and **reserves a worker/node placement dimension** as a
declared extension point for the daemon-cluster stage.

### 1. The profile is the unit of routing

A profile is a named, fully-resolved recipe for one LLM conversation role:

```
LlmProfile {
  key:        string        // e.g. 'chat.bot', 'chat.analyzer'
  provider:   LlmProvider   // enum: local | external | openai | claude — explicit, not derived
  url:        string        // endpoint base
  model:      string
  apiKey:     ?string       // null for keyless local; required by every remote provider
  timeoutSec: float
  // reserved extension point — see §4:
  placement:  ?string       // node/worker capability hint; null today
}
```

`key` is a stable string owned by the caller's domain (the chat demo owns
`chat.*`). The framework does not enumerate application profile keys; it
enumerates the **fields** a profile resolves to. Provider is an explicit enum on
the profile, from a closed list in code. The wire protocol belongs to the
provider rather than to the profile: `LlmProvider::protocol()` names it.
Resolving a remote provider without its own API key is a configuration error
surfaced as `LLMConfigurationException`, never a silent fallback to local or to
another provider's key.

The framework owns `hilos.moderation.text` for `TEXT` / `TEXT_WITH_FILES` and
`hilos.moderation.image` for `IMAGE`, declared beside `default` in
`framework/backend/LLM/Routing/LlmProfileCatalogStub.php` (the key names are
`ModerationLlmConstants::PROFILE_TEXT` / `PROFILE_IMAGE`). `LlmRouter::catalog()`
folds that framework catalog under the project's own `LLM_PROFILE_CATALOG`, so
the built-in keys resolve in a project that declares only its own keys; a
project entry under a built-in key replaces the framework one. Use them for the
common [moderator](moderation.md).

Chat has no project-owned moderation profiles. Its outgoing messages,
attached pictures, profile photos and own-name checks use the framework's
`hilos.moderation.text` and `hilos.moderation.image` profiles. The demo keeps
its own profiles for bot replies and context analysis.

Each moderation role can select any provider of that list. The selection
determines the protocol, the address and the API key variable, as
[§2](#2-resolution-env-defaults-settings-override) lays out. A role takes any of
the four from its `HILOS_MODERATION_*_PROVIDER` env variable. A saved role
setting wins over env. Vue Settings offers Local (Ollama), OpenAI, Claude and
OpenAI-compatible service in the provider editor. The model stays a separate
free-text setting for that role.

### 2. Resolution: env defaults, settings override

`LlmRouter::resolve()` first selects the catalog entry's env provider. If the
text or image moderation role's own provider env names an unknown provider, a
valid saved provider setting supplies the provider for the base profile. Reset clears
that choice and restores the env configuration error. `resolveBase()` always
checks the env provider directly.

The router builds the base profile from the catalog using the selected provider,
then applies the project's optional `LLM_PROFILE_OVERRIDE` source and finally
`FrameworkLlmProfileOverrideSource` for the two moderation roles. That source
reads the [role settings](moderation.md#models-and-settings) afresh through
`Hilos::$setting`. Profile resolution makes no request to a model.

Each provider has its own protocol, address and API key variable:

| Provider | Protocol | Address | API key variable |
|---|---|---|---|
| `local` | `ollama` | the role's local URL, below | none |
| `external` | `openai-chat` | the moderation role's compatible service URL, or `LLM_EXTERNAL_URL` | `LLM_EXTERNAL_API_KEY` |
| `openai` | `openai-chat` | `https://api.openai.com` | `LLM_OPENAI_API_KEY` |
| `claude` | `claude-messages` | `https://api.anthropic.com` | `LLM_CLAUDE_API_KEY` |

`LLM_PROVIDER_ENDPOINT_URL` moves `openai` and `claude` to another host. When it
is set, their addresses are `<base>/openai/v1` and `<base>/claude`, and a trailing
slash on the base is forgiven. It is empty by default and never moves `external`
or `local`. The `openai` provider then sends Chat Completions to
`<base>/openai/v1/chat/completions`. The `external` provider appends
`/chat/completions` to a nonempty path on its resolved base URL, or
`/v1/chat/completions` when that path is empty.

`LlmProvider::remoteUrl()` supplies the remote addresses for env profiles and
the Chat override source. `FrameworkLlmProfileOverrideSource::fromSettings()`
also uses it for named OpenAI and Claude. For `external` it first reads
`moderation.text.external_url` or `moderation.image.external_url` for the
respective role. A saved address must be an absolute HTTPS URL with a host and
without user info, a query or a fragment. An empty value or Reset falls back to
`LLM_EXTERNAL_URL`.

The working router first selects the provider from the saved profile settings
and env defaults, then attaches the credential for the effective provider.
A saved `local` choice needs no key even if the env profile selects a remote
provider. With Moderation enabled, the router reads a selected remote provider's
stored API key afresh. A missing row or SQL `NULL` falls back to the same
provider's env variable via `LlmProvider::requireApiKey()`. Projects without
Moderation use env for remote keys. A storage read failure raises
`LLMConfigurationException` before dispatch.

The provider name and key also have these configuration refusals:

- `Unknown LLM provider '<value>'; expected one of: local, external, openai, claude`
  for a name outside the list;
- `LLM profile '<key>' selects provider '<provider>', but <variable> is empty`
  for a remote provider whose own key variable is empty.

For `local`, the address comes from the role's `url` setting. An empty setting
uses the role's `HILOS_MODERATION_*_URL`, then `LLM_LOCAL_URL`. The moderation
role's model comes from its own setting or env default on every provider. In the
built-in `default` profile, `LLM_LOCAL_CHAT_MODEL` names the `local` model and
`LLM_EXTERNAL_CHAT_MODEL` names the model on every remote provider, `openai` and
`claude` included. See [Service keys](service-keys.md#model-provider-keys) for
the credential sources an administrator sees.

A new call resolves the key again. A call already in progress keeps its
resolved profile and client until it finishes. Its refusal trace and logs
redact that attempt's key even if a newer value has been stored.

Use `llm:ping` to list profile keys, or `llm:ping hilos.moderation.text` to
inspect a role's resolved provider, protocol, URL, model, timeout, placement and
API key source. **Base profile (env)** uses `resolveBase()`, an env-only
snapshot of the CLI process. **Effective profile** uses the working resolver
with saved settings and the selected provider's database override or env key.
The `api key` line reports a fingerprint and the source, either
`database override` or `env <variable>`, and reads `absent` for a keyless
profile. When effective resolution refuses, the command prints safe diagnostics
and, for a profile configuration refusal, a `Responsible env vars` line that
includes the address and key variables of the remote provider env selects.
Add `--probe` to send a minimal chat request using the effective profile. The
reply snippet redacts that attempt's key before shortening the text.

#### Upgrading an existing external role

Before upgrading an installation that uses `external`, record the resolved
provider, URL and model for each external moderation profile and the key
source. Retain the saved role settings or role env defaults and the existing
`LLM_EXTERNAL_*` values in their current roles. Keep the key value out of the
record.

An existing `external` choice in settings or the role's env still uses
`LLM_EXTERNAL_URL` while the new `external_url` setting is empty. The role keeps
its configured model and uses the existing `LLM_EXTERNAL_API_KEY` when no
stored key overrides it. Resetting the role's `external_url` restores this
address.

To verify the upgrade end to end, compare the effective address, model and
key source and confirm that a moderation check reaches the same destination
through the [stand emulator](../stand-services.md#the-external-model-resident)
(not in the code yet — HIL-2545).

### 3. The router API — one seam above `ClientFactory`

A `Message` may carry pictures as `MessageImage` values alongside its text.
Choose a model with image support whenever the caller sends pictures. Each
protocol carries images in its own format.

- Ollama receives base64 image data in `images` on `/api/generate`.
- The `openai-chat` client sends OpenAI-compatible Chat Completions with
  text and `image_url` content parts. It appends `/chat/completions` to the
  profile's base path and uses `/v1` when the URL has no path.
- Named OpenAI uses the OpenAI address and its own key. A separately named
  OpenAI-compatible service uses its configured base URL and its own key.
  Both speak `openai-chat` and share that client for text and images.
- Named Claude uses its own key and the Anthropic Messages protocol for text
  and images. The client posts Messages JSON to `/v1/messages` with
  `x-api-key` and `anthropic-version: 2026-10-21`; system instructions go in the
  top-level `system` field, while user and assistant content stays in
  `messages`. Text and base64 images use Messages content blocks. The default
  `max_tokens` is 1024, and the request does not send `temperature`.

The Ollama, OpenAI-compatible, and Claude Messages clients implement
`Hilos\LLM\Contract\AsyncChatLLMWithUsageInterface`. Its
`consumeResultWithUsage()` returns a `Hilos\LLM\DTO\ChatGenerateResult` with
trimmed `text` and independent `inputTokens` and `outputTokens` counts. A
reported `0` is a known count. Each missing or invalid count is `null`, even
when the other count is available. Both consumption methods take the same
ready response from the buffer, so choose one per generation. Claude takes
both counts from its response usage object independently.

Use these methods on the framework's `LlmRouter` class.

- `public function resolve(string $profileKey): LlmProfile` returns the
  immutable profile resolved by [§2](#2-resolution-env-defaults-settings-override).
- `public function chatClientFor(string $profileKey): AsyncChatLLMInterface`
  resolves the key and passes the resulting profile to
  `ClientFactory::createChatClientForProfile()` to build the configured client.

With the client returned by `chatClientFor()`, start generation and advance
it as usual. When the result is ready, check for usage support before reading.

```php
use Hilos\LLM\Contract\AsyncChatLLMWithUsageInterface;

if ($client->hasResult()) {
    if ($client instanceof AsyncChatLLMWithUsageInterface) {
        $result = $client->consumeResultWithUsage();
        $text = $result->text;
        $inputTokens = $result->inputTokens;
        $outputTokens = $result->outputTokens;
    } else {
        $text = $client->consumeResult();
    }
}
```

The factory picks the client by the protocol of the profile's provider:
`ollama` (`local`) builds `AsyncOllamaChatProvider`, `openai-chat`
(`external`, `openai`) builds `AsyncOpenAIChatProvider`, and `claude-messages`
(`claude`) builds `AsyncClaudeMessagesChatProvider`. A Claude response that is
not a completed message, contains no text, or is a provider refusal raises
`LLMResponseException`; HTTP, TLS, and timeout failures raise
`LLMRequestException`. The client does not expose a partial generation as a
result.

For moderation, transport or provider failures and malformed model verdicts
become `service_unavailable`. A normal `allow: false` response with an allowed
content reason remains a moderation decision; a Claude provider refusal is an
availability failure, not a content verdict.

In the built-in catalog, `LLM_CHAT_PROVIDER` selects the env provider for
`default`. `HILOS_MODERATION_TEXT_PROVIDER` selects it for
`hilos.moderation.text`, and `HILOS_MODERATION_IMAGE_PROVIDER` selects it for
`hilos.moderation.image`.

The consumer manages its client instances and handles their requests. Text
and image moderation use independent provider and model settings. The
[shared moderator](moderation.md#one-door-and-one-moderator) processes one
active attempt at a time. For each check, it resolves the effective profile
and reuses the current client if it was built for that profile. When the
profile changes, the moderator builds a replacement. A `TEXT` check configured
for Ollama waits in the shared queue while a slow external `IMAGE` attempt is
active.

`createChatClientWithConfig()`'s implicit apiKey-means-external rule is retired;
the router selects provider from the profile's explicit `provider` field.

### 4. Reserved: worker/node placement (daemon-cluster)

The daemon-cluster stage will run heavy LLM workers on capable nodes. This ADR
**does not** implement placement, but reserves the seam so the contract does not
have to be reopened:

- `LlmProfile.placement` is a declared, currently-null field: a hint describing
  what kind of node/worker should serve this profile (e.g. a capability tag such
  as `gpu-local`, or `any`).
- `LlmRouter.chatClientFor()` is the choke point where a future cluster-aware
  resolver can decide to serve the profile in-process or dispatch it to a worker
  on another node, without changing any caller.

Callers depend only on `chatClientFor(key)` returning an
`AsyncChatLLMInterface`. Whether that client talks to a local socket or, later,
to a remote worker is a router concern. Nothing in the profile contract assumes
same-process execution.

## What migrates

The original migration moved chat's bot, message moderator and analyzer onto
named profiles, replacing their copied provider branches. HIL-1627 retired the
project moderator and its profiles; chat now consumes the common moderation
door. The test stand points both framework moderation profiles,
`hilos.moderation.text` and `hilos.moderation.image`, at the model emulator
through `HILOS_MODERATION_TEXT_URL` and `HILOS_MODERATION_IMAGE_URL` (see
[stand-services.md](../stand-services.md)).

`FrameworkLlmProfileOverrideSource` applies the local URL rule in
[§2](#2-resolution-env-defaults-settings-override) to both roles, so the stand's
env addresses apply when the role's URL setting is empty.

The project bot uses `ChatLlmProfileOverrideSource`. If the bot's env base
resolves to a remote provider and Settings switches it to `local` with an empty
URL, the bot uses `LLM_LOCAL_URL`.

## Non-goals of this ADR

- **Token streaming.** Both providers hardcode `stream=false`; streaming is a
  separate concern and not introduced by profiles.
- **Multiplexed in-flight requests per client.** Each client handles one
  in-flight request at a time.
- **Cost/usage accounting.** Prices, budgets and durable usage reporting
  belong to AI Usage and Billing (HIL-260).
- **Placement implementation.** Reserved (§4), delivered with daemon-cluster.

## Phase-1 leaves this gates

- **HIL-257** — the `LlmRouter` + profile resolution engine (this contract).
- **HIL-258** — runtime bot-agent abstraction consuming `chatClientFor()`.
- **HIL-259** — Ollama local engine hardening behind the `LOCAL` provider.
- **HIL-260** — cost and usage accounting.
