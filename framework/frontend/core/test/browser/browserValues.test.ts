import { afterEach, beforeEach, describe, expect, it } from 'vitest'

import { browserValue } from '../../src/browser/browserValue.js'
import {
  eraseBrowserValues,
  HILOS_BROWSER_VALUES,
} from '../../src/browser/browserValues.js'
import { onBrowserValueErased } from '../../src/browser/browserValueChanges.js'
import {
  PROFILE_RENAME_BROWSER_VALUE,
  PROFILE_RENAME_MEMORY_STORAGE_KEY,
  readProfileRenameMemory,
  writeProfileRenameMemory,
} from '../../src/profile/profileRenameMemory.js'
import {
  THEME_PICK_STORAGE_KEY,
  THEME_SETTINGS_STORAGE_KEY,
} from '../../src/theme/themeBrowser.js'
import {
  TABLE_VIEW_BROWSER_VALUE,
  TABLE_VIEW_STORAGE_KEY,
} from '../../src/table/tableViewPreference.js'

/** The smallest thing that answers like a `Storage`, plus a switch to make it refuse. */
function fakeStorage(options: { throws?: boolean } = {}): Storage {
  const entries = new Map<string, string>()
  const guard = (): void => {
    if (options.throws === true) {
      throw new Error('storage is not available')
    }
  }

  return {
    get length(): number {
      return entries.size
    },
    clear(): void {
      entries.clear()
    },
    getItem(key: string): string | null {
      return entries.get(key) ?? null
    },
    key(index: number): string | null {
      return [...entries.keys()][index] ?? null
    },
    removeItem(key: string): void {
      guard()
      entries.delete(key)
    },
    setItem(key: string, value: string): void {
      guard()
      entries.set(key, value)
    },
  }
}

/** Every string assigned to `document.cookie`, in order. */
let cookieWrites: string[] = []

function installBrowser(options: { throws?: boolean } = {}): void {
  const scope = globalThis as {
    sessionStorage?: Storage
    localStorage?: Storage
    document?: { cookie: string }
  }
  scope.sessionStorage = fakeStorage(options)
  scope.localStorage = fakeStorage(options)
  scope.document = {
    get cookie(): string {
      return ''
    },
    set cookie(written: string) {
      if (options.throws === true) {
        throw new Error('cookies are not available')
      }
      cookieWrites.push(written)
    },
  }
}

function uninstallBrowser(): void {
  const scope = globalThis as {
    sessionStorage?: Storage
    localStorage?: Storage
    document?: { cookie: string }
  }
  delete scope.sessionStorage
  delete scope.localStorage
  delete scope.document
}

const noCookieName = { sessionCookieName: undefined }
const cookieNamed = { sessionCookieName: 'hilos_session_token' }

describe('the framework registry', () => {
  it('is assembled with no browser anywhere in sight', () => {
    // The whole module graph was imported by this file with none of the three
    // globals installed: /privacy is prerendered, and a declaration is data.
    expect(HILOS_BROWSER_VALUES).toHaveLength(8)
    expect(HILOS_BROWSER_VALUES.map((value) => value.key)).toContain(
      THEME_PICK_STORAGE_KEY,
    )
    expect(HILOS_BROWSER_VALUES.map((value) => value.key)).toContain(
      THEME_SETTINGS_STORAGE_KEY,
    )
  })

  it('declares the exact name window key, store and label beside its writer', () => {
    expect(PROFILE_RENAME_BROWSER_VALUE).toEqual({
      store: 'session',
      key: 'hilos.profile.rename.window',
      label: 'Name change window',
    })
    expect(
      HILOS_BROWSER_VALUES.filter(
        (value) => value.key === PROFILE_RENAME_MEMORY_STORAGE_KEY,
      ),
    ).toEqual([PROFILE_RENAME_BROWSER_VALUE])
    expect(HILOS_BROWSER_VALUES).toContain(PROFILE_RENAME_BROWSER_VALUE)
  })

  it('declares the exact table view key, store and label beside its writer', () => {
    expect(TABLE_VIEW_BROWSER_VALUE).toEqual({
      store: 'local',
      key: 'hilos.table.views',
      label: 'Your table views in this browser',
    })
    expect(
      HILOS_BROWSER_VALUES.filter(
        (value) => value.key === TABLE_VIEW_STORAGE_KEY,
      ),
    ).toEqual([TABLE_VIEW_BROWSER_VALUE])
  })

  it('names every value in a line a person can read', () => {
    for (const value of HILOS_BROWSER_VALUES) {
      expect(value.label).not.toBe('')
    }
  })

  it('declares the rotation ticket under the name this deployment gave it', () => {
    const rotation = HILOS_BROWSER_VALUES.find((one) => one.store === 'cookie')

    expect(typeof rotation?.key).toBe('function')
    expect(
      (rotation?.key as (context: typeof cookieNamed) => string | undefined)(
        cookieNamed,
      ),
    ).toBe('hilos_session_token_rotate')
  })
})

