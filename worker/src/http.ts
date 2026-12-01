import type { Config } from './config.ts'
import type { Resolver } from './ssrf.ts'
import { isIP } from 'node:net'
import { Agent, fetch as undiciFetch } from 'undici'
import { bareHost, isBlockedAddress, makeLookup } from './ssrf.ts'
import { hostKey, normalizeUrl } from './urls.ts'

const MAX_REDIRECTS = 5
const REQUEST_TIMEOUT_MS = 20_000

export type ShouldFollow = (url: URL) => boolean | Promise<boolean>

export interface FetchOptions {
  method?: 'GET' | 'HEAD'
  maxBytes?: number
  truncate?: boolean
  discardBody?: boolean
  raw?: boolean
  signal?: AbortSignal
  shouldFollow?: ShouldFollow
}

export interface SiteResponse {
  url: string
  status: number
  contentType: string
  body: string | null
  binary?: Buffer
  hops: string[]
  stoppedTarget: string | null
}

/** One semaphore plus a start-time gap for each host name and port. */
class HostGate {
  private readonly queue: Array<{ start: () => void, reject: (error: unknown) => void, signal?: AbortSignal, onAbort: () => void }> = []
  private readonly concurrency: number
  private readonly delayMs: number
  private active = 0
  private nextStart = 0
  private timer: ReturnType<typeof setTimeout> | undefined

  constructor(concurrency: number, delayMs: number) {
    this.concurrency = concurrency
    this.delayMs = delayMs
  }

  acquire(signal?: AbortSignal): Promise<void> {
    return new Promise<void>((resolve, reject) => {
      const entry = {
        signal,
        onAbort: () => {
          const index = this.queue.indexOf(entry)
          if (index >= 0) {
            this.queue.splice(index, 1)
          }
          reject(new Error('Aborted'))
        },
        start: () => {
          if (signal) {
            signal.removeEventListener('abort', entry.onAbort)
          }
          resolve()
        },
        reject,
      }
      this.queue.push(entry)
      if (signal) {
        if (signal.aborted) {
          entry.onAbort()
        }
        else {
          signal.addEventListener('abort', entry.onAbort, { once: true })
        }
      }
      this.pump()
    })
  }

  release(): void {
    this.active--
    this.pump()
  }

  private pump(): void {
    while (this.queue.length > 0 && this.active < this.concurrency) {
      const now = Date.now()
      if (now < this.nextStart) {
        break
      }
      const entry = this.queue.shift()!
      this.active++
      this.nextStart = now + this.delayMs
      entry.start()
    }
    if (this.queue.length > 0 && this.active < this.concurrency && this.timer === undefined) {
      this.timer = setTimeout(() => {
        this.timer = undefined
        this.pump()
      }, Math.max(1, this.nextStart - Date.now()))
    }
  }
}

async function readLimited(stream: ReadableStream<Uint8Array> | null, limit: number, truncate: boolean): Promise<Buffer | null> {
  if (!stream) {
    return Buffer.alloc(0)
  }
  const reader = stream.getReader()
  const parts: Uint8Array[] = []
  let total = 0
  try {
    for (;;) {
      const { done, value } = await reader.read()
      if (done) {
        break
      }
      total += value.byteLength
      if (total > limit) {
        if (!truncate) {
          await reader.cancel()
          return null
        }
        parts.push(value.subarray(0, Math.max(0, limit - (total - value.byteLength))))
        await reader.cancel()
        break
      }
      parts.push(value)
    }
    return Buffer.concat(parts)
  }
  catch (error) {
    await reader.cancel().catch(() => {})
    throw error
  }
}

/** All outbound requests to a scanned site go through here. */
export class SiteFetcher {
  private readonly config: Config
  private readonly agent: Agent
  private readonly gates = new Map<string, HostGate>()

  constructor(config: Config, resolver?: Resolver) {
    this.config = config
    // An Agent with an explicit dispatcher ignores any proxy configuration
    // from the environment.
    this.agent = new Agent({ connect: { lookup: makeLookup(config.allowPrivateHosts, resolver) } })
  }

  async fetch(reference: string, options: FetchOptions = {}): Promise<SiteResponse> {
    let current = normalizeUrl(reference)
    if (current === null) {
      throw new Error('Invalid URL')
    }
    const hops: string[] = []
    for (let hop = 0; hop <= MAX_REDIRECTS; hop++) {
      const url = new URL(current)
      this.assertAddress(url)
      const gate = this.gateFor(url)
      await gate.acquire(options.signal)
      const timeout = AbortSignal.timeout(REQUEST_TIMEOUT_MS)
      const signal = options.signal ? AbortSignal.any([options.signal, timeout]) : timeout
      try {
        const response = await undiciFetch(current, {
          method: options.method ?? 'GET',
          dispatcher: this.agent,
          redirect: 'manual',
          signal,
          headers: { 'user-agent': this.config.userAgent },
        })
        hops.push(current)
        const location = response.headers.get('location')
        if (response.status >= 300 && response.status < 400 && location) {
          await response.body?.cancel()
          const target = normalizeUrl(location, current)
          if (target === null) {
            throw new Error('Invalid redirect')
          }
          const next = new URL(target)
          this.assertAddress(next)
          if (options.shouldFollow && !await options.shouldFollow(next)) {
            return { url: current, status: response.status, contentType: '', body: null, hops, stoppedTarget: target }
          }
          current = target
          continue
        }
        let bytes: Buffer | null = Buffer.alloc(0)
        if (options.discardBody || options.method === 'HEAD') {
          await response.body?.cancel()
        }
        else {
          bytes = await readLimited(response.body, options.maxBytes ?? Number.POSITIVE_INFINITY, options.truncate ?? false)
        }
        if (options.raw) {
          return {
            url: current,
            status: response.status,
            contentType: response.headers.get('content-type') ?? '',
            body: null,
            binary: bytes ?? undefined,
            hops,
            stoppedTarget: null,
          }
        }
        return {
          url: current,
          status: response.status,
          contentType: response.headers.get('content-type') ?? '',
          body: bytes?.toString('utf8') ?? null,
          hops,
          stoppedTarget: null,
        }
      }
      finally {
        gate.release()
      }
    }
    throw new Error('Too many redirects')
  }

  private assertAddress(url: URL): void {
    const host = bareHost(url.hostname).toLowerCase()
    if (isIP(host) !== 0 && !this.config.allowPrivateHosts.has(host) && isBlockedAddress(host)) {
      throw new Error('Blocked address')
    }
  }

  private gateFor(url: URL): HostGate {
    const key = hostKey(url)
    let gate = this.gates.get(key)
    if (!gate) {
      gate = new HostGate(this.config.hostConcurrency, this.config.hostDelayMs)
      this.gates.set(key, gate)
    }
    return gate
  }
}
