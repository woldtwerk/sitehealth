import { expect, test } from 'vite-plus/test'
import { headFromObjects, splitHead } from './head.mjs'

test('reads Svelte head strings, React hoistables and head objects', () => {
  // Svelte's `head`: tags and its hydration comments.
  expect(
    splitHead(
      '<!--1x2y3z--><title>Fish &amp; Chips</title><meta name="description" content="A &quot;dish&quot;"><!---->',
    ).head,
  ).toEqual([
    { tag: '#comment', attributes: {}, content: '1x2y3z' },
    { tag: 'title', attributes: {}, content: 'Fish & Chips' },
    { tag: 'meta', attributes: { name: 'description', content: 'A "dish"' }, content: '' },
    { tag: '#comment', attributes: {}, content: '' },
  ])

  // React 19: hoisted tags in front of the component's markup, which stays.
  expect(
    splitHead(
      '<title>Counter</title><link rel="canonical" href="/counter"/><div><title>svg</title></div>',
    ),
  ).toEqual({
    head: [
      { tag: 'title', attributes: {}, content: 'Counter' },
      { tag: 'link', attributes: { rel: 'canonical', href: '/counter' }, content: '' },
    ],
    html: '<div><title>svg</title></div>',
  })

  // unhead (props + textContent) and @solidjs/meta (props.children).
  expect(
    headFromObjects([
      { tag: 'meta', props: { property: 'og:title', content: 'Hi', key: 'og' } },
      { tag: 'title', props: { children: 'Solid' } },
      { tag: 'script', props: { type: 'application/ld+json' }, innerHTML: '{}' },
    ]),
  ).toEqual([
    { tag: 'meta', attributes: { property: 'og:title', content: 'Hi' }, content: '' },
    { tag: 'title', attributes: {}, content: 'Solid' },
    { tag: 'script', attributes: { type: 'application/ld+json' }, content: '{}' },
  ])
})
