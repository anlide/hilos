import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'

import Main from './Main.vue'

enableAutoUnmount(afterEach)

function normalizeText(text: string | null | undefined): string {
  return text?.replace(/\s+/g, ' ').trim() ?? ''
}

describe('Main', () => {
  it('introduces Hilos and lists the four pages before the author contacts', () => {
    const wrapper = mount(Main)

    expect(wrapper.findAll('h1')).toHaveLength(1)
    expect(normalizeText(wrapper.get('h1').element.textContent)).toBe('Hilos')
    expect(
      wrapper.findAll('header > p').map((paragraph) => {
        return normalizeText(paragraph.element.textContent)
      }),
    ).toEqual([
      'A real-time PHP framework, built by an AI software factory.',
      'Hilos keeps a PHP application running as a daemon: workers do its work, and agents look after the people, data and live pages it is made of. When something changes, every open screen that shows it is updated without a reload. In the browser, an SDK brings the same model to Vue, React and Angular.',
      'Since July 2026 Hilos has been built by an AI software factory: one person sets the goals and accepts the result; agents write, review and test the code. Software Factory is the only supported way to build with Hilos. Manual development and standalone AI coding workflows are unsupported.',
    ])

    const list = wrapper.get('header + ul')
    const contacts = wrapper.get(
      'section[aria-labelledby="home-contact-title"]',
    )
    expect(
      wrapper
        .findAll('ul')
        .filter((candidate) => !contacts.element.contains(candidate.element)),
    ).toHaveLength(1)
    expect(
      list.findAll(':scope > li').map((item) => {
        expect(item.findAll('a')).toHaveLength(1)
        const link = item.get('strong > a')
        return [
          normalizeText(link.element.textContent),
          link.attributes('href'),
          normalizeText(item.element.textContent),
        ]
      }),
    ).toEqual([
      [
        'The factory',
        '/factory',
        'The factory — How Hilos is built: one person, agents from four vendors, 40,000+ tests.',
      ],
      [
        'Demos',
        '/demos',
        'Demos — Applications built on Hilos. Open one in two windows.',
      ],
      ['Video', '/video', 'Video — Hilos in action.'],
      [
        'History',
        '/history',
        'History — From a module for an engine without a name, in 2009, to v2.',
      ],
    ])

    expect(normalizeText(contacts.get('h2').element.textContent)).toBe(
      'Contact the author',
    )
    expect(
      list.element.compareDocumentPosition(contacts.element) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBe(Node.DOCUMENT_POSITION_FOLLOWING)
  })
})
