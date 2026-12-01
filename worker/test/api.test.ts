import { afterEach, describe, expect, it, vi } from 'vitest'
import { WorkerApi } from '../src/api.ts'

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('workerApi timeouts', () => {
  it('aborts a hung heartbeat instead of waiting forever', async () => {
    vi.stubGlobal('fetch', vi.fn((_url: URL, init: RequestInit) => new Promise((_resolve, reject) => {
      init.signal?.addEventListener('abort', () => reject(init.signal?.reason ?? new Error('aborted')))
    })))
    const api = new WorkerApi('http://api', 'secret', { shortTimeoutMs: 40, resultTimeoutMs: 200 })
    await expect(api.heartbeat(1, 'a'.repeat(64))).rejects.toThrow(/timeout|abort/i)
  })

  it('aborts a hung claim instead of waiting forever', async () => {
    vi.stubGlobal('fetch', vi.fn((_url: URL, init: RequestInit) => new Promise((_resolve, reject) => {
      init.signal?.addEventListener('abort', () => reject(init.signal?.reason ?? new Error('aborted')))
    })))
    const api = new WorkerApi('http://api', 'secret', { shortTimeoutMs: 40, resultTimeoutMs: 200 })
    await expect(api.claim()).rejects.toThrow(/timeout|abort/i)
  })

  it('gives posting the result a longer timeout', async () => {
    vi.stubGlobal('fetch', vi.fn((_url: URL, init: RequestInit) => new Promise((resolve, reject) => {
      const timer = setTimeout(() => resolve(new Response(null, { status: 204 })), 60)
      init.signal?.addEventListener('abort', () => {
        clearTimeout(timer)
        reject(init.signal?.reason ?? new Error('aborted'))
      })
    })))
    const api = new WorkerApi('http://api', 'secret', { shortTimeoutMs: 20, resultTimeoutMs: 200 })
    expect(await api.postResult(1, { leaseToken: 'x' })).toEqual({ status: 'stored', error: null })
    await expect(api.heartbeat(1, 'x')).rejects.toThrow(/timeout|abort/i)
  })
})

describe('rejected results', () => {
  it('logs the status and error text but never the token', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    vi.stubGlobal('fetch', vi.fn(async () => new Response(
      JSON.stringify({ error: `Invalid content for secret-token ${'x'.repeat(300)}` }),
      { status: 422, headers: { 'content-type': 'application/json' } },
    )))
    const api = new WorkerApi('http://api', 'secret-token', { shortTimeoutMs: 40, resultTimeoutMs: 200 })
    const outcome = await api.postResult(1, { leaseToken: 'secret-token' })
    expect(outcome.status).toBe('rejected')
    expect(outcome.error).toMatch(/^Drupal rejected the result \(422\): Invalid content for \[redacted\]/)
    expect(outcome.error?.length).toBeLessThanOrEqual(255)
    expect(outcome.error).not.toContain('secret-token')
    const logged = warn.mock.calls.map(call => call.join(' ')).join(' ')
    expect(logged).toContain('422')
    expect(logged).toContain('Invalid content')
    expect(logged).not.toContain('secret-token')
    expect(logged.length).toBeLessThan(400)
  })

  it('keeps a generic failure when the server keeps answering 5xx', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('busy', { status: 503 })))
    const api = new WorkerApi('http://api', 'secret', { shortTimeoutMs: 40, resultTimeoutMs: 200 })
    expect(await api.postResult(1, { leaseToken: 'x' })).toEqual({ status: 'rejected', error: null })
  })

  it('keeps a generic failure when the network never answers', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => {
      throw new TypeError('fetch failed')
    }))
    const api = new WorkerApi('http://api', 'secret', { shortTimeoutMs: 40, resultTimeoutMs: 200 })
    expect(await api.postResult(1, { leaseToken: 'x' })).toEqual({ status: 'rejected', error: null })
  })

  it('posts nothing when the lease was lost', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(null, { status: 409 })))
    const api = new WorkerApi('http://api', 'secret', { shortTimeoutMs: 40, resultTimeoutMs: 200 })
    expect(await api.postResult(1, { leaseToken: 'x' })).toEqual({ status: 'lost', error: null })
  })
})
