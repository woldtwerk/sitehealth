import type { AddressInfo } from 'node:net'
import type { LookupAddress, Resolver } from '../src/ssrf.ts'
import http from 'node:http'
import net from 'node:net'
import { describe, expect, it } from 'vitest'
import { createProxy } from '../src/proxy.ts'
import { startFixture, testConfig } from './helpers.ts'

function request(proxyPort: number, target: string, headers?: http.OutgoingHttpHeaders): Promise<{ status: number, body: string }> {
  return new Promise((resolve, reject) => {
    const req = http.request({
      host: '127.0.0.1',
      port: proxyPort,
      method: 'GET',
      path: target,
      headers,
    }, (response) => {
      const parts: Buffer[] = []
      response.on('data', (part: Buffer) => parts.push(part))
      response.on('end', () => resolve({ status: response.statusCode ?? 0, body: Buffer.concat(parts).toString() }))
    })
    req.on('error', reject)
    req.end()
  })
}

function connect(proxyPort: number, target: string): Promise<number> {
  return new Promise((resolve, reject) => {
    const req = http.request({ host: '127.0.0.1', port: proxyPort, method: 'CONNECT', path: target })
    req.on('connect', (response) => {
      response.socket.destroy()
      resolve(response.statusCode ?? 0)
    })
    req.on('response', response => resolve(response.statusCode ?? 0))
    req.on('error', reject)
    req.end()
  })
}

function websocket(proxyPort: number, target: string): Promise<number> {
  return new Promise((resolve, reject) => {
    const req = http.request({
      host: '127.0.0.1',
      port: proxyPort,
      method: 'GET',
      path: target,
      headers: {
        'connection': 'Upgrade',
        'upgrade': 'websocket',
        'sec-websocket-key': 'dGhlIHNhbXBsZSBub25jZQ==',
        'sec-websocket-version': '13',
      },
    })
    req.on('upgrade', (response) => {
      response.socket.destroy()
      resolve(response.statusCode ?? 0)
    })
    req.on('response', response => resolve(response.statusCode ?? 0))
    req.on('error', reject)
    req.end()
  })
}

describe('filtering proxy', () => {
  it('forwards absolute HTTP requests to an allowed address', async () => {
    const site = await startFixture((_request, response) => response.end('allowed'))
    const proxy = await createProxy(testConfig())
    try {
      const result = await request(proxy.port, `${site.origin}/x`)
      expect(result).toEqual({ status: 200, body: 'allowed' })
      expect(site.requests).toEqual([{ method: 'GET', path: '/x' }])
    }
    finally {
      await proxy.close()
      await site.close()
    }
  })

  it('blocks IPv4 and IPv6 literals outside the allow list', async () => {
    const site = await startFixture((_request, response) => response.end('private'))
    const proxy = await createProxy(testConfig({ allowPrivateHosts: new Set() }))
    try {
      expect((await request(proxy.port, `${site.origin}/`)).status).toBe(403)
      expect((await request(proxy.port, 'http://[::1]:8080/')).status).toBe(403)
      expect((await request(proxy.port, 'http://169.254.169.254/')).status).toBe(403)
      expect(site.requests).toEqual([])
    }
    finally {
      await proxy.close()
      await site.close()
    }
  })

  it('guards DNS names with the shared lookup and honours the allow list', async () => {
    const site = await startFixture((_request, response) => response.end('name'))
    const addresses: LookupAddress[] = [{ address: '127.0.0.1', family: 4 }]
    const resolver: Resolver = (_hostname, callback) => callback(null, addresses)
    const blocked = await createProxy(testConfig({ allowPrivateHosts: new Set() }), resolver)
    const allowed = await createProxy(testConfig({ allowPrivateHosts: new Set(['allowed.test']) }), resolver)
    try {
      expect((await request(blocked.port, `http://blocked.test:${(site.origin.match(/:(\d+)$/) ?? [])[1]}/`)).status).toBe(403)
      const url = `http://allowed.test:${(site.origin.match(/:(\d+)$/) ?? [])[1]}/`
      expect((await request(allowed.port, url)).status).toBe(200)
      expect(site.requests.length).toBe(1)
    }
    finally {
      await blocked.close()
      await allowed.close()
      await site.close()
    }
  })

  it('rejects user info and non-http absolute URLs', async () => {
    const proxy = await createProxy(testConfig())
    try {
      expect((await request(proxy.port, 'http://user@127.0.0.1:8080/')).status).toBe(403)
      expect((await request(proxy.port, 'https://127.0.0.1:8080/')).status).toBe(403)
      expect((await request(proxy.port, '/relative')).status).toBe(403)
    }
    finally {
      await proxy.close()
    }
  })

  it('guards CONNECT tunnels', async () => {
    const target = await startFixture((_request, response) => response.end())
    const port = (target.origin.match(/:(\d+)$/) ?? [])[1]
    const open = await createProxy(testConfig())
    const closed = await createProxy(testConfig({ allowPrivateHosts: new Set() }))
    try {
      expect(await connect(open.port, `127.0.0.1:${port}`)).toBe(200)
      expect(await connect(closed.port, `127.0.0.1:${port}`)).toBe(403)
    }
    finally {
      await open.close()
      await closed.close()
      await target.close()
    }
  })

  it('guards WebSocket upgrades', async () => {
    const sockets = new Set<net.Socket>()
    const server = net.createServer((socket) => {
      sockets.add(socket)
      socket.once('close', () => sockets.delete(socket))
      socket.write('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\r\n')
    })
    await new Promise<void>(resolve => server.listen(0, '127.0.0.1', resolve))
    const port = String((server.address() as AddressInfo).port)
    const open = await createProxy(testConfig())
    const closed = await createProxy(testConfig({ allowPrivateHosts: new Set() }))
    try {
      expect(await websocket(open.port, `http://127.0.0.1:${port}/ws`)).toBe(101)
      expect(await websocket(closed.port, `http://127.0.0.1:${port}/ws`)).toBe(403)
    }
    finally {
      await open.close()
      await closed.close()
      for (const socket of sockets) {
        socket.destroy()
      }
      await new Promise<void>(resolve => server.close(() => resolve()))
    }
  })

  it('closes tracked sockets on close', async () => {
    const target = await startFixture((_request, response) => response.end('slow'))
    const proxy = await createProxy(testConfig())
    const connection = net.connect(proxy.port, '127.0.0.1')
    await new Promise<void>(resolve => connection.once('connect', resolve))
    const closed = new Promise<void>(resolve => connection.once('close', () => resolve()))
    await proxy.close()
    await closed
    await target.close()
  })
})
