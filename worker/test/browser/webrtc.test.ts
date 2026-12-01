import type http from 'node:http'
import type net from 'node:net'
import dgram from 'node:dgram'
import { chromium } from 'playwright'
import { describe, expect, it } from 'vitest'
import { launchBrowser } from '../../src/browser.ts'
import { createProxy } from '../../src/proxy.ts'
import { blockedTcp, browserConfig, chromiumAvailable, resolver, serve, wait } from './helpers.ts'

/** No DOM types in the worker: page code is passed as strings. */
const expression = (body: string): string => `(() => { ${body} })()`

interface UdpTarget {
  port: number
  packets: () => number
  close: () => Promise<void>
}

async function udpTarget(): Promise<UdpTarget> {
  const socket = dgram.createSocket('udp4')
  let packets = 0
  socket.on('message', () => packets++)
  await new Promise<void>(resolve => socket.bind(0, '127.0.0.1', resolve))
  const port = (socket.address() as net.AddressInfo).port
  return { port, packets: () => packets, close: () => new Promise<void>(resolve => socket.close(() => resolve())) }
}

interface Control {
  page: import('playwright').Page
  close: () => Promise<void>
}

/** Plain Chromium: no proxy, no hardening flags. Proves each probe generates traffic. */
async function plainBrowser(handler: (request: http.IncomingMessage, response: http.ServerResponse) => void): Promise<Control> {
  const site = await serve(handler)
  const browser = await chromium.launch({ headless: true })
  try {
    const page = await browser.newPage()
    await page.goto(site.hostUrl('/'), { waitUntil: 'load' })
    return {
      page,
      close: async () => {
        await browser.close()
        await site.close()
      },
    }
  }
  catch (error) {
    await browser.close()
    await site.close()
    throw error
  }
}

/** Same proxy as production, but without the WebRTC policy: isolates the flag. */
async function proxyOnlyBrowser(
  handler: (request: http.IncomingMessage, response: http.ServerResponse) => void,
): Promise<Control> {
  const site = await serve(handler)
  const proxy = await createProxy(browserConfig(), resolver)
  const browser = await chromium.launch({
    headless: true,
    args: [`--proxy-server=${proxy.url}`, '--proxy-bypass-list=<-loopback>', '--disable-quic'],
  })
  try {
    const page = await browser.newPage()
    await page.goto(site.hostUrl('/'), { waitUntil: 'load' })
    return {
      page,
      close: async () => {
        await browser.close()
        await proxy.close()
        await site.close()
      },
    }
  }
  catch (error) {
    await browser.close()
    await proxy.close()
    await site.close()
    throw error
  }
}

interface Protected {
  page: import('playwright').Page
  close: () => Promise<void>
}

async function protectedBrowser(
  handler: (request: http.IncomingMessage, response: http.ServerResponse) => void,
): Promise<Protected> {
  const site = await serve(handler)
  const session = await launchBrowser(browserConfig(), undefined, resolver)
  try {
    const page = await session.browser.newPage()
    await page.goto(site.hostUrl('/'), { waitUntil: 'load' })
    return {
      page,
      close: async () => {
        await session.close()
        await site.close()
      },
    }
  }
  catch (error) {
    await session.close()
    await site.close()
    throw error
  }
}

function page(_request: http.IncomingMessage, response: http.ServerResponse): void {
  response.writeHead(200, { 'content-type': 'text/html' })
  response.end('<!doctype html><html><body>WebRTC probe</body></html>')
}

async function stunOrTurn(iceServer: string): Promise<string> {
  return expression(`
    return (async () => {
      const pc = new RTCPeerConnection({ iceServers: [${iceServer}] });
      pc.createDataChannel('d');
      await pc.setLocalDescription();
      return 'started';
    })();
  `)
}

async function remoteCandidate(candidate: string): Promise<string> {
  return expression(`
    return (async () => {
      const pc = new RTCPeerConnection();
      pc.createDataChannel('d');
      const offer = await pc.createOffer();
      await pc.setLocalDescription(offer);
      // Use our own offer as the remote description with the roles reversed.
      // The remote candidate then produces ICE connectivity checks to it.
      const answer = pc.localDescription.sdp.replace(/^a=candidate:.*\\r?\\n/gm, '')
        + 'a=setup:active\\r\\n';
      await pc.setRemoteDescription({ type: 'answer', sdp: answer });
      await pc.addIceCandidate(${candidate});
      await new Promise(r => setTimeout(r, 300));
      return pc.iceConnectionState;
    })();
  `)
}

