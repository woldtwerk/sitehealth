import type { MenuItem } from '../../lib/linkset'
import { MenuIcon } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { parseLinkset } from '../../lib/linkset'
import { NavLink, useNavigatingMenu } from '../../lib/nav-link'
import { cn } from '../../lib/utils'
import { Button } from '../../ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
  DropdownMenuTrigger,
} from '../../ui/dropdown-menu'
import {
  NavigationMenu,
  NavigationMenuContent,
  NavigationMenuItem,
  NavigationMenuLink,
  NavigationMenuList,
  NavigationMenuTrigger,
  navigationMenuTriggerStyle,
} from '../../ui/navigation-menu'

interface Props {
  linkset?: string
  linksetUrl: string
  labels: { menu: string, administration: string }
}

function parse(text: string | null): MenuItem[] | null {
  if (text === null) {
    return null
  }
  try {
    return parseLinkset(JSON.parse(text))
  }
  catch {
    return []
  }
}

/**
 * The linkset text, SWR-like: the server-fetched body is the first value (so
 * the server render and the hydration render agree: no layout shift), then the
 * browser asks the endpoint once and replaces it if the body differs. A failed
 * request keeps what there is. The menu is access-filtered per user; the
 * request carries the session cookie and is never cached by the browser
 * (Cache-Control: private, no-cache).
 */
function useLinkset(initial: string | null, url: string): string | null {
  const [text, setText] = useState(initial)
  useEffect(() => {
    const controller = new AbortController()
    fetch(url, {
      headers: { Accept: 'application/linkset+json' },
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(response => (response.ok ? response.text() : null))
      .then((body) => {
        if (body !== null) {
          setText(body)
        }
      })
      .catch(() => {})
    return () => controller.abort()
  }, [url])
  return text
}

/**
 * Desktop dropdown content. Level 2 is a list; where level 3 exists (the
 * Configuration branch) level 2 items become headings of grouped lists in a
 * multi-column grid. Deeper levels are not shown: the dropdown stays a scan
 * target, the deep pages are reached through the group's own page.
 */
function MenuContent({ item }: { item: MenuItem }) {
  const grouped = item.children.some(child => child.children.length > 0)
  return (
    <ul
      className={cn(
        'grid max-h-[calc(100svh-6rem)] gap-1 overflow-y-auto p-1',
        grouped ? 'w-72 gap-y-3 xl:w-[40rem] xl:grid-cols-3 xl:gap-x-4' : 'w-60',
      )}
    >
      {!grouped && (
        <li>
          <NavigationMenuLink asChild>
            <NavLink href={item.href} className="font-medium">
              {item.title}
            </NavLink>
          </NavigationMenuLink>
        </li>
      )}
      {item.children.map(child => (
        <li key={child.href + child.title}>
          <NavigationMenuLink asChild>
            <NavLink href={child.href} className="font-medium">
              {child.title}
            </NavLink>
          </NavigationMenuLink>
          {child.children.length > 0 && (
            <ul className="mt-0.5 grid gap-0.5">
              {child.children.map(leaf => (
                <li key={leaf.href + leaf.title}>
                  <NavigationMenuLink asChild>
                    <NavLink href={leaf.href} className="py-1 text-muted-foreground">
                      {leaf.title}
                    </NavLink>
                  </NavigationMenuLink>
                </li>
              ))}
            </ul>
          )}
        </li>
      ))}
    </ul>
  )
}

/**
 * Radix opens on hover by default, with timers that make a menu in a header
 * flaky (it closes while the pointer travels, reopens on a stray move). The
 * menu is click-only: the hover handlers are cancelled (Radix skips its own
 * handler when the event is default-prevented).
 */
const clickOnly = (event: { preventDefault: () => void }) => event.preventDefault()

function DesktopMenu({ items, label }: { items: MenuItem[], label: string }) {
  return (
    // viewport={false}: each content is positioned under its own trigger (the
    // shared viewport centers under the whole list).
    <NavigationMenu aria-label={label} viewport={false} className="max-md:hidden">
      <NavigationMenuList>
        {items.map(item => (
          <NavigationMenuItem key={item.href + item.title}>
            {item.children.length > 0
              ? (
                  <>
                    <NavigationMenuTrigger onPointerMove={clickOnly} onPointerLeave={clickOnly}>
                      {item.title}
                    </NavigationMenuTrigger>
                    <NavigationMenuContent onPointerEnter={clickOnly} onPointerLeave={clickOnly}>
                      <MenuContent item={item} />
                    </NavigationMenuContent>
                  </>
                )
              : (
                  <NavigationMenuLink asChild className={navigationMenuTriggerStyle()}>
                    <NavLink href={item.href}>{item.title}</NavLink>
                  </NavigationMenuLink>
                )}
          </NavigationMenuItem>
        ))}
      </NavigationMenuList>
    </NavigationMenu>
  )
}

/** Below md: one button, a submenu per top-level item. */
function MobileMenu({ items, label }: { items: MenuItem[], label: string }) {
  const { menuProps, contentProps, linkProps } = useNavigatingMenu()
  return (
    <DropdownMenu {...menuProps}>
      <DropdownMenuTrigger asChild>
        <Button variant="outline" size="sm" className="md:hidden">
          <MenuIcon />
          {label}
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="max-h-[calc(100svh-5rem)] overflow-y-auto" {...contentProps}>
        {items.map(item =>
          item.children.length > 0
            ? (
                <DropdownMenuSub key={item.href + item.title}>
                  <DropdownMenuSubTrigger>{item.title}</DropdownMenuSubTrigger>
                  <DropdownMenuSubContent className="max-h-[calc(100svh-5rem)] overflow-y-auto">
                    <DropdownMenuItem asChild>
                      <NavLink {...linkProps} href={item.href} className="font-medium">
                        {item.title}
                      </NavLink>
                    </DropdownMenuItem>
                    {item.children.map(child => (
                      <div key={child.href + child.title}>
                        <DropdownMenuItem asChild>
                          <NavLink {...linkProps} href={child.href}>{child.title}</NavLink>
                        </DropdownMenuItem>
                        {child.children.map(leaf => (
                          <DropdownMenuItem key={leaf.href + leaf.title} asChild>
                            <NavLink {...linkProps} href={leaf.href} className="pl-5 text-muted-foreground">
                              {leaf.title}
                            </NavLink>
                          </DropdownMenuItem>
                        ))}
                      </div>
                    ))}
                  </DropdownMenuSubContent>
                </DropdownMenuSub>
              )
            : (
                <DropdownMenuItem key={item.href + item.title} asChild>
                  <NavLink {...linkProps} href={item.href}>{item.title}</NavLink>
                </DropdownMenuItem>
              ),
        )}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

export default function AdminMenu({ linkset, linksetUrl, labels }: Props) {
  const text = useLinkset(linkset || null, linksetUrl)
  const items = useMemo(() => parse(text), [text])

  if (items === null) {
    // Nothing fetched yet (the server fetch failed): a fixed-size placeholder,
    // so the header does not jump when the menu arrives.
    return <div aria-hidden="true" className="h-9 w-72 animate-pulse rounded-md bg-muted max-md:w-32" />
  }
  if (items.length === 0) {
    return null
  }
  return (
    <div className="flex h-9 items-center">
      <DesktopMenu items={items} label={labels.menu} />
      <MobileMenu items={items} label={labels.administration} />
    </div>
  )
}
