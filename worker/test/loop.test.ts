import type { ApiClient, ResultOutcome } from '../src/api.ts'
import type { FetchOptions, SiteResponse } from '../src/http.ts'
import type { AuditResult, Job } from '../src/types.ts'
import { describe, expect, it } from 'vitest'
import { runLoop } from '../src/loop.ts'
import { testConfig, waitFor } from './helpers.ts'

function job(): Job {
  return {
    id: 12,
    type: 'crawl',
    leaseToken: 'a'.repeat(64),
    leaseSeconds: 0.04,
    project: {
      baseUrl: 'http://127.0.0.1/',
      pageLimit: 10,
      includePatterns: [],
      excludePatterns: [],
    },
  }
}

function auditJob(): Job {
  return {
    id: 12,
    type: 'audit',
    leaseToken: 'a'.repeat(64),
    leaseSeconds: 0.04,
    page: { url: 'http://127.0.0.1/page', desktop: true },
  }
}

function auditResult(): AuditResult {
  return {
    audits: [{
      formFactor: 'mobile',
      scores: { performance: 87, accessibility: 92.5, bestPractices: 100, seo: null },
      report: null,
    }],
    axe: { violations: 1, incomplete: 0, issues: [] },
  }
}

function response(url: string): SiteResponse {
  return { url, status: 200, contentType: 'text/html', body: '<html></html>', hops: [url], stoppedTarget: null }
}

