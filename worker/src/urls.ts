const WHITESPACE = /\s/

function forbidden(text: string): boolean {
  for (const character of text) {
    const code = character.codePointAt(0) ?? 0
    if (code <= 0x1F || code === 0x7F || WHITESPACE.test(character)) {
      return true
    }
  }
  return false
}

/** Normalises an absolute or relative URL; NULL for anything we must not request. */
export function normalizeUrl(reference: string, base?: string): string | null {
  let url: URL
  try {
    url = new URL(reference, base)
  }
  catch {
    return null
  }
  if ((url.protocol !== 'http:' && url.protocol !== 'https:') || url.username || url.password) {
    return null
  }
  url.hash = ''
  const result = url.toString()
  return result.length <= 2048 && !forbidden(result) ? result : null
}

/**
 * Same host means the same host name and port. The default port of each
 * scheme counts as no port, so http and https of one host compare equal;
 * an explicitly configured non-default port still distinguishes hosts.
 */
export function hostKey(url: URL): string {
  const defaultPort = url.protocol === 'https:' ? '443' : '80'
  const port = url.port === '' || url.port === defaultPort ? '' : `:${url.port}`
  const host = url.hostname.startsWith('[') ? url.hostname.slice(1, -1) : url.hostname
  return `${host.toLowerCase()}${port}`
}

export function shortError(error: unknown): string {
  const failure = error instanceof Error ? error : new Error(String(error))
  const cause = 'cause' in failure && failure.cause instanceof Error ? failure.cause : null
  const message = cause?.message ?? failure.message
  return message.replace(/\s+/g, ' ').trim().slice(0, 255)
}
