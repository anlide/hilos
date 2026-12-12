import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'

import VideoPlayer from './VideoPlayer.vue'

enableAutoUnmount(afterEach)

describe('VideoPlayer', () => {
  it('offers the named video with native playback controls and a file fallback', () => {
    const wrapper = mount(VideoPlayer)
    const video = wrapper.get('video')

    expect(video.attributes('aria-label')).toBe('Hilos in action')
    expect(video.attributes('src')).toBe('/media/hilos.mp4')
    expect(video.element.controls).toBe(true)
    expect(video.attributes('preload')).toBe('metadata')
    expect(video.element.hasAttribute('playsinline')).toBe(true)
    expect(video.get('a').attributes('href')).toBe('/media/hilos.mp4')
  })

  it('replaces a video that cannot be played with a link to the demos', async () => {
    const wrapper = mount(VideoPlayer)

    await wrapper.get('video').trigger('error')

    expect(wrapper.find('video').exists()).toBe(false)
    expect(wrapper.get('a').attributes('href')).toBe('/demos')
  })
})
