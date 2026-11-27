import { expect, test } from 'vite-plus/test'
import { parseLinkset } from './linkset'

function link(href: string, title: string, hierarchy: string[], extra = {}) {
  return {
    href,
    title,
    hierarchy,
    'machine-name': ['admin'],
    ...extra,
  }
}

test('builds the tree from the hierarchy and unwraps the lone root', () => {
  const tree = parseLinkset({
    linkset: [
      {
        anchor: '/system/menu/admin/linkset',
        // Deliberately unordered, and "10" sorts after "2" only numerically.
        item: [
          link('/admin/config/system', 'System', ['0', '4', '1']),
          link('/admin/config', 'Configuration', ['0', '4']),
          link('/admin/people', 'People', ['0', '10']),
          link('/admin/content', 'Content', ['0', '0']),
          link('/admin', 'Administration', ['0']),
          link('/admin/config/system/cron', 'Cron', ['0', '4', '1', '0']),
          link('/admin/structure', 'Structure', ['0', '2']),
        ],
      },
    ],
  })
  expect(tree.map(item => item.title)).toEqual(['Content', 'Structure', 'Configuration', 'People'])
  const config = tree[2]!
  expect(config.menu).toBe('admin')
  expect(config.children[0]!.title).toBe('System')
  expect(config.children[0]!.children[0]).toMatchObject({ title: 'Cron', href: '/admin/config/system/cron' })
})

test('reads the drupal-menu-* attribute names', () => {
  const tree = parseLinkset({
    linkset: [
      {
        item: [
          { 'href': '/a', 'title': 'A', 'drupal-menu-hierarchy': ['0'], 'drupal-menu-machine-name': ['main'] },
          { 'href': '/a/b', 'title': 'B', 'drupal-menu-hierarchy': ['0', '0'] },
        ],
      },
    ],
  })
  expect(tree).toEqual([{ title: 'B', href: '/a/b', menu: undefined, children: [] }])
})

test('an access-filtered endpoint (no items) gives an empty menu', () => {
  expect(parseLinkset({ linkset: [{ anchor: '/system/menu/admin/linkset' }] })).toEqual([])
  expect(parseLinkset(null)).toEqual([])
  expect(parseLinkset('nope')).toEqual([])
  expect(parseLinkset({ linkset: 5 })).toEqual([])
})

test('drops unsafe, untitled, malformed items and orphans', () => {
  const tree = parseLinkset({
    linkset: [
      {
        item: [
          link('/admin', 'Administration', ['0']),
          link('javascript:alert(1)', 'Evil', ['0', '0']),
          link('//evil.example/x', 'Protocol relative', ['0', '1']),
          link('/admin/x', '  ', ['0', '2']),
          link('/admin/y', 'No hierarchy', []),
          link('/admin/z', 'Orphan', ['0', '7', '0']),
          link('/admin/ok', 'Fine', ['0', '3']),
        ],
      },
    ],
  })
  expect(tree.map(item => item.title)).toEqual(['Fine'])
})
