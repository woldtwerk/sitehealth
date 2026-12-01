import type { Browser } from 'playwright'
import type { Config } from './config.ts'
import type { FilteringProxy } from './proxy.ts'
import type { Resolver } from './ssrf.ts'
import { mkdtemp, readFile, rm } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { chromium } from 'playwright'
import { createProxy } from './proxy.ts'

export interface BrowserSession {
  browser: Browser
  proxy: FilteringProxy
  debugPort: number
  close: () => Promise<void>
}

/** The browser writes its profile and caches under /tmp; /worker is read-only. */
export function browserEnv(): NodeJS.ProcessEnv {
  return {
    HOME: '/tmp',
    TMPDIR: '/tmp',
    PATH: process.env.PATH ?? '/usr/local/bin:/usr/bin:/bin',
    LANG: 'C.UTF-8',
  }
}

const DEBUG_PORT_TIMEOUT_MS = 5000

/** Chromium picks the port itself and records it in its profile directory. */
async function debugPortFrom(profileDir: string, signal?: AbortSignal): Promise<number> {
  const file = join(profileDir, 'DevToolsActivePort')
  const deadline = Date.now() + DEBUG_PORT_TIMEOUT_MS
  let failure = ''
  while (Date.now() <= deadline) {
    if (signal?.aborted) {
      throw new Error('Audit aborted')
    }
    try {
      const port = Number((await readFile(file, 'utf8')).split('\n')[0])
      if (Number.isInteger(port) && port > 0 && port <= 65535) {
        return port
      }
    }
    catch (error) {
      failure = error instanceof Error ? `: ${error.message}` : ''
    }
    await new Promise(resolve => setTimeout(resolve, 20))
  }
  throw new Error(`Chromium did not write a debugging port${failure}`)
}

/**
 * One browser per job. Loopback is not exempt from the proxy, WebRTC's direct
 * UDP and QUIC are switched off, and Lighthouse gets a loopback-only debugging
 * port that Chromium chooses (no gap between picking and binding it).
 */
export async function launchBrowser(
  config: Config,
  signal?: AbortSignal,
  resolver?: Resolver,
): Promise<BrowserSession> {
  const proxy = await createProxy(config, resolver)
  let profileDir = ''
  const args = [
    `--proxy-server=${proxy.url}`,
    '--proxy-bypass-list=<-loopback>',
    '--remote-debugging-port=0',
    '--remote-debugging-address=127.0.0.1',
    '--disable-quic',
    '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
    '--dns-prefetch-disable',
    '--disable-background-networking',
  ]

  let browser: Browser | undefined
  let closed = false
  const removeProfile = async (): Promise<void> => {
    if (profileDir !== '') {
      await rm(profileDir, { recursive: true, force: true }).catch(() => {})
    }
  }
  let onAbort = (): void => {}
  const close = async (): Promise<void> => {
    if (closed) {
      return
    }
    closed = true
    signal?.removeEventListener('abort', onAbort)
    await browser?.close().catch(() => {})
    await proxy.close()
    await removeProfile()
  }
  onAbort = (): void => {
    void close()
  }
  signal?.addEventListener('abort', onAbort, { once: true })
  if (signal?.aborted) {
    onAbort()
  }
  try {
    profileDir = await mkdtemp(join(tmpdir(), 'sitehealth-browser-'))
    if (closed) {
      throw new Error('Audit aborted')
    }
    const context = await chromium.launchPersistentContext(profileDir, {
      headless: true,
      args,
      env: browserEnv(),
    })
    const launched = context.browser()
    if (launched === null) {
      throw new Error('Chromium launched without a browser')
    }
    browser = launched
    if (closed) {
      await browser.close()
      throw new Error('Audit aborted')
    }
    const debugPort = await debugPortFrom(profileDir, signal)
    if (closed) {
      await browser.close()
      throw new Error('Audit aborted')
    }
    return { browser, proxy, debugPort, close }
  }
  catch (error) {
    await close()
    // An abort during the launch closes before the browser or its profile
    // exist: remove what appeared afterwards.
    await browser?.close().catch(() => {})
    await removeProfile()
    throw error
  }
}
