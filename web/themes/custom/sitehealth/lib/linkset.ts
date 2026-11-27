/**
 * Parses the core menu linkset (RFC 9264 JSON, /system/menu/{menu}/linkset)
 * into a tree.
 *
 * Every item is a flat link target with the Drupal attributes
 * `hierarchy` (the position as a list of indexes, e.g. ["0","4","1"]: the
 * second-level item "4" below the root "0") and `machine-name`. Drupal's
 * documentation names them `drupal-menu-hierarchy` and
 * `drupal-menu-machine-name`; core's endpoint currently serves the short
 * names, so both are read.
 */

export interface MenuItem {
  title: string
  href: string
  /** Machine name of the menu the item belongs to. */
  menu?: string
  children: MenuItem[]
}

type RawItem = Record<string, unknown>

/** The first string of an RFC 9264 attribute value (a list of strings or one string). */
function attribute(item: RawItem, ...names: string[]): string | undefined {
  for (const name of names) {
    const value = item[name]
    if (Array.isArray(value) && typeof value[0] === 'string') {
      return value[0]
    }
    if (typeof value === 'string') {
      return value
    }
  }
  return undefined
}

/** The hierarchy as numbers, or null when the item has none. */
function hierarchy(item: RawItem): number[] | null {
  const value = item.hierarchy ?? item['drupal-menu-hierarchy']
  const parts = Array.isArray(value) ? value : typeof value === 'string' ? value.split('.') : null
  if (!parts || parts.length === 0) {
    return null
  }
  const numbers = parts.map(part => Number.parseInt(String(part), 10))
  return numbers.every(n => Number.isInteger(n) && n >= 0) ? numbers : null
}

function compare(a: number[], b: number[]): number {
  for (let i = 0; i < Math.min(a.length, b.length); i++) {
    if (a[i] !== b[i]) {
      return (a[i] ?? 0) - (b[i] ?? 0)
    }
  }
  return a.length - b.length
}

/** Whether a link may be rendered: a same-site path, never a script URL. */
function isLocalPath(href: unknown): href is string {
  return typeof href === 'string' && href.startsWith('/') && !href.startsWith('//')
}

/**
 * Builds the menu tree.
 *
 * The result is the list of top-level links. Drupal's admin menu has the
 * single root "Administration" (`/admin`); its children are what a menu bar
 * shows, so a lone root is unwrapped. Items without a valid hierarchy, with
 * an unsafe href or without a title are dropped. An item whose parent is
 * missing (the endpoint is access-filtered) is dropped too: a child below a
 * hidden parent has no place in the menu.
 */
export function parseLinkset(data: unknown): MenuItem[] {
  const linkset = (data as { linkset?: unknown } | null)?.linkset
  const items: { path: number[], item: MenuItem }[] = []
  if (Array.isArray(linkset)) {
    for (const anchor of linkset) {
      const list = (anchor as { item?: unknown } | null)?.item
      if (!Array.isArray(list)) {
        continue
      }
      for (const raw of list as RawItem[]) {
        const path = raw && typeof raw === 'object' ? hierarchy(raw) : null
        const title = typeof raw?.title === 'string' ? raw.title.trim() : ''
        if (!path || !title || !isLocalPath(raw.href)) {
          continue
        }
        items.push({
          path,
          item: {
            title,
            href: raw.href,
            menu: attribute(raw, 'machine-name', 'drupal-menu-machine-name'),
            children: [],
          },
        })
      }
    }
  }
  items.sort((a, b) => compare(a.path, b.path))

  const byPath = new Map<string, MenuItem>()
  const roots: MenuItem[] = []
  for (const { path, item } of items) {
    byPath.set(path.join('.'), item)
    if (path.length === 1) {
      roots.push(item)
    }
    else {
      byPath.get(path.slice(0, -1).join('.'))?.children.push(item)
    }
  }
  const [root] = roots
  return roots.length === 1 && root && root.children.length > 0 ? root.children : roots
}
