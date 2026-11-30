import { describe, expect, it } from 'vitest'
import { SiteFetcher } from '../src/http.ts'
import { startFixture, testConfig } from './helpers.ts'

describe('per-host politeness', () => {
  it('limits requests in flight and spaces their starts', async () => {
    const starts: number[] = []
    let active = 0
    let peak = 0
    const fixture = await startFixture((_request, response) => {
      starts.push(Date.now())
      active++
      peak = Math.max(peak, active)
      setTimeout(() => {
        active--
        response.writeHead(200, { 'content-type': 'text/plain' })
        response.end('ok')
      }, 30)
    })
    try {
      const fetcher = new SiteFetcher(testConfig({ hostConcurrency: 2, hostDelayMs: 80 }))
      await Promise.all(Array.from({ length: 5 }, (_, index) =>
        fetcher.fetch(`${fixture.origin}/${index}`, { discardBody: true })))
      expect(peak).toBeLessThanOrEqual(2)
      expect(starts).toHaveLength(5)
      for (let index = 1; index < starts.length; index++) {
        // The first two start together; every later start waits for the delay.
        if (index >= 2) {
          expect(starts[index] - starts[index - 1]).toBeGreaterThanOrEqual(60)
        }
      }
    }
    finally {
      await fixture.close()
    }
  })
})
