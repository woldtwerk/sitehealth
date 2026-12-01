import { expect, test } from 'vite-plus/test'
import { isActive, withProject } from './nav-active'

const pages = { href: '/projects/__project__/pages' }
const belowPages = { ...pages, prefix: true }

test('the exact href is active, another section is not', () => {
  expect(isActive(pages, '/projects/demo/pages', 'demo')).toBe(true)
  expect(isActive(pages, '/projects/demo/dashboard', 'demo')).toBe(false)
})

test('a prefix item also matches the pages below', () => {
  expect(isActive(belowPages, '/projects/demo/pages', 'demo')).toBe(true)
  expect(isActive(belowPages, '/projects/demo/pages/12', 'demo')).toBe(true)
  // Not a path below /pages but a sibling of it.
  expect(isActive(belowPages, '/projects/demo/pages-extra', 'demo')).toBe(false)
  expect(isActive(belowPages, '/projects/other/pages/12', 'demo')).toBe(false)
})

test('without prefix a path below the href is not active', () => {
  expect(isActive(pages, '/projects/demo/pages/12', 'demo')).toBe(false)
})

test('aliases match exactly only', () => {
  const item = { href: '/projects/__project__/dashboard', aliases: ['/projects/__project__/pages'] }
  expect(isActive(item, '/projects/demo/pages', 'demo')).toBe(true)
  expect(isActive(item, '/projects/demo/pages/12', 'demo')).toBe(false)
})

test('withProject fills the token and encodes the slug', () => {
  expect(withProject('/projects/__project__/pages', 'a b')).toBe('/projects/a%20b/pages')
  expect(withProject('/projects/__project__/pages', 'demo')).toBe('/projects/demo/pages')
})
