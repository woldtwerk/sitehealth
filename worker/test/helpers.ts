import type { AddressInfo } from 'node:net'
import type { Config } from '../src/config.ts'
import http from 'node:http'

export interface LoggedRequest {
  method: string
  path: string
}

export interface Fixture {
  origin: string
  requests: LoggedRequest[]
  close: () => Promise<void>
}

export async function startFixture(
  handler: (request: http.IncomingMessage, response: http.ServerResponse) => void,
): Promise<Fixture> {
  const requests: LoggedRequest[] = []
  const server = http.createServer((request, response) => {
    requests.push({ method: request.method ?? 'GET', path: request.url ?? '/' })
    handler(request, response)
  })
  await new Promise<void>(resolve => server.listen(0, '127.0.0.1', resolve))
  const port = (server.address() as AddressInfo).port
  return {
    origin: `http://127.0.0.1:${port}`,
    requests,
    close: () => new Promise<void>((resolve, reject) => {
      server.close(error => error ? reject(error) : resolve())
    }),
  }
}

export function testConfig(overrides: Partial<Config> = {}): Config {
  return {
    apiUrl: 'http://api',
    token: 'test-token',
    allowPrivateHosts: new Set(['127.0.0.1']),
    userAgent: 'SitehealthBot/0.1',
    hostConcurrency: 2,
    hostDelayMs: 0,
    ...overrides,
  }
}

export function project(baseUrl: string, overrides: Partial<{
  pageLimit: number
  includePatterns: string[]
  excludePatterns: string[]
}> = {}) {
  return {
    baseUrl,
    pageLimit: overrides.pageLimit ?? 100,
    includePatterns: overrides.includePatterns ?? [],
    excludePatterns: overrides.excludePatterns ?? [],
  }
}

export interface FakeRoute {
  status?: number
  contentType?: string
  body?: string
  location?: string
}

export interface InFlight {
  current: number
  peak: number
}

/** A fetcher driven by a URL -> response map, with manual redirect checks. */
export function fakeFetcher(routes: Record<string, FakeRoute>, calls: string[], inflight?: InFlight) {
  return {
    async fetch(reference: string, options: { shouldFollow?: (url: URL) => boolean | Promise<boolean> } = {}) {
      let url = reference
      const hops: string[] = []
      for (let hop = 0; hop <= 5; hop++) {
        calls.push(url)
        if (inflight) {
          inflight.current++
          inflight.peak = Math.max(inflight.peak, inflight.current)
        }
        await new Promise(resolve => setTimeout(resolve, 1))
        if (inflight) {
          inflight.current--
        }
        const route = routes[url]
        const status = route?.status ?? 404
        if (status >= 300 && status < 400 && route?.location) {
          const target = new URL(route.location, url).toString()
          if (options.shouldFollow && !await options.shouldFollow(new URL(target))) {
            return { url, status, contentType: '', body: null, hops, stoppedTarget: target }
          }
          hops.push(url)
          url = target
          continue
        }
        hops.push(url)
        return {
          url,
          status,
          contentType: route?.contentType ?? '',
          body: route?.body ?? null,
          hops,
          stoppedTarget: null,
        }
      }
      throw new Error('Too many redirects')
    },
  }
}

export async function waitFor(predicate: () => boolean, timeoutMs = 3000): Promise<void> {
  const deadline = Date.now() + timeoutMs
  while (!predicate()) {
    if (Date.now() > deadline) {
      throw new Error('Timed out waiting for condition')
    }
    await new Promise(resolve => setTimeout(resolve, 5))
  }
}
