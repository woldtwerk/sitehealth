// Normalizes the head output of framework renderers to the shape a render
// result carries in "head": a list of { tag, attributes, content }, with
// comments as { tag: "#comment", content }.
//
// Renderer modules (ssr/renderers/*.mjs) call these and return
// { html, head }. Drupal filters the list (HeadTags.php) and is the security
// boundary; this module only reshapes. No dependencies: it runs in the
// sidecar's workers next to component code.

const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: '\'', nbsp: '\u00A0' }

/** Decodes HTML character references; Drupal escapes the values again. */
function decode(text) {
  return text.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (match, ref) => {
    if (ref[0] === '#') {
      const code
        = ref[1] === 'x' || ref[1] === 'X' ? Number.parseInt(ref.slice(2), 16) : Number.parseInt(ref.slice(1), 10)
      return code > 0 && code <= 0x10FFFF ? String.fromCodePoint(code) : match
    }
    return ENTITIES[ref.toLowerCase()] ?? match
  })
}

/** Parses the attribute string of a start tag. */
function parseAttributes(source) {
  const attributes = {}
  for (const [, name, dq, sq, bare] of source.matchAll(
    /([^\s"'=<>/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g,
  )) {
    attributes[name.toLowerCase()] = decode(dq ?? sq ?? bare ?? '')
  }
  return attributes
}

// One token of a flat tag list: a comment, an element with text content
// (title, script, style, noscript) or any other start tag (void or
// self-closed), or whitespace.
const TOKEN
  = /\s+|<!--([\s\S]*?)-->|<(title|script|style|noscript)\b([^>]*)>([\s\S]*?)<\/\2\s*>|<([a-z][a-z0-9-]*)\b((?:"[^"]*"|'[^']*'|[^'">])*?)\/?>/iy

/**
 * Reads head tags from the start of an HTML string.
 *
 * @param {string} html A flat list of head tags (Svelte's `head`), or markup
 *   that starts with them (React 19's hoisted <title>, <meta> and <link> in
 *   front of a component's markup).
 * @returns {{ head: Array<{tag: string, attributes: Record<string, string>, content: string}>, html: string }}
 *   The tags, and the HTML after the last one.
 */
export function splitHead(html) {
  const head = []
  let end = 0
  TOKEN.lastIndex = 0
  for (let match = TOKEN.exec(html); match !== null; match = TOKEN.exec(html)) {
    const [, comment, textTag, textAttributes, text, tag, attributes] = match
    if (comment !== undefined) {
      head.push({ tag: '#comment', attributes: {}, content: comment })
    }
    else if (textTag !== undefined) {
      const name = textTag.toLowerCase()
      head.push({
        tag: name,
        attributes: parseAttributes(textAttributes),
        content: name === 'title' ? decode(text) : text,
      })
    }
    else if (tag !== undefined) {
      // Only void head elements; anything else is the component's markup.
      const name = tag.toLowerCase()
      if (name !== 'meta' && name !== 'link' && name !== 'base') {
        break
      }
      head.push({ tag: name, attributes: parseAttributes(attributes), content: '' })
    }
    end = TOKEN.lastIndex
  }
  return { head, html: html.slice(end) }
}

/**
 * Maps head tag objects of unhead (Vue's useHead) or @solidjs/meta.
 *
 * @param {Array<{tag: string, props?: Record<string, unknown>, attributes?: Record<string, unknown>, textContent?: unknown, innerHTML?: unknown, children?: unknown, content?: unknown}>} tags
 * @returns {Array<{tag: string, attributes: Record<string, string>, content: string}>} The normalized head tags.
 */
export function headFromObjects(tags) {
  return (tags ?? []).flatMap((item) => {
    if (typeof item?.tag !== 'string') {
      return []
    }
    const props = item.attributes ?? item.props ?? {}
    const attributes = {}
    for (const [name, value] of Object.entries(props)) {
      if (['children', 'innerHTML', 'textContent', 'key'].includes(name)) {
        continue
      }
      if (typeof value === 'string' || typeof value === 'number') {
        attributes[name.toLowerCase()] = String(value)
      }
      else if (value === true) {
        attributes[name.toLowerCase()] = ''
      }
    }
    const content = [
      item.textContent,
      item.innerHTML,
      item.content,
      item.children,
      props.children,
    ].find(value => typeof value === 'string')
    return [{ tag: item.tag.toLowerCase(), attributes, content: content ?? '' }]
  })
}
