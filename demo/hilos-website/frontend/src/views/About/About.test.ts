import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'

import { AUTHOR_CONTACTS } from '../../contacts/authorContacts.js'
import About from './About.vue'

enableAutoUnmount(afterEach)

describe('About', () => {
  it('shows three project paragraphs with four links before the author contacts', () => {
    const wrapper = mount(About)
    const lead = wrapper.get('[data-id="hilos-page-head"] + p.lead').element
    const site = lead.nextElementSibling
    const navigation = site?.nextElementSibling
    const contacts = navigation?.nextElementSibling

    expect([
      site?.localName,
      navigation?.localName,
      contacts?.localName,
    ]).toEqual(['p', 'p', 'p'])
    expect(
      [lead, site, navigation].map((paragraph) =>
        paragraph?.textContent?.replace(/\s+/g, ' ').trim(),
      ),
    ).toEqual([
      'This is the official website of Hilos — a PHP framework for real-time, no-refresh web applications, where a daemon, its workers and agents hold the live state and the browser follows it over a WebSocket.',
      "The site is itself an application on Hilos, built from the same SDK as the framework's demos and by the same factory that builds the framework.",
      'On it: what Hilos is, how the factory works, the demos, a video and the history of the project since 2009.',
    ])
    expect(
      Array.from(navigation?.querySelectorAll('a') ?? [], (link) => [
        link.textContent?.replace(/\s+/g, ' ').trim(),
        link.getAttribute('href'),
      ]),
    ).toEqual([
      ['how the factory works', '/factory'],
      ['the demos', '/demos'],
      ['a video', '/video'],
      ['the history of the project', '/history'],
    ])

    expect(contacts?.textContent?.replace(/\s+/g, ' ')).toContain(
      'Hilos is made by',
    )
    const contactLinks =
      contacts?.nextElementSibling?.querySelectorAll('a[href]')
    expect(
      Array.from(contactLinks ?? [], (link) => link.getAttribute('href')),
    ).toEqual(AUTHOR_CONTACTS.map((contact) => contact.href))
  })
})