describe.skipIf(!chromiumAvailable)('webRTC and WebTransport traffic', () => {
  it('sTUN over UDP: control sends packets, hardened browser sends none', async () => {
    const udp = await udpTarget()
    try {
      const initiate = await stunOrTurn(`{ urls: 'stun:127.0.0.1:${udp.port}' }`)
      const control = await plainBrowser(page)
      try {
        expect(await control.page.evaluate<string>(initiate)).toBe('started')
        await wait(1500)
        expect(udp.packets(), 'control must produce UDP').toBeGreaterThan(0)
      }
      finally {
        await control.close()
      }
      const baseline = udp.packets()
      const hardened = await protectedBrowser(page)
      try {
        await hardened.page.evaluate<string>(initiate)
        await wait(1500)
        expect(udp.packets() - baseline, 'hardened browser must not produce UDP').toBe(0)
      }
      finally {
        await hardened.close()
      }
    }
    finally {
      await udp.close()
    }
  }, 30_000)

  it('the WebRTC policy flag, not just the proxy, stops STUN over UDP', async () => {
    const udp = await udpTarget()
    try {
      const initiate = await stunOrTurn(`{ urls: 'stun:127.0.0.1:${udp.port}' }`)
      const proxied = await proxyOnlyBrowser(page)
      try {
        await proxied.page.evaluate<string>(initiate)
        await wait(1500)
        expect(udp.packets(), 'proxy alone does not stop WebRTC UDP').toBeGreaterThan(0)
      }
      finally {
        await proxied.close()
      }
      const baseline = udp.packets()
      const hardened = await protectedBrowser(page)
      try {
        await hardened.page.evaluate<string>(initiate)
        await wait(1500)
        expect(udp.packets() - baseline, 'the policy flag stops WebRTC UDP').toBe(0)
      }
      finally {
        await hardened.close()
      }
    }
    finally {
      await udp.close()
    }
  }, 30_000)

  it('tURN over UDP: control sends packets, hardened browser sends none', async () => {
    const udp = await udpTarget()
    try {
      const initiate = await stunOrTurn(
        `{ urls: 'turn:127.0.0.1:${udp.port}', username: 'u', credential: 'p' }`,
      )
      const control = await plainBrowser(page)
      try {
        await control.page.evaluate<string>(initiate)
        await wait(1500)
        expect(udp.packets(), 'control must produce UDP').toBeGreaterThan(0)
      }
      finally {
        await control.close()
      }
      const baseline = udp.packets()
      const hardened = await protectedBrowser(page)
      try {
        await hardened.page.evaluate<string>(initiate)
        await wait(1500)
        expect(udp.packets() - baseline, 'hardened browser must not produce UDP').toBe(0)
      }
      finally {
        await hardened.close()
      }
    }
    finally {
      await udp.close()
    }
  }, 30_000)

  it.each(['turn:127.0.0.1:%PORT%?transport=tcp', 'turns:127.0.0.1:%PORT%'])(
    'tURN over TCP (%s): control connects, hardened browser does not',
    async (pattern) => {
      const tcp = await blockedTcp()
      try {
        const initiate = await stunOrTurn(
          `{ urls: ${JSON.stringify(pattern.replace('%PORT%', String(tcp.port)))}, username: 'u', credential: 'p' }`,
        )
        const control = await plainBrowser(page)
        try {
          await control.page.evaluate<string>(initiate)
          await wait(1500)
          expect(tcp.hits(), 'control must connect over TCP').toBeGreaterThan(0)
        }
        finally {
          await control.close()
        }
        const baseline = tcp.hits()
        const hardened = await protectedBrowser(page)
        try {
          await hardened.page.evaluate<string>(initiate)
          await wait(1500)
          expect(tcp.hits() - baseline, 'hardened browser must not connect over TCP').toBe(0)
        }
        finally {
          await hardened.close()
        }
      }
      finally {
        await tcp.close()
      }
    },
    30_000,
  )

  it.each([
    ['udp', 'candidate:1 1 UDP 2130706431 127.0.0.1 %UDP% typ host'],
    ['tcp', 'candidate:1 1 TCP 2128609279 127.0.0.1 %TCP% typ host tcptype passive'],
  ])('remote ICE candidate over %s: control connects, hardened browser does not', async (kind, template) => {
    const udp = await udpTarget()
    const tcp = await blockedTcp()
    try {
      const candidate = JSON.stringify({
        candidate: template.replace('%UDP%', String(udp.port)).replace('%TCP%', String(tcp.port)),
        sdpMid: '0',
        sdpMLineIndex: 0,
      })
      const initiate = await remoteCandidate(candidate)
      const control = await plainBrowser(page)
      try {
        await control.page.evaluate<string>(initiate)
        await wait(1500)
        if (kind === 'udp') {
          expect(udp.packets(), 'control must produce UDP').toBeGreaterThan(0)
        }
        else {
          expect(tcp.hits(), 'control must connect over TCP').toBeGreaterThan(0)
        }
      }
      finally {
        await control.close()
      }
      const baselineUdp = udp.packets()
      const baselineTcp = tcp.hits()
      const hardened = await protectedBrowser(page)
      try {
        await hardened.page.evaluate<string>(initiate)
        await wait(1500)
        expect(udp.packets() - baselineUdp, 'hardened browser must not produce UDP').toBe(0)
        expect(tcp.hits() - baselineTcp, 'hardened browser must not connect over TCP').toBe(0)
      }
      finally {
        await hardened.close()
      }
    }
    finally {
      await tcp.close()
      await udp.close()
    }
  }, 30_000)

  it('webTransport over UDP: control sends packets, hardened browser sends none', async () => {
    const udp = await udpTarget()
    try {
      const initiate = expression(`
        return (async () => {
          try { await new WebTransport('https://127.0.0.1:${udp.port}/').ready; return 'ready'; }
          catch { return 'failed'; }
        })();
      `)
      const control = await plainBrowser(page)
      try {
        await control.page.evaluate<string>(initiate)
        await wait(1500)
        expect(udp.packets(), 'control must produce UDP').toBeGreaterThan(0)
      }
      finally {
        await control.close()
      }
      const baseline = udp.packets()
      const hardened = await protectedBrowser(page)
      try {
        await hardened.page.evaluate<string>(initiate)
        await wait(1500)
        expect(udp.packets() - baseline, 'hardened browser must not produce UDP').toBe(0)
      }
      finally {
        await hardened.close()
      }
    }
    finally {
      await udp.close()
    }
  }, 30_000)
})
