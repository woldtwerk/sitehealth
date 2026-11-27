import { useSyncExternalStore } from 'react'

// Read by the inline script in templates/layout/html.html.twig.
export const COLOR_MODE_KEY = 'sitehealth-color-mode'

/**
 * Whether <html> currently has the "dark" class.
 */
export function isDark(): boolean {
  return document.documentElement.classList.contains('dark')
}

/**
 * Switches the "dark" class on <html> and remembers the choice in
 * localStorage. Returns the new state.
 */
export function toggleColorMode(): boolean {
  const next = !isDark()
  document.documentElement.classList.toggle('dark', next)
  try {
    localStorage.setItem(COLOR_MODE_KEY, next ? 'dark' : 'light')
  }
  catch {
    // Storage blocked: the choice lasts for this page only.
  }
  return next
}

function subscribeColorMode(notify: () => void): () => void {
  const observer = new MutationObserver(notify)
  observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] })
  return () => observer.disconnect()
}

/**
 * Whether the page is in dark mode, kept in sync with the "dark" class on
 * <html>. `undefined` on the server and during hydration (the server cannot
 * know the mode), the real value right after.
 */
export function useIsDark(): boolean | undefined {
  return useSyncExternalStore(subscribeColorMode, isDark, () => undefined)
}
