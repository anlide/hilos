import { describe, expect, it } from 'vitest'
import {
  createHilosOauthProviderFieldReset,
  createHilosOauthRedirectReset,
  type HilosOAuthFieldRow,
  type HilosOAuthRedirectRow,
} from '../../../src/admin/security/index.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { createSignal } from '../../../src/state/signal.js'
import {
  confirmationHarness,
  describeResetWindow,
  focusTable,
} from '../resetWindowHarness.js'

const address: HilosOAuthRedirectRow = {
  key: 'auth.oauth.redirect',
  value: 'https://a.example/back',
  source: 'db',
  setState: true,
  defaultValue: '',
  defaultSource: 'default',
  defaultSetState: false,
}

const field: HilosOAuthFieldRow = {
  key: 'google.client_id',
  providerKey: 'google',
  field: 'client_id',
  label: 'Client ID',
  type: 'string',
  secret: false,
  value: 'id-a',
  source: 'db',
  setState: true,
  defaultValue: '',
  defaultSource: 'default',
  defaultSetState: false,
  resetDisabledReason: null,
}

describeResetWindow('OAuth return-address reset', {
  page: HilosPages.SECURITY_OAUTH,
  key: address.key,
  initial: address,
  edited: { ...address, value: 'https://b.example/back' },
  fallback: { ...address, value: '', source: 'default', setState: false },
  copy: 'Already reset elsewhere.',
  args: [],
  create: (context, live) =>
    createHilosOauthRedirectReset(context, focusTable(live), {
      sendRedirectReset: context.send,
    }),
})

describeResetWindow('OAuth provider field reset', {
  page: HilosPages.SECURITY_OAUTH_PROVIDER,
  key: field.key,
  initial: field,
  edited: { ...field, value: 'id-b' },
  fallback: { ...field, value: '', source: 'default', setState: false },
  copy: 'Already reset elsewhere.',
  args: [field.providerKey, field.field],
  create: (context, live) =>
    createHilosOauthProviderFieldReset(
      context,
      focusTable(live),
      { sendProviderReset: context.send },
      createSignal(field.providerKey),
    ),
})

describe('OAuth provider field identity', () => {
  function setup() {
    const context = confirmationHarness(HilosPages.SECURITY_OAUTH_PROVIDER)
    const provider = createSignal(field.providerKey)
    const live = createSignal<HilosOAuthFieldRow | undefined>(field)
    const reset = createHilosOauthProviderFieldReset(
      context,
      focusTable(live),
      { sendProviderReset: context.send },
      provider,
    )
    reset.start()

    return { ...context, live, provider, reset }
  }

  it('does not open for a stored secret', () => {
    const { live, reset } = setup()
    const secret = {
      ...field,
      key: 'google.client_secret',
      field: 'client_secret',
      label: 'Client secret',
      secret: true,
      value: null,
      defaultValue: null,
    }
    live.set(secret)
    expect(reset.open(secret.key)).toBe(false)
  })

  it('marks a row under the same key with a different provider as gone', () => {
    const { live, reset } = setup()
    expect(reset.open(field.key)).toBe(true)
    live.set({ ...field, providerKey: 'github' })
    expect(reset.notice.get()).toEqual({
      kind: 'deleted',
      text: 'Already reset elsewhere.',
    })
    expect(reset.canSubmit.get()).toBe(false)
  })

  it('closes on a provider change within the same page scope', () => {
    const { provider, reset } = setup()
    expect(reset.open(field.key)).toBe(true)
    provider.set(field.providerKey)
    expect(reset.openState.get()).toBe(true)
    provider.set('github')
    expect(reset.openState.get()).toBe(false)
    expect(reset.shown.get()).toBeNull()
  })
})
