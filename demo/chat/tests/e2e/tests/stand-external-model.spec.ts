import { test, expect } from '../test.js'

import { STAND_GATEWAY_URL } from '../../../../../framework/frontend/scripts/standGateway.mjs'
import { modelKey } from '../../../../../framework/frontend/scripts/standModel.mjs'
import {
  credentialId,
  dictateExternalModelAnswer,
  dictateExternalModelError,
  EXTERNAL_MODEL_PATHS,
  forgetExternalModelKey,
  readExternalModelRequests,
} from '../../../../../framework/frontend/scripts/standExternalModel.mjs'

// spec-owner: stand — the stand's external model

// The stand's external model, proved on the gateway itself (HIL-263). The PHP unit
// holds the resident to its contract over a pair of sockets; this file proves what
// that unit cannot see — the resident is registered in the real gateway, answers
// over TLS, and the spec helper speaks with it: a dictation reaches the call at
// whichever entrance it arrives, in that entrance's envelope, once, queued with
// the key's errors, and scoped to its key.
//
// No browser: the product is not involved. Each entrance is called with the
// headers and the body of its protocol, and each test coins its own key, so it
// disturbs no other spec. /test/reset is never called here — it would wipe what
// the other workers dictated.

/** A destination of the external model. */
type Destination = keyof typeof EXTERNAL_MODEL_PATHS

/** The model and the credential a test's client sends to each destination. */
const CLIENTS: Record<Destination, { model: string; credential: string }> = {
  openai: { model: 'stand-openai-model', credential: 'stand-openai-key' },
  compatible: {
    model: 'stand-compatible-model',
    credential: 'stand-compatible-key',
  },
  claude: { model: 'stand-claude-model', credential: 'stand-claude-key' },
}

/** What one call of an entrance came back with. */
interface ProviderAnswer {
  status: number
  body: Record<string, unknown>
}

/**
 * Ask the external model the way a provider client does, with a conversation that mentions a key.
 *
 * @param destination The destination whose entrance is called.
 * @param key The string the conversation carries, as a spec's message text would be.
 * @returns The status and the decoded body.
 */
async function ask(
  destination: Destination,
  key: string,
): Promise<ProviderAnswer> {
  const { model, credential } = CLIENTS[destination]
  const messages = [{ role: 'user', content: `Moderate the message: ${key}` }]
  const call: { headers: Record<string, string>; body: object } =
    destination === 'claude'
      ? {
          headers: {
            'x-api-key': credential,
            'anthropic-version': '2023-06-01',
          },
          body: { model, max_tokens: 64, messages },
        }
      : {
          headers: { Authorization: `Bearer ${credential}` },
          body: { model, messages },
        }
  const response = await fetch(
    `${STAND_GATEWAY_URL}${EXTERNAL_MODEL_PATHS[destination]}`,
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', ...call.headers },
      body: JSON.stringify(call.body),
    },
  )

  return {
    status: response.status,
    body: (await response.json()) as Record<string, unknown>,
  }
}

/**
 * Await every owned key's teardown and retain the body's thrown value unchanged
 * when cleanup succeeds, following the fixture teardown's aggregation contract.
 *
 * @param keys All keys reserved before their first request.
 * @param bodyErrors The body's thrown value, if it failed, including undefined.
 */
async function cleanupExternalModelKeys(
  keys: readonly string[],
  bodyErrors: readonly unknown[],
): Promise<void> {
  const results = await Promise.allSettled(
    keys.map((key) => forgetExternalModelKey(key)),
  )
  const errors = [...bodyErrors]
  for (const result of results) {
    if (result.status === 'rejected') errors.push(result.reason)
  }
  if (bodyErrors.length === 1 && errors.length === 1) throw errors[0]
  if (errors.length > 0)
    throw new AggregateError(errors, 'External model key cleanup failed', {
      cause: errors[0],
    })
}

