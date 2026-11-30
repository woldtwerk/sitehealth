import { describe, expect, it, vi } from 'vitest'
import { testConfig } from './helpers.ts'

const { fetchMock } = vi.hoisted(() => ({ fetchMock: vi.fn() }))

vi.mock('undici', () => ({
  Agent: class {},
  fetch: fetchMock,
}))

describe('per-host gate across schemes', () => {
  it('shares the politeness limit between http and https of one host', async () => {
    let active = 0
    let peak = 0
    fetchMock.mockImplementation(async () => {
      active++
      peak = Math.max(peak, active)
      await new Promise(resolve => setTimeout(resolve, 10))
      active--
      return new Response('<html>ok</html>', { status: 200, headers: { 'content-type': 'text/html' } })
    })
    const { SiteFetcher } = await import('../src/http.ts')
    const fetcher = new SiteFetcher(testConfig({ hostConcurrency: 1, hostDelayMs: 20 }))
    await Promise.all([
      fetcher.fetch('http://example.test/a'),
      fetcher.fetch('https://example.test/b'),
    ])
    expect(peak).toBe(1)
  })
})
