import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { launchBrowser } from '../../src/browser.ts'
import { browserConfig, chromiumAvailable, resolver } from './helpers.ts'

describe.skipIf(!chromiumAvailable)('browser environment', () => {
  it('does not pass SITEHEALTH variables to the Chromium process', async () => {
    const previous = process.env.SITEHEALTH_WORKER_TOKEN
    process.env.SITEHEALTH_WORKER_TOKEN = 'must-not-reach-browser'
    const session = await launchBrowser(browserConfig(), undefined, resolver)
    try {
      const processes = execFileSync('ps', ['-eo', 'pid=,args='], { encoding: 'utf8' })
      const line = processes.split('\n').find(entry => entry.includes(`--remote-debugging-port=${session.debugPort}`))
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
})
