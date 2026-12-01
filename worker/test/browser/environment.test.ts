import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { launchBrowser } from '../../src/browser.ts'
import { browserConfig, chromiumAvailable, resolver } from './helpers.ts'

/** The Chromium process this test process launched; Chromium chose its port. */
function browserLine(): string | undefined {
  const processes = execFileSync('ps', ['-eo', 'pid=,ppid=,args='], { encoding: 'utf8' })
  return processes.split('\n').find((entry) => {
    const ppid = entry.trim().split(/\s+/)[1]
    return Number(ppid) === process.pid && entry.includes('--remote-debugging-port=0')
  })
}

describe.skipIf(!chromiumAvailable)('browser environment', () => {
  it('does not pass SITEHEALTH variables to the Chromium process', async () => {
    const previous = process.env.SITEHEALTH_WORKER_TOKEN
    process.env.SITEHEALTH_WORKER_TOKEN = 'must-not-reach-browser'
    const session = await launchBrowser(browserConfig(), undefined, resolver)
    try {
      const line = browserLine()
      expect(line).toBeDefined()
      const pid = line!.trim().split(/\s+/)[0]
      const environ = readFileSync(`/proc/${pid}/environ`).toString().split('\0')
      expect(environ.some(entry => entry.startsWith('SITEHEALTH_'))).toBe(false)
      expect(environ).toContain('HOME=/tmp')
    }
    finally {
      await session.close()
      if (previous === undefined) {
        delete process.env.SITEHEALTH_WORKER_TOKEN
      }
      else {
        process.env.SITEHEALTH_WORKER_TOKEN = previous
      }
    }
  }, 30_000)

  it('reports the debugging port Chromium chose and keeps it on loopback', async () => {
    const session = await launchBrowser(browserConfig(), undefined, resolver)
    try {
      const response = await fetch(`http://127.0.0.1:${session.debugPort}/json/version`)
      expect(response.status).toBe(200)
      const body = await response.json() as { webSocketDebuggerUrl?: unknown }
      expect(typeof body.webSocketDebuggerUrl).toBe('string')

      const line = browserLine()
      expect(line).toBeDefined()
      expect(line).toContain('--remote-debugging-port=0')
    }
    finally {
      await session.close()
    }
  }, 30_000)
})
