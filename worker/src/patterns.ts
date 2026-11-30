/** Patterns are prefix matches on path plus query; * spans anything, ? is one character. */
export function matchesPattern(pattern: string, pathAndQuery: string): boolean {
  let source = ''
  for (const character of pattern) {
    if (character === '*') {
      source += '.*'
    }
    else if (character === '?') {
      source += '.'
    }
    else {
      source += character.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
    }
  }
  return new RegExp(`^${source}`).test(pathAndQuery)
}

/** Only trimmed lines starting with "/" are patterns (see Entity/Project.php). */
export function parsePatterns(lines: string[]): string[] {
  return lines.map(line => line.trim()).filter(line => line.startsWith('/'))
}
