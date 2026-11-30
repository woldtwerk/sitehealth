import { WorkerApi } from './api.ts'
import { loadConfig } from './config.ts'
import { SiteFetcher } from './http.ts'
import { runLoop } from './loop.ts'

const config = loadConfig()
const shutdown = new AbortController()
const onSignal = (): void => shutdown.abort()
process.on('SIGTERM', onSignal)
process.on('SIGINT', onSignal)

if (!config.token) {
  console.warn('SITEHEALTH_WORKER_TOKEN is not set; the worker is idling.')
  // Keep a referenced handle: without one Node exits on an unsettled top-level
  // await, which would make `ddev start` fail for projects without a token.
  const keepAlive = setInterval(() => undefined, 60_000)
  await new Promise<void>((resolve) => {
    shutdown.signal.addEventListener('abort', () => resolve(), { once: true })
  })
  clearInterval(keepAlive)
  process.removeListener('SIGTERM', onSignal)
  process.removeListener('SIGINT', onSignal)
  process.exit(0)
}

console.log(`Worker started, claiming jobs from ${config.apiUrl}.`)
try {
  await runLoop(new WorkerApi(config.apiUrl, config.token), new SiteFetcher(config), config, shutdown.signal)
}
finally {
  process.removeListener('SIGTERM', onSignal)
  process.removeListener('SIGINT', onSignal)
}
