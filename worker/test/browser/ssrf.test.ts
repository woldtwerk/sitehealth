import type http from 'node:http'
import type { Page } from 'playwright'
import { describe, expect, it } from 'vitest'
import { launchBrowser } from '../../src/browser.ts'
import {
  blockedTcp,
  browserConfig,
  chromiumAvailable,
  resolver,
  serve,
  wait,
} from './helpers.ts'

interface Environment {
  page: Page
  tcp: Awaited<ReturnType<typeof blockedTcp>>
  close: () => Promise<void>
}

/** Evaluated expressions are strings: the worker has no DOM types. */
const expression = (body: string): string => `(() => { ${body} })()`

type Handler = (request: http.IncomingMessage, response: http.ServerResponse) => void

async function environment(
  serviceWorkers: 'allow' | 'block' = 'block',
  handler: Handler = (_request, response) => {
    response.writeHead(200, { 'content-type': 'text/html' })
    response.end('<!doctype html><html><body>browser fixture</body></html>')
  },
  externalTcp?: Awaited<ReturnType<typeof blockedTcp>>,
): Promise<Environment> {
  const tcp = externalTcp ?? await blockedTcp()
  const site = await serve(handler)
  const session = await launchBrowser(browserConfig(), undefined, resolver)
  const context = await session.browser.newContext({ serviceWorkers })
  const page = await context.newPage()
  await page.goto(site.hostUrl('/'), { waitUntil: 'load' })
  return {
    page,
    tcp,
    close: async () => {
      await session.close()
      await site.close()
      await tcp.close()
    },
  }
}

describe.skipIf(!chromiumAvailable)('browser cannot reach non-allow-listed addresses', () => {
  it('blocks an IP-literal subresource over TCP', async () => {
    const env = await environment()
    try {
      const outcome = await env.page.evaluate<string>(expression(`
        const url = ${JSON.stringify(env.tcp.url)};
        return new Promise(resolve => {
          const image = new Image();
          image.onload = () => resolve('loaded');
          image.onerror = () => resolve('blocked');
          image.src = url;
        });
      `))
      expect(outcome).toBe('blocked')
      await wait(500)
      expect(env.tcp.hits()).toBe(0)
    }
    finally {
      await env.close()
    }
  }, 30_000)

  it('blocks an IPv6 loopback literal', async () => {
    const tcp = await blockedTcp('::1')
    const site = await serve((_request, response) => {
      response.writeHead(200, { 'content-type': 'text/html' })
      response.end('<!doctype html><html><body>IPv6 fixture</body></html>')
    })
    const session = await launchBrowser(browserConfig(), undefined, resolver)
    try {
      const page = await session.browser.newPage()
      await page.goto(site.hostUrl('/'), { waitUntil: 'load' })
      const outcome = await page.evaluate<string>(expression(`
        return new Promise(resolve => {
          const image = new Image();
          image.onload = () => resolve('loaded');
          image.onerror = () => resolve('blocked');
          image.src = ${JSON.stringify(tcp.url)};
        });
      `))
      expect(outcome).toBe('blocked')
      await wait(500)
      expect(tcp.hits()).toBe(0)
    }
    finally {
      await session.close()
      await site.close()
      await tcp.close()
    }
  }, 30_000)

  it('blocks fetch to an IP literal and to a name resolving to it', async () => {
    const env = await environment()
    try {
      const urls = [env.tcp.url, env.tcp.url.replace('127.0.0.1', 'blocked.test')]
      const outcome = await env.page.evaluate<string>(expression(`
        const urls = ${JSON.stringify(urls)};
        return Promise.all(urls.map(async url => {
          try { await fetch(url); return 'ok'; }
          catch { return 'blocked'; }
        }));
      `))
      expect(outcome).toEqual(['blocked', 'blocked'])
      await wait(500)
      expect(env.tcp.hits()).toBe(0)
    }
    finally {
      await env.close()
    }
  }, 30_000)

  it('blocks a navigation following a redirect to an IP literal', async () => {
    const tcp = await blockedTcp()
    const env = await environment('block', (request, response) => {
      if (request.url === '/redirect') {
        response.writeHead(302, { location: tcp.url })
        response.end()
        return
      }
      response.writeHead(200, { 'content-type': 'text/html' })
      response.end('<!doctype html><html><body><a id="blocked-link" href="/redirect">go</a></body></html>')
    }, tcp)
    try {
      await env.page.click('#blocked-link')
      await wait(700)
      expect(tcp.hits()).toBe(0)
      expect(await env.page.content()).not.toContain('PRIVATE-SITE-REACHED')
    }
    finally {
      await env.close()
    }
  }, 30_000)

  it('blocks a WebSocket upgrade to an IP literal', async () => {
    const env = await environment()
    try {
      const outcome = await env.page.evaluate<string>(expression(`
        return new Promise(resolve => {
          const socket = new WebSocket(${JSON.stringify(env.tcp.wsUrl)});
          socket.onopen = () => resolve('open');
          socket.onerror = () => resolve('blocked');
        });
      `))
      expect(outcome).toBe('blocked')
      await wait(500)
      expect(env.tcp.hits()).toBe(0)
    }
    finally {
      await env.close()
    }
  }, 30_000)

  it('blocks a fetch issued by a service worker', async () => {
    const tcp = await blockedTcp()
    const site = await serve((request, response) => {
      if (request.url === '/sw.js') {
        response.writeHead(200, { 'content-type': 'text/javascript' })
        response.end(`self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
self.addEventListener('message', event => {
  fetch(event.data).then(
    () => event.ports[0].postMessage('ok'),
    () => event.ports[0].postMessage('blocked'),
  );
});`)
        return
      }
      response.writeHead(200, { 'content-type': 'text/html' })
      response.end('<!doctype html><html><body>service worker fixture</body></html>')
    })
    const session = await launchBrowser(browserConfig(), undefined, resolver)
    try {
      const page = await session.browser.newPage()
      await page.goto(site.hostUrl('/'), { waitUntil: 'load' })
      const outcome = await page.evaluate<string>(expression(`
        return navigator.serviceWorker.register('/sw.js').then(() => navigator.serviceWorker.ready)
          .then(registration => new Promise(resolve => {
            const channel = new MessageChannel();
            channel.port1.onmessage = event => resolve(event.data);
            registration.active.postMessage(${JSON.stringify(tcp.url)}, [channel.port2]);
          }));
      `))
      expect(outcome).toBe('blocked')
      await wait(500)
      expect(tcp.hits()).toBe(0)
    }
    finally {
      await session.close()
      await site.close()
      await tcp.close()
    }
  }, 30_000)

  // WebRTC STUN/TURN, remote ICE candidates and WebTransport are proved with
  // positive controls in test/browser/webrtc.test.ts.
})
