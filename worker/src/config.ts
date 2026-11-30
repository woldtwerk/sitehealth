export interface Config {
  apiUrl: string
  token: string
  allowPrivateHosts: Set<string>
  userAgent: string
  hostConcurrency: number
  hostDelayMs: number
}

function integer(value: string | undefined, fallback: number, minimum: number): number {
  // Compose passes unset variables as empty strings; Number('') would be 0.
  if (value === undefined || value.trim() === '') {
    return fallback
  }
  const parsed = Number(value)
  return Number.isInteger(parsed) && parsed >= minimum ? parsed : fallback
}

export function loadConfig(env: NodeJS.ProcessEnv = process.env): Config {
  return {
    apiUrl: env.SITEHEALTH_API_URL || 'http://web',
    token: env.SITEHEALTH_WORKER_TOKEN || '',
    allowPrivateHosts: new Set(
      (env.WORKER_ALLOW_PRIVATE_HOSTS || '')
        .split(',')
        .map(host => host.trim().toLowerCase())
        .filter(Boolean),
    ),
    userAgent: env.WORKER_USER_AGENT || 'SitehealthBot/0.1',
    hostConcurrency: integer(env.WORKER_HOST_CONCURRENCY, 2, 1),
    hostDelayMs: integer(env.WORKER_HOST_DELAY_MS, 500, 0),
  }
}
