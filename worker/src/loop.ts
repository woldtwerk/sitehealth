import type { ApiClient } from './api.ts'
import type { Config } from './config.ts'
import type { SiteFetcher } from './http.ts'
import { completedBody, failedBody } from './api.ts'
import { crawl } from './crawl.ts'
import { sleep } from './sleep.ts'
import { shortError } from './urls.ts'

const IDLE_MS = 5000
const MAX_BACKOFF_MS = 60_000

async function runJob(
  job: NonNullable<Awaited<ReturnType<ApiClient['claim']>>>,
  api: ApiClient,
  fetcher: Pick<SiteFetcher, 'fetch'>,
  config: Config,
  shutdown: AbortSignal,
): Promise<void> {
  const controller = new AbortController()
  const onShutdown = (): void => controller.abort()
  shutdown.addEventListener('abort', onShutdown, { once: true })
  if (shutdown.aborted) {
    controller.abort()
  }

  let heartbeatDelay = Math.max(10, (job.leaseSeconds || 120) * 250)
  let timer: ReturnType<typeof setTimeout> | undefined
  const scheduleHeartbeat = (): void => {
    timer = setTimeout(async () => {
      try {
        const seconds = await api.heartbeat(job.id, job.leaseToken, controller.signal)
        if (seconds === null) {
          controller.abort()
          return
        }
        heartbeatDelay = Math.max(10, seconds * 250)
      }
      catch {
        // A failed heartbeat is retried at the next interval.
      }
      if (!controller.signal.aborted) {
        scheduleHeartbeat()
      }
    }, heartbeatDelay)
  }
  scheduleHeartbeat()

  try {
    const result = await crawl(job.project, fetcher, config, controller.signal)
    if (controller.signal.aborted) {
      return
    }
    const outcome = await api.postResult(job.id, completedBody(job.leaseToken, result), controller.signal)
    if (outcome !== 'stored') {
      console.warn(`Result for job ${job.id} was ${outcome}.`)
    }
  }
  catch (error) {
    if (controller.signal.aborted) {
      return
    }
    const outcome = await api.postResult(job.id, failedBody(job.leaseToken, shortError(error)), controller.signal)
    if (outcome !== 'stored') {
      console.warn(`Failure for job ${job.id} was ${outcome}.`)
    }
  }
  finally {
    if (timer !== undefined) {
      clearTimeout(timer)
    }
    shutdown.removeEventListener('abort', onShutdown)
  }
}

export async function runLoop(
  api: ApiClient,
  fetcher: Pick<SiteFetcher, 'fetch'>,
  config: Config,
  shutdown: AbortSignal,
): Promise<void> {
  let backoff = 1000
  while (!shutdown.aborted) {
    try {
      const job = await api.claim(shutdown)
      if (shutdown.aborted) {
        break
      }
      if (job === null) {
        backoff = 1000
        await sleep(IDLE_MS, shutdown)
        continue
      }
      backoff = 1000
      await runJob(job, api, fetcher, config, shutdown)
    }
    catch (error) {
      if (shutdown.aborted) {
        break
      }
      console.error(`Worker: ${shortError(error)}`)
      await sleep(backoff, shutdown)
      backoff = Math.min(backoff * 2, MAX_BACKOFF_MS)
    }
  }
}
