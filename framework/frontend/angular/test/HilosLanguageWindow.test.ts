// Angular mounting and lifecycle for the shared LanguageWindow scenarios.
import { TestBed } from '@angular/core/testing'
import { describe, expect, it, vi } from 'vitest'

import { registerLanguageWindowCases } from '../../test-support/languageWindowCases.js'
import {
  withLanguageWindowState,
  type WithLanguageWindow,
} from '../../test-support/languageWindowFixtures.js'
import { HilosLanguageWindow } from '../src/HilosLanguageWindow.js'

const withLanguageWindow: WithLanguageWindow = async (input, steps) => {
  await withLanguageWindowState(input, async (server) => {
    let fixture = TestBed.createComponent(HilosLanguageWindow)
    const unmount = (): void => {
      const root = fixture.nativeElement as HTMLElement
      try {
        fixture.destroy()
      } finally {
        root.remove()
      }
    }

    try {
      fixture.detectChanges()
      await steps({
        get root() {
          return fixture.nativeElement as HTMLElement
        },
        server,
        async update(change) {
          change()
          fixture.detectChanges()
        },
        async settle() {
          await vi.advanceTimersByTimeAsync(0)
          fixture.detectChanges()
        },
        async advance(milliseconds) {
          await vi.advanceTimersByTimeAsync(milliseconds)
          fixture.detectChanges()
        },
        async remount() {
          unmount()
          fixture = TestBed.createComponent(HilosLanguageWindow)
          fixture.detectChanges()
        },
      })
    } finally {
      try {
        unmount()
      } finally {
        TestBed.resetTestingModule()
      }
    }
  })
}

registerLanguageWindowCases(
  'Angular',
  { describe, it, expect },
  withLanguageWindow,
)
