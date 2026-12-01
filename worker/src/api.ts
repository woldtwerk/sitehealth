import type { AuditResult, CrawlResult, Job } from './types.ts'
import { sleep } from './sleep.ts'

export type ResultStatus = 'stored' | 'lost' | 'rejected'

export interface ResultOutcome {
  status: ResultStatus
  /** Drupal's reason for a 4xx rejection, already redacted and shortened. */
  error: string | null
}

export interface ApiClient {
  claim: (signal?: AbortSignal) => Promise<Job | null>
  heartbeat: (jobId: number, leaseToken: string, signal?: AbortSignal) => Promise<number | null>
  postResult: (jobId: number, body: Record<string, unknown>, signal?: AbortSignal) => Promise<ResultOutcome>
}

export interface ApiTiming {
  shortTimeoutMs?: number
  resultTimeoutMs?: number
}

// Claims and heartbeats must settle well inside a quarter of a 120 s lease;
// posting the result is allowed to take the whole lease.
const SHORT_TIMEOUT_MS = 10_000
const RESULT_TIMEOUT_MS = 120_000

function object(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null ? value as Record<string, unknown> : null
}

const REJECTION_LIMIT = 255

/** The rejection text the job failure carries; the token never reaches Drupal. */
export function rejectionText(status: number, detail: string, token: string): string {
  const redacted = (token === '' ? detail : detail.replaceAll(token, '[redacted]')).trim()
  const text = redacted === ''
    ? `Drupal rejected the result (${status})`
    : `Drupal rejected the result (${status}): ${redacted}`
  return text.slice(0, REJECTION_LIMIT)
}

export class WorkerApi implements ApiClient {
  private readonly apiUrl: string
  private readonly token: string
  private readonly shortTimeoutMs: number
  private readonly resultTimeoutMs: number

  constructor(apiUrl: string, token: string, timing: ApiTiming = {}) {
    this.apiUrl = apiUrl
    this.token = token
    this.shortTimeoutMs = timing.shortTimeoutMs ?? SHORT_TIMEOUT_MS
    this.resultTimeoutMs = timing.resultTimeoutMs ?? RESULT_TIMEOUT_MS
  }

  private async post(
    path: string,
    body: unknown,
    signal: AbortSignal | undefined,
    timeoutMs: number,
  ): Promise<{ status: number, json: unknown }> {
    const timeout = AbortSignal.timeout(timeoutMs)
    const combined = signal ? AbortSignal.any([signal, timeout]) : timeout
    // Drupal is on a private address: the platform fetch is used deliberately.
    const response = await fetch(new URL(path, this.apiUrl), {
      method: 'POST',
      headers: { 'content-type': 'application/json', 'authorization': `Bearer ${this.token}` },
      body: JSON.stringify(body),
      signal: combined,
    })
    if (response.status === 204) {
      await response.body?.cancel()
      return { status: response.status, json: null }
    }
    const text = await response.text()
    let json: unknown = null
    try {
      json = JSON.parse(text)
    }
    catch {
      // Error responses need not be JSON.
    }
    return { status: response.status, json }
  }

  async claim(signal?: AbortSignal): Promise<Job | null> {
    const { status, json } = await this.post('/api/worker/claim', {}, signal, this.shortTimeoutMs)
    if (status === 204) {
      return null
    }
    const job = object(object(json)?.job)
    if (status !== 200 || typeof job?.leaseToken !== 'string' || typeof job.id !== 'number') {
      throw new Error(`Claim failed with status ${status}`)
    }
    return job as unknown as Job
  }

  async heartbeat(jobId: number, leaseToken: string, signal?: AbortSignal): Promise<number | null> {
    const { status, json } = await this.post(
      `/api/worker/jobs/${jobId}/heartbeat`,
      { leaseToken },
      signal,
      this.shortTimeoutMs,
    )
    if (status === 409) {
      return null
    }
    const seconds = object(json)?.leaseSeconds
    if (status === 200 && typeof seconds === 'number') {
      return seconds
    }
    throw new Error(`Heartbeat failed with status ${status}`)
  }

  async postResult(jobId: number, body: Record<string, unknown>, signal?: AbortSignal): Promise<ResultOutcome> {
    for (let attempt = 0; attempt < 3; attempt++) {
      let json: unknown = null
      try {
        const response = await this.post(
          `/api/worker/jobs/${jobId}/result`,
          body,
          signal,
          this.resultTimeoutMs,
        )
        if (response.status === 200 || response.status === 204) {
          return { status: 'stored', error: null }
        }
        if (response.status === 409) {
          return { status: 'lost', error: null }
        }
        json = response.json
        if (response.status < 500) {
          const detail = object(json)?.error
          const error = rejectionText(response.status, typeof detail === 'string' ? detail : '', this.token)
          console.warn(`Result for job ${jobId} rejected: ${error}`)
          return { status: 'rejected', error }
        }
      }
      catch (error) {
        if (signal?.aborted) {
          throw error
        }
      }
      if (attempt < 2) {
        await sleep(500 * (attempt + 1), signal)
      }
    }
    // A 5xx that never recovered or a network failure: no reason to quote.
    return { status: 'rejected', error: null }
  }
}

export function completedBody(leaseToken: string, result: CrawlResult | AuditResult): Record<string, unknown> {
  return { leaseToken, status: 'completed', ...result }
}

export function failedBody(leaseToken: string, error: string): Record<string, unknown> {
  return { leaseToken, status: 'failed', error }
}
