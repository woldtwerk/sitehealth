// Server half of the Astro renderer contract for React 19 islands, mirroring
// js/client.react.tsx: named slots become props, the default slot becomes
// children, both as <astro-slot> elements.
//
// React is not imported here: Canvas' import map would resolve "react" to
// Preact, and any other copy would be a second React whose hooks dispatcher
// the component never sees. The component's server build is bundled with
// React and re-exports renderToString and createElement of that very
// instance (build/transform.mjs).
//
// React 19 hoists <title>, <meta> and <link> out of the component: without an
// <html> shell renderToString prints them in front of the markup. The island
// renders inside a wrapper element that marks exactly where its markup
// starts and ends, even when that markup starts with a tag head.mjs could
// take for a head tag (a plain <style>). The wrapper has a single child, so
// useId() values stay those of the client, which renders without it.
import { splitHead } from '../../../../ssr/head.mjs'

const WRAPPER = 'sdc-react-root'
const OPEN = `<${WRAPPER}>`
const CLOSE = `</${WRAPPER}>`

export async function renderToStaticMarkup(
  mod,
  { export: name = 'default', props = {}, slots = {}, identifierPrefix = '' },
) {
  const Component = mod[name]
  const h = mod.__sdcReactCreateElement
  const renderToString = mod.__sdcReactRenderToString
  if (typeof h !== 'function' || typeof renderToString !== 'function') {
    throw new TypeError('The module was not built by the react SourceCompiler')
  }
  if (typeof Component !== 'function' && typeof Component?.$$typeof !== 'symbol') {
    throw new TypeError(`Export "${name}" is not a component`)
  }

  const StaticHtml = ({ value, name: slot }) =>
    value
      ? h('astro-slot', {
          name: slot,
          suppressHydrationWarning: true,
          dangerouslySetInnerHTML: { __html: value },
        })
      : null
  const { default: children = slots.children, ...named } = slots
  const allProps = { ...props }
  for (const [slot, value] of Object.entries(named)) {
    if (slot !== 'children')
      allProps[slot] = h(StaticHtml, { value, name: slot })
  }
  const island = h(
    Component,
    allProps,
    children != null ? h(StaticHtml, { value: children }) : undefined,
  )

  // A fixed placeholder that ReactRenderer::alterSsrResult() replaces with the
  // island's "prefix" attribute, which the client passes too: islands are
  // separate roots and would share useId() values.
  const output = renderToString(h(WRAPPER, null, island), { identifierPrefix })
  const start = output.indexOf(OPEN)
  return {
    html: output.slice(start + OPEN.length, output.length - CLOSE.length),
    head: splitHead(output.slice(0, start)).head,
  }
}
