import { describe, expect, it } from 'vitest'

import { formatMoment } from '../src/format/moment.js'
import { hilosBuildBadge } from '../src/layout.js'

describe('hilosBuildBadge', () => {
  it('omits the badge when the server supplies no build', () => {
    expect(hilosBuildBadge(undefined)).toBeNull()
  })

  it('formats a build to the minute and keeps the full timestamp in the title', () => {
    const build = '2026-11-27T10:15:42.123Z'

    expect(hilosBuildBadge(build)).toEqual({
      text: formatMoment(build, { kind: 'dateTime', seconds: false }),
      title: 'build 2026-11-27T10:15:42.123Z',
    })
  })

  it('displays the development build label verbatim', () => {
    expect(hilosBuildBadge('dev')).toEqual({ text: 'dev', title: 'build dev' })
  })
})
