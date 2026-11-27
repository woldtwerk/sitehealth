import type { ComponentType, ReactNode } from 'react'
import type { Root } from 'react-dom/client'
/**
 * The Astro renderer client of React islands (their renderer-url).
 *
 * Mirrors ssr/renderers/react.mjs: named slots become props, the default slot
 * becomes children, both as <astro-slot> elements. An island with server
 * markup is hydrated, a client:only island is rendered; both unmount when
 * Astro removes the island (astro:unmount). Each island is a root of its own,
 * with the identifierPrefix of its "prefix" attribute.
 *
 * The .react.tsx suffix is what makes the "react" SourceCompiler build this
 * file in the same esbuild run as the React islands, so it shares their React
 * chunk: a separate copy would be a second React and break every hook.
 */
import { createElement, startTransition } from 'react'
import { createRoot, hydrateRoot } from 'react-dom/client'

type Slots = Record<string, string>

function StaticHtml({ value, name }: { value?: string, name?: string }): ReactNode {
  return value
    ? createElement('astro-slot', {
        name,
        suppressHydrationWarning: true,
        dangerouslySetInnerHTML: { __html: value },
      })
    : null
}

export default (element: HTMLElement) =>
  async (
    Component: ComponentType<Record<string, unknown>>,
    props: Record<string, unknown>,
    { default: children, ...slotted }: Slots,
    { client }: { client: string },
  ): Promise<void> => {
    const allProps: Record<string, unknown> = { ...props }
    for (const [name, value] of Object.entries(slotted)) {
      allProps[name] = createElement(StaticHtml, { value, name })
    }
    const island = createElement(
      Component,
      allProps,
      children != null ? createElement(StaticHtml, { value: children }) : undefined,
    )
    // The island's own useId() prefix, the one the server render used.
    const options = { identifierPrefix: element.getAttribute('prefix') ?? '' }
    let root: Root
    if (client === 'only') {
      root = createRoot(element, options)
      startTransition(() => root.render(island))
    }
    else {
      root = hydrateRoot(element, island, options)
    }
    element.addEventListener('astro:unmount', () => root.unmount(), { once: true })
  }