test('stand.external-model-protocols answers every entrance in its own envelope', async () => {
  const keys: string[] = []
  const bodyErrors: unknown[] = []

  try {
    const key = modelKey()
    keys.push(key)

    await test.step('One key answers at every entrance, in the order dictated', async () => {
      await dictateExternalModelAnswer(key, 'openai answer', {
        inputTokens: 11,
        outputTokens: 3,
      })
      await dictateExternalModelAnswer(key, 'compatible answer', {
        inputTokens: 5,
        outputTokens: 7,
        stopReason: 'length',
      })
      await dictateExternalModelAnswer(key, 'claude answer', {
        inputTokens: 13,
        outputTokens: 2,
      })

      expect(await ask('openai', key)).toEqual({
        status: 200,
        body: {
          id: expect.stringMatching(/^chatcmpl-stand-[a-f0-9]{16}$/),
          object: 'chat.completion',
          created: expect.any(Number),
          model: 'stand-openai-model',
          choices: [
            {
              index: 0,
              message: { role: 'assistant', content: 'openai answer' },
              finish_reason: 'stop',
            },
          ],
          usage: { prompt_tokens: 11, completion_tokens: 3, total_tokens: 14 },
        },
      })
      expect(await ask('compatible', key)).toEqual({
        status: 200,
        body: {
          id: expect.stringMatching(/^chatcmpl-stand-[a-f0-9]{16}$/),
          object: 'chat.completion',
          created: expect.any(Number),
          model: 'stand-compatible-model',
          choices: [
            {
              index: 0,
              message: { role: 'assistant', content: 'compatible answer' },
              finish_reason: 'length',
            },
          ],
          usage: { prompt_tokens: 5, completion_tokens: 7, total_tokens: 12 },
        },
      })
      expect(await ask('claude', key)).toEqual({
        status: 200,
        body: {
          id: expect.stringMatching(/^msg_stand_[a-f0-9]{16}$/),
          type: 'message',
          role: 'assistant',
          model: 'stand-claude-model',
          content: [{ type: 'text', text: 'claude answer' }],
          stop_reason: 'end_turn',
          stop_sequence: null,
          stop_details: null,
          usage: { input_tokens: 13, output_tokens: 2 },
        },
      })
    })

    await test.step('The observations name where each call went and with which credential', async () => {
      expect(await readExternalModelRequests(key)).toEqual([
        {
          ordinal: 1,
          key,
          destination: 'openai',
          protocol: 'chat-completions',
          model: 'stand-openai-model',
          credential: credentialId('stand-openai-key'),
          imageHashes: [],
        },
        {
          ordinal: 2,
          key,
          destination: 'compatible',
          protocol: 'chat-completions',
          model: 'stand-compatible-model',
          credential: credentialId('stand-compatible-key'),
          imageHashes: [],
        },
        {
          ordinal: 3,
          key,
          destination: 'claude',
          protocol: 'messages',
          model: 'stand-claude-model',
          credential: credentialId('stand-claude-key'),
          imageHashes: [],
        },
      ])
    })
  } catch (error) {
    bodyErrors.push(error)
  } finally {
    await cleanupExternalModelKeys(keys, bodyErrors)
  }
})

test('stand.external-model-isolation keeps a key to its own calls until forgotten', async () => {
  const keys: string[] = []
  const bodyErrors: unknown[] = []

  try {
    const owned = modelKey()
    keys.push(owned)
    const foreign = modelKey()
    keys.push(foreign)

    await test.step('A foreign key is refused without spending the owned answer', async () => {
      await dictateExternalModelAnswer(owned, 'mine')

      expect(await ask('openai', foreign)).toEqual({
        status: 503,
        body: { ok: false, error: 'ANSWER_NOT_DICTATED' },
      })
      expect(await ask('claude', owned)).toMatchObject({
        status: 200,
        body: { content: [{ type: 'text', text: 'mine' }] },
      })
      expect(
        (await readExternalModelRequests(owned)).map(
          ({ destination }) => destination,
        ),
      ).toEqual(['claude'])
    })

    await test.step('A forgotten key keeps neither its observations nor an unspent answer', async () => {
      await dictateExternalModelAnswer(owned, 'unspent')

      await forgetExternalModelKey(owned)

      expect(await readExternalModelRequests(owned)).toEqual([])
      expect(await ask('compatible', owned)).toEqual({
        status: 503,
        body: { ok: false, error: 'ANSWER_NOT_DICTATED' },
      })
    })
  } catch (error) {
    bodyErrors.push(error)
  } finally {
    await cleanupExternalModelKeys(keys, bodyErrors)
  }
})

test('stand.external-model-errors fails a call in its protocol envelope, then answers from the same queue', async () => {
  const keys: string[] = []
  const bodyErrors: unknown[] = []

  try {
    const key = modelKey()
    keys.push(key)

    await test.step('A dictated 429 fails each protocol in its own envelope, and the answer behind it follows', async () => {
      await dictateExternalModelError(key, 429)
      await dictateExternalModelError(key, 429)
      await dictateExternalModelAnswer(key, 'after the limit')

      expect(await ask('openai', key)).toEqual({
        status: 429,
        body: {
          error: {
            message: 'Dictated by the stand',
            type: 'requests',
            param: null,
            code: 'rate_limit_exceeded',
          },
        },
      })
      expect(await ask('claude', key)).toEqual({
        status: 429,
        body: {
          type: 'error',
          error: { type: 'rate_limit_error', message: 'Dictated by the stand' },
        },
      })
      expect(await ask('compatible', key)).toMatchObject({
        status: 200,
        body: {
          choices: [
            {
              message: { role: 'assistant', content: 'after the limit' },
            },
          ],
        },
      })
      expect(await ask('compatible', key)).toEqual({
        status: 503,
        body: { ok: false, error: 'ANSWER_NOT_DICTATED' },
      })
    })
  } catch (error) {
    bodyErrors.push(error)
  } finally {
    await cleanupExternalModelKeys(keys, bodyErrors)
  }
})
