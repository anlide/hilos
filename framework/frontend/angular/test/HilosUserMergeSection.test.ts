import { TestBed, type ComponentFixture } from '@angular/core/testing'
import { afterEach, describe, expect, it } from 'vitest'

import {
  registerUserMergeSectionCases,
  type UserMergeSectionView,
} from '../../test-support/userMergeSectionCases.js'
import { HilosUserMergeSection } from '../src/admin/users/HilosUserMergeSection.js'

const mounted: ComponentFixture<HilosUserMergeSection>[] = []

afterEach(() => {
  for (const fixture of mounted) {
    fixture.destroy()
  }
  mounted.length = 0
  document.body.innerHTML = ''
})

/** Connect Angular input, output and fixture lifecycle to the shared cases. */
async function mountSection(
  status: string | null,
): Promise<UserMergeSectionView> {
  TestBed.resetTestingModule()
  const fixture = TestBed.createComponent(HilosUserMergeSection)
  fixture.componentRef.setInput('status', status)
  let viewRequests = 0
  fixture.componentInstance.view.subscribe(() => viewRequests++)
  fixture.detectChanges()
  mounted.push(fixture)

  return {
    root: fixture.nativeElement,
    viewRequests: () => viewRequests,
    async update(nextStatus) {
      fixture.componentRef.setInput('status', nextStatus)
      fixture.detectChanges()
    },
    async click(button) {
      button.click()
      fixture.detectChanges()
    },
    async unmount() {
      fixture.destroy()
      mounted.splice(mounted.indexOf(fixture), 1)
    },
  }
}

registerUserMergeSectionCases('Angular', { describe, expect, it }, mountSection)