describe('job loop', () => {
  it('aborts the job and posts nothing when the lease is lost', async () => {
    let claimCount = 0
    let heartbeatCount = 0
    let posted = false
    let fetchAborted = false
    const api: ApiClient = {
      claim: async () => {
        claimCount++
        return claimCount === 1 ? job() : null
      },
      heartbeat: async () => {
        heartbeatCount++
        return null
      },
      postResult: async () => {
        posted = true
        return { status: 'stored', error: null }
      },
    }
    const fetcher = {
      fetch: (_reference: string, options: FetchOptions = {}): Promise<SiteResponse> =>
        new Promise<SiteResponse>((_resolve, reject) => {
          options.signal?.addEventListener('abort', () => {
            fetchAborted = true
            reject(new Error('Aborted'))
          })
        }),
    }
    const shutdown = new AbortController()
    const running = runLoop(api, fetcher, testConfig(), shutdown.signal)
    try {
      await waitFor(() => heartbeatCount > 0 && fetchAborted)
      await waitFor(() => claimCount === 2)
      expect(posted).toBe(false)
    }
    finally {
      shutdown.abort()
      await running
    }
  })

  it('posts a short failure when the crawl throws', async () => {
    let claimCount = 0
    const captured: { body: Record<string, unknown> | null } = { body: null }
    const api: ApiClient = {
      claim: async () => {
        claimCount++
        return claimCount === 1 ? job() : null
      },
      heartbeat: async () => 120,
      postResult: async (_id, result): Promise<ResultOutcome> => {
        captured.body = result
        return { status: 'stored', error: null }
      },
    }
    const fetcher = {
      fetch: async (): Promise<SiteResponse> => {
        throw new Error('robots.txt failed')
      },
    }
    const shutdown = new AbortController()
    const running = runLoop(api, fetcher, testConfig(), shutdown.signal)
    try {
      await waitFor(() => captured.body !== null)
      expect(captured.body).toEqual({ leaseToken: 'a'.repeat(64), status: 'failed', error: 'Could not fetch robots.txt' })
    }
    finally {
      shutdown.abort()
      await running
    }
  })

  it('posts a completed result', async () => {
    let claimCount = 0
    const captured: { body: Record<string, unknown> | null } = { body: null }
    const api: ApiClient = {
      claim: async () => {
        claimCount++
        return claimCount === 1 ? job() : null
      },
      heartbeat: async () => 120,
      postResult: async (_id, result): Promise<ResultOutcome> => {
        captured.body = result
        return { status: 'stored', error: null }
      },
    }
    const fetcher = {
      fetch: async (reference: string): Promise<SiteResponse> => {
        if (reference.endsWith('/robots.txt')) {
          return { ...response(reference), status: 404, contentType: 'text/plain', body: '' }
        }
        return response(reference)
      },
    }
    const shutdown = new AbortController()
    const running = runLoop(api, fetcher, testConfig(), shutdown.signal)
    try {
      await waitFor(() => captured.body !== null)
      expect(captured.body?.status).toBe('completed')
      expect(captured.body?.pages).toEqual(['http://127.0.0.1/'])
      expect(captured.body?.brokenLinks).toEqual([])
    }
    finally {
      shutdown.abort()
      await running
    }
  })

  it('reports the reason when Drupal rejects the result', async () => {
    let claimCount = 0
    const bodies: Record<string, unknown>[] = []
    const api: ApiClient = {
      claim: async () => {
        claimCount++
        return claimCount === 1 ? auditJob() : null
      },
      heartbeat: async () => 120,
      postResult: async (_id, result): Promise<ResultOutcome> => {
        bodies.push(result)
        return result.status === 'completed'
          ? { status: 'rejected', error: 'Drupal rejected the result (422): scores must be numbers' }
          : { status: 'stored', error: null }
      },
    }
    const fetcher = { fetch: async (reference: string): Promise<SiteResponse> => response(reference) }
    const shutdown = new AbortController()
    const running = runLoop(api, fetcher, testConfig(), shutdown.signal, async () => auditResult())
    try {
      await waitFor(() => bodies.length === 2)
      expect(bodies[1]).toEqual({
        leaseToken: 'a'.repeat(64),
        status: 'failed',
        error: 'Drupal rejected the result (422): scores must be numbers',
      })
    }
    finally {
      shutdown.abort()
      await running
    }
  })

  it('keeps the generic failure text when a rejection has no reason', async () => {
    let claimCount = 0
    const bodies: Record<string, unknown>[] = []
    const api: ApiClient = {
      claim: async () => {
        claimCount++
        return claimCount === 1 ? auditJob() : null
      },
      heartbeat: async () => 120,
      postResult: async (_id, result): Promise<ResultOutcome> => {
        bodies.push(result)
        return result.status === 'completed'
          ? { status: 'rejected', error: null }
          : { status: 'stored', error: null }
      },
    }
    const fetcher = { fetch: async (reference: string): Promise<SiteResponse> => response(reference) }
    const shutdown = new AbortController()
    const running = runLoop(api, fetcher, testConfig(), shutdown.signal, async () => auditResult())
    try {
      await waitFor(() => bodies.length === 2)
      expect(bodies[1]).toEqual({
        leaseToken: 'a'.repeat(64),
        status: 'failed',
        error: 'Drupal did not accept the result; see the worker log.',
      })
    }
    finally {
      shutdown.abort()
      await running
    }
  })

  it('dispatches an audit job and posts its result', async () => {
    let claimCount = 0
    const captured: { body: Record<string, unknown> | null, page: unknown } = { body: null, page: null }
    const api: ApiClient = {
      claim: async () => {
        claimCount++
        return claimCount === 1 ? auditJob() : null
      },
      heartbeat: async () => 120,
      postResult: async (_id, result): Promise<ResultOutcome> => {
        captured.body = result
        return { status: 'stored', error: null }
      },
    }
    const expected = auditResult()
    const auditor = async (page: unknown): Promise<AuditResult> => {
      captured.page = page
      return expected
    }
    const shutdown = new AbortController()
    const running = runLoop(api, { fetch: async () => response('http://127.0.0.1/') }, testConfig(), shutdown.signal, auditor)
    try {
      await waitFor(() => captured.body !== null)
      expect(captured.page).toEqual({ url: 'http://127.0.0.1/page', desktop: true })
      expect(captured.body).toEqual({ leaseToken: 'a'.repeat(64), status: 'completed', ...expected })
    }
    finally {
      shutdown.abort()
      await running
    }
  })

  it('posts a failure for an unknown job type', async () => {
    let claimCount = 0
    const captured: { body: Record<string, unknown> | null } = { body: null }
    const api: ApiClient = {
      claim: async () => {
        claimCount++
        return claimCount === 1 ? { ...job(), type: 'other' } as unknown as Job : null
      },
      heartbeat: async () => 120,
      postResult: async (_id, result): Promise<ResultOutcome> => {
        captured.body = result
        return { status: 'stored', error: null }
      },
    }
    const auditor = async (): Promise<AuditResult> => auditResult()
    const shutdown = new AbortController()
    const running = runLoop(api, { fetch: async () => response('http://127.0.0.1/') }, testConfig(), shutdown.signal, auditor)
    try {
      await waitFor(() => captured.body !== null)
      expect(captured.body).toEqual({
        leaseToken: 'a'.repeat(64),
        status: 'failed',
        error: 'Unknown job type: other',
      })
    }
    finally {
      shutdown.abort()
      await running
    }
  })

  it('keeps heartbeating while the result is being posted', async () => {
    let claimCount = 0
    let heartbeats = 0
    let posting = false
    const api: ApiClient = {
      claim: async () => {
        claimCount++
        return claimCount === 1 ? job() : null
      },
      heartbeat: async () => {
        heartbeats++
        return 0.04
      },
      postResult: async (): Promise<ResultOutcome> => {
        posting = true
        await waitFor(() => heartbeats >= 2)
        return { status: 'stored', error: null }
      },
    }
    const fetcher = {
      fetch: async (reference: string): Promise<SiteResponse> => {
        if (reference.endsWith('/robots.txt')) {
          return { ...response(reference), status: 404, contentType: 'text/plain', body: '' }
        }
        return response(reference)
      },
    }
    const shutdown = new AbortController()
    const running = runLoop(api, fetcher, testConfig(), shutdown.signal)
    try {
      await waitFor(() => posting)
      await waitFor(() => heartbeats >= 2)
      expect(heartbeats).toBeGreaterThanOrEqual(2)
    }
    finally {
      shutdown.abort()
      await running
    }
  })
})
