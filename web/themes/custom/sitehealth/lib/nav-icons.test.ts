import { readFileSync } from 'node:fs'
import { expect, test } from 'vite-plus/test'
import { ICONS } from './nav-icons'

// The icon names the server sends: menu links of sitehealth_ui and the icons
// MenuBuilder::ICONS gives core's account links.
const links = readFileSync(
  new URL('../../../../modules/custom/sitehealth_ui/sitehealth_ui.links.menu.yml', import.meta.url),
  'utf8',
)
const menuIcons = [...links.matchAll(/^\s+icon:\s*(\S+)\s*$/gm)].map(match => match[1])
const accountIcons = [...readFileSync(
  new URL('../../../../modules/custom/sitehealth_ui/src/Navigation/MenuBuilder.php', import.meta.url),
  'utf8',
).matchAll(/=> '([a-z-]+)',$/gm)].map(match => match[1])

test('every icon name a menu sends has a component', () => {
  expect(menuIcons.length).toBeGreaterThanOrEqual(8)
  expect(accountIcons).toEqual(expect.arrayContaining(['user', 'log-out', 'wrench']))
  for (const name of [...menuIcons, ...accountIcons]) {
    expect(ICONS, name).toHaveProperty([name])
  }
})
