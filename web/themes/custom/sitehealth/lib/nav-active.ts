/**
 * Pure helpers of the app-sidebar island: the project token in menu hrefs and
 * which item the current path belongs to.
 */

// Placeholder for the project slug in hrefs, see SidebarNavigation::TOKEN.
export const PROJECT_TOKEN = '__project__'

export function withProject(template: string, slug: string): string {
  return template.replace(PROJECT_TOKEN, encodeURIComponent(slug))
}

/**
 * The item whose page is open: its href, a path below it (prefix items such as
 * Pages, which also covers the page detail), or an alias.
 */
export function isActive(
  item: { href: string, aliases?: string[], prefix?: boolean },
  pathname: string,
  slug: string,
): boolean {
  const href = withProject(item.href, slug)
  return pathname === href
    || (item.prefix === true && pathname.startsWith(`${href}/`))
    || (item.aliases ?? []).some(alias => pathname === withProject(alias, slug))
}
