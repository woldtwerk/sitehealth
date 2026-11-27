import type { ComponentProps } from 'react'
import { useCallback, useRef, useState } from 'react'

/**
 * A link that htmx navigates (boost into #main). Links rendered by React
 * after htmx has processed the page (menu portals, re-rendered nodes) are not
 * known to htmx: it has no event delegation, so each one is processed when it
 * mounts. `boost={false}` marks a link that must reload the page.
 */
export function NavLink({
  boost = true,
  ref: forwardedRef,
  children,
  ...props
}: ComponentProps<'a'> & { boost?: boolean }) {
  // Radix's asChild passes its own ref in `ref`; keep it next to ours.
  const ref = useCallback(
    (element: HTMLAnchorElement | null) => {
      if (typeof forwardedRef === 'function') {
        forwardedRef(element)
      }
      else if (forwardedRef) {
        forwardedRef.current = element
      }
      if (element && boost) {
        window.htmx?.process(element)
      }
    },
    [boost, forwardedRef],
  )
  const htmx = boost
    ? { 'hx-boost': 'true', 'hx-target': '#main', 'hx-swap': 'innerHTML transition:true' }
    : { 'hx-boost': 'false' }
  return <a ref={ref} {...htmx} {...props}>{children}</a>
}

/**
 * State for a Radix dropdown whose items are NavLinks.
 *
 * htmx prevents the default of a boosted click, and Radix skips its own
 * select-and-close for a default-prevented click: the menu has to be
 * controlled and closed by the link. Radix would also return focus to the
 * trigger on close, right before the shell moves focus to the new page's
 * heading; that is suppressed after a navigation (never after Escape).
 *
 * Spread `menuProps` on the menu root, `contentProps` on its content and
 * `linkProps` on every NavLink in it.
 */
export function useNavigatingMenu(onOpen?: () => void) {
  const [open, setOpen] = useState(false)
  const navigatingRef = useRef(false)
  return {
    menuProps: {
      open,
      onOpenChange: (next: boolean) => {
        setOpen(next)
        if (next) {
          onOpen?.()
        }
      },
    },
    contentProps: {
      onCloseAutoFocus: (event: Event) => {
        if (navigatingRef.current) {
          event.preventDefault()
          navigatingRef.current = false
        }
      },
    },
    linkProps: {
      onClick: () => {
        navigatingRef.current = true
        setOpen(false)
      },
    },
  }
}