describe('eraseBrowserValues', () => {
  beforeEach(() => {
    cookieWrites = []
    installBrowser()
  })

  afterEach(() => {
    uninstallBrowser()
  })

  it('erases the table view document from the framework registry', () => {
    globalThis.localStorage.setItem(
      TABLE_VIEW_STORAGE_KEY,
      '{"version":1,"views":{"products":"tiles"}}',
    )
    const erased: string[] = []
    const stop = onBrowserValueErased((key) => erased.push(key))
    try {
      const swept = eraseBrowserValues(HILOS_BROWSER_VALUES, noCookieName)
      expect(swept).toContain('Your table views in this browser')
      expect(globalThis.localStorage.getItem(TABLE_VIEW_STORAGE_KEY)).toBeNull()
      expect(erased).toContain(TABLE_VIEW_STORAGE_KEY)
    } finally {
      stop()
    }
  })

  it('erases both theme values from the framework registry', () => {
    globalThis.localStorage.setItem(THEME_PICK_STORAGE_KEY, 'dark')
    globalThis.localStorage.setItem(THEME_SETTINGS_STORAGE_KEY, '{}')

    const swept = eraseBrowserValues(HILOS_BROWSER_VALUES, noCookieName)

    expect(globalThis.localStorage.getItem(THEME_PICK_STORAGE_KEY)).toBeNull()
    expect(
      globalThis.localStorage.getItem(THEME_SETTINGS_STORAGE_KEY),
    ).toBeNull()
    expect(swept).toContain('Your theme choice in this browser')
    expect(swept).toContain('Remembered theme settings for this site')
  })

  it('erases the name checkpoint and announces its key through the shared channel', () => {
    writeProfileRenameMemory({
      version: 1,
      userId: 42,
      open: true,
      step: 'form',
      draft: 'Unsaved',
      checkpoint: {
        baseline: { values: { name: 'Original' }, refreshed: [] },
        form: 'Unsaved',
        awaitingOccupation: false,
      },
      requestId: 'rename-1',
    })
    expect(readProfileRenameMemory()).not.toBeNull()
    globalThis.localStorage.setItem('project.key', 'untouched')
    const erased: string[] = []
    const stop = onBrowserValueErased((key) => erased.push(key))
    try {
      const swept = eraseBrowserValues(HILOS_BROWSER_VALUES, noCookieName)

      expect(swept).toContain('Name change window')
      expect(
        erased.filter((key) => key === PROFILE_RENAME_MEMORY_STORAGE_KEY),
      ).toEqual(['hilos.profile.rename.window'])
      expect(
        globalThis.sessionStorage.getItem(PROFILE_RENAME_MEMORY_STORAGE_KEY),
      ).toBeNull()
      expect(readProfileRenameMemory()).toBeNull()
      expect(globalThis.localStorage.getItem('project.key')).toBe('untouched')
    } finally {
      stop()
    }
  })

  it('takes a session key out of session storage and nowhere else', () => {
    globalThis.sessionStorage.setItem('kept', 'yes')
    globalThis.localStorage.setItem('kept', 'yes')

    const swept = eraseBrowserValues(
      [browserValue({ store: 'session', key: 'kept', label: 'A tab value' })],
      noCookieName,
    )

    expect(swept).toEqual(['A tab value'])
    expect(globalThis.sessionStorage.getItem('kept')).toBeNull()
    expect(globalThis.localStorage.getItem('kept')).toBe('yes')
  })

  it('takes a local key out of local storage and nowhere else', () => {
    globalThis.sessionStorage.setItem('kept', 'yes')
    globalThis.localStorage.setItem('kept', 'yes')

    const swept = eraseBrowserValues(
      [browserValue({ store: 'local', key: 'kept', label: 'A browser value' })],
      noCookieName,
    )

    expect(swept).toEqual(['A browser value'])
    expect(globalThis.localStorage.getItem('kept')).toBeNull()
    expect(globalThis.sessionStorage.getItem('kept')).toBe('yes')
  })

  it('expires a cookie on the path every cookie of this framework is written to', () => {
    const swept = eraseBrowserValues(
      [
        browserValue({
          store: 'cookie',
          key: 'hilos_ticket',
          label: 'A ticket',
        }),
      ],
      noCookieName,
    )

    expect(swept).toEqual(['A ticket'])
    expect(cookieWrites).toEqual(['hilos_ticket=; Max-Age=0; Path=/'])
  })

  it('builds a key the deployment names from the context it is given', () => {
    eraseBrowserValues(
      [
        browserValue({
          store: 'cookie',
          key: (context) =>
            context.sessionCookieName === undefined
              ? undefined
              : `${context.sessionCookieName}_rotate`,
          label: 'A ticket',
        }),
      ],
      cookieNamed,
    )

    expect(cookieWrites).toEqual([
      'hilos_session_token_rotate=; Max-Age=0; Path=/',
    ])
  })

  it('expires the rotation cookie both host-only and on the shared domain once per entry', () => {
    const erased: string[] = []
    const stop = onBrowserValueErased((key) => erased.push(key))
    try {
      const swept = eraseBrowserValues(HILOS_BROWSER_VALUES, {
        sessionCookieName: 'hilos_session_token',
        sessionCookieDomain: 'example.org',
      })

      expect(cookieWrites).toEqual([
        'hilos_session_token_rotate=; Max-Age=0; Path=/',
        'hilos_session_token_rotate=; Max-Age=0; Path=/; Domain=example.org',
      ])
      expect(
        swept.filter(
          (label) =>
            label === 'A one-time ticket for renewing the sign-in cookie',
        ),
      ).toEqual(['A one-time ticket for renewing the sign-in cookie'])
      expect(
        erased.filter((key) => key === 'hilos_session_token_rotate'),
      ).toEqual(['hilos_session_token_rotate'])
    } finally {
      stop()
    }
  })

  it('writes only the host-only expiry when the shared cookie domain is undefined', () => {
    const swept = eraseBrowserValues(HILOS_BROWSER_VALUES, {
      sessionCookieName: 'hilos_session_token',
      sessionCookieDomain: undefined,
    })

    expect(cookieWrites).toEqual([
      'hilos_session_token_rotate=; Max-Age=0; Path=/',
    ])
    expect(swept).toContain('A one-time ticket for renewing the sign-in cookie')
  })

  it('skips an entry whose key the deployment has not named, and does not report it', () => {
    const swept = eraseBrowserValues(
      [
        browserValue({
          store: 'cookie',
          key: () => undefined,
          label: 'A ticket',
        }),
        browserValue({ store: 'local', key: 'kept', label: 'A browser value' }),
      ],
      noCookieName,
    )

    expect(swept).toEqual(['A browser value'])
    expect(cookieWrites).toEqual([])
  })

  it('reports what it swept in declaration order', () => {
    const swept = eraseBrowserValues(
      [
        browserValue({ store: 'local', key: 'a', label: 'First' }),
        browserValue({ store: 'cookie', key: 'b', label: 'Second' }),
        browserValue({ store: 'session', key: 'c', label: 'Third' }),
      ],
      noCookieName,
    )

    expect(swept).toEqual(['First', 'Second', 'Third'])
  })

  it('is not a failure where there is no browser at all, and reports nothing swept', () => {
    uninstallBrowser()

    const swept = eraseBrowserValues(
      [
        browserValue({ store: 'session', key: 'a', label: 'First' }),
        browserValue({ store: 'local', key: 'b', label: 'Second' }),
        browserValue({ store: 'cookie', key: 'c', label: 'Third' }),
      ],
      noCookieName,
    )

    expect(swept).toEqual([])
  })

  it('is not a failure on a profile whose storage refuses, and reports nothing swept', () => {
    installBrowser({ throws: true })

    const swept = eraseBrowserValues(
      [
        browserValue({ store: 'session', key: 'a', label: 'First' }),
        browserValue({ store: 'local', key: 'b', label: 'Second' }),
        browserValue({ store: 'cookie', key: 'c', label: 'Third' }),
      ],
      noCookieName,
    )

    expect(swept).toEqual([])
  })

  it('does not report a cookie as swept when writing document.cookie throws', () => {
    installBrowser({ throws: true })

    const swept = eraseBrowserValues(
      [
        browserValue({
          store: 'cookie',
          key: 'hilos_session_token_rotate',
          label: 'A ticket',
        }),
      ],
      {
        sessionCookieName: 'hilos_session_token',
        sessionCookieDomain: 'example.org',
      },
    )

    expect(swept).toEqual([])
    expect(cookieWrites).toEqual([])
  })

  it('reports a store as not reached when the browser refuses even to name it', () => {
    // Chrome with every cookie blocked throws from the global getter itself,
    // before any removeItem could be reached.
    Object.defineProperty(globalThis, 'sessionStorage', {
      configurable: true,
      get() {
        throw new DOMException('denied', 'SecurityError')
      },
    })

    const swept = eraseBrowserValues(
      [
        browserValue({ store: 'session', key: 'a', label: 'First' }),
        browserValue({ store: 'local', key: 'b', label: 'Second' }),
      ],
      noCookieName,
    )

    expect(swept).toEqual(['Second'])
  })

  it('goes on to the next entry when one store refuses', () => {
    const scope = globalThis as { sessionStorage?: Storage }
    scope.sessionStorage = fakeStorage({ throws: true })

    const swept = eraseBrowserValues(
      [
        browserValue({ store: 'session', key: 'a', label: 'First' }),
        browserValue({ store: 'local', key: 'b', label: 'Second' }),
      ],
      noCookieName,
    )

    expect(swept).toEqual(['Second'])
  })
})
