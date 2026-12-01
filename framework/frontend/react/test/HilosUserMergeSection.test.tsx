import { afterEach, describe, expect, it } from 'vitest'
import { cleanup, fireEvent, render } from '@testing-library/react'

import {
  registerUserMergeSectionCases,
  type UserMergeSectionView,
} from '../../test-support/userMergeSectionCases.js'
import { HilosUserMergeSection } from '../src/admin/users/HilosUserMergeSection.js'

afterEach(cleanup)

/** Connect React props and the view button to the shared strip cases. */
async function mountSection(
  status: string | null,
): Promise<UserMergeSectionView> {
  let viewRequests = 0
  const view = render(
    <HilosUserMergeSection status={status} onView={() => viewRequests++} />,
  )
  return {
    root: view.container,
    viewRequests: () => viewRequests,
    async update(status) {
      view.rerender(
        <HilosUserMergeSection status={status} onView={() => viewRequests++} />,
      )
    },
    async click(button) {
      fireEvent.click(button)
    },
    async unmount() {
      view.unmount()
    },
  }
}

registerUserMergeSectionCases('React', { describe, expect, it }, mountSection)
