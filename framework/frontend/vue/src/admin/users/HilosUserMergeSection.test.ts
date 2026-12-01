import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'

import {
  registerUserMergeSectionCases,
  type UserMergeSectionView,
} from '../../../../test-support/userMergeSectionCases.js'
import HilosUserMergeSection from './HilosUserMergeSection.vue'

/** Connect Vue props and the view event to the shared strip cases. */
async function mountSection(
  status: string | null,
): Promise<UserMergeSectionView> {
  const wrapper = mount(HilosUserMergeSection, { props: { status } })
  return {
    root: wrapper.element.parentNode!,
    viewRequests: () => wrapper.emitted('view')?.length ?? 0,
    async update(status) {
      await wrapper.setProps({ status })
    },
    async click() {
      await wrapper.get('button').trigger('click')
    },
    async unmount() {
      wrapper.unmount()
    },
  }
}

registerUserMergeSectionCases('Vue', { describe, expect, it }, mountSection)
