import { expect } from 'vitest'
import { type HilosLegalContext } from '../../../src/legal/legalAgreements.js'
import { openWirePage } from '../../wireContract/wireSocket.js'

export function withLegalPageAnswer(
  page: string,
  params: Record<string, string>,
  text: string,
  assertPage: (context: HilosLegalContext) => void,
): void {
  const opened = openWirePage(page, params)

  try {
    expect(opened.pages.pageLoading.get()).toBe(true)

    opened.deliver(text)

    expect(opened.pages.pageLoading.get()).toBe(false)
    expect(opened.scopes.page()?.key).toBe(page)
    assertPage(opened)
  } finally {
    opened.close()
  }
}
