import { existsSync, statSync } from 'node:fs'
import { dirname, extname } from 'node:path'
import type { Page } from '@playwright/test'
import { describe, expect, it, vi } from 'vitest'
import { cleanupFixtures } from '../cleanupFixtures.js'
import { selectOversizedPhoto } from '../profilePhoto.js'

const BYTES = 5 * 1024 * 1024 + 1

/** A page whose photo input hands the selected path to the given picker. */
function photoPage(select: (path: string) => void) {
  const setInputFiles = vi.fn(async (path: string) => select(path))
  const getByTestId = vi.fn(() => ({ setInputFiles }))
  return { page: { getByTestId } as unknown as Page, getByTestId }
}

describe('selectOversizedPhoto', () => {
  it('selects a PNG by its path with exactly the requested size', async () => {
    const selected: { path: string; bytes: number }[] = []
    const { page, getByTestId } = photoPage((path) => {
      selected.push({ path, bytes: statSync(path).size })
    })

    await cleanupFixtures({ page }, (cleanup) =>
      selectOversizedPhoto(page, cleanup, BYTES),
    )

    expect(getByTestId).toHaveBeenCalledExactlyOnceWith('profile-photo-input')
    expect(selected).toEqual([{ path: expect.any(String), bytes: BYTES }])
    expect(extname(selected[0].path)).toBe('.png')
  })

  it('removes the directory when the selection fails', async () => {
    const failure = new Error('The photo input was detached')
    let directory = ''
    const { page } = photoPage((path) => {
      directory = dirname(path)
      expect(existsSync(directory)).toBe(true)
      throw failure
    })

    await expect(
      cleanupFixtures({ page }, (cleanup) =>
        selectOversizedPhoto(page, cleanup, BYTES),
      ),
    ).rejects.toBe(failure)

    expect(directory).not.toBe('')
    expect(existsSync(directory)).toBe(false)
  })
})
