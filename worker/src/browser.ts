import type { Browser } from 'playwright'
import type { Config } from './config.ts'
import type { FilteringProxy } from './proxy.ts'
import type { Resolver } from './ssrf.ts'
import net from 'node:net'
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

async function freePort(): Promise<number> {
  const server = net.createServer()
  await new Promise<void>(resolve => server.listen(0, '127.0.0.1', resolve))
  const port = (server.address() as net.AddressInfo).port
  await new Promise<void>(resolve => server.close(() => resolve()))
  return port
}

/**
 * One browser per job. Loopback is not exempt from the proxy, WebRTC's direct
 * UDP and QUIC are switched off, and Lighthouse gets a loopback-only debugging
 * port.
 */
export async function launchBrowser(
  config: Config,
  signal?: AbortSignal,
  resolver?: Resolver,
): Promise<BrowserSession> {
  const proxy = await createProxy(config, resolver)
  const debugPort = await freePort()
  const args = [
    `--proxy-server=${proxy.url}`,
    '--proxy-bypass-list=<-loopback>',
    `--remote-debugging-port=${debugPort}`,
    '--remote-debugging-address=127.0.0.1',
    '--disable-quic',
    '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
    '--dns-prefetch-disable',
    '--disable-background-networking',
  ]

  let browser: Browser | undefined
  let closed = false
  let onAbort = (): void => {}
  const close = async (): Promise<void> => {
    if (closed) {
      return
    }
    closed = true
    signal?.removeEventListener('abort', onAbort)
    await browser?.close().catch(() => {})
    await proxy.close()
  }
  onAbort = (): void => {
    void close()
  }
  signal?.addEventListener('abort', onAbort, { once: true })
  if (signal?.aborted) {
    onAbort()
  }
  try {
    browser = await chromium.launch({ headless: true, args, env: browserEnv() })
    if (closed) {
      await browser.close()
      throw new Error('Audit aborted')
    }
    return { browser, proxy, debugPort, close }
  }
  catch (error) {
    await close()
    throw error
  }
}
