import type { AddressInfo } from 'node:net'
import http from 'node:http'
import net from 'node:net'
import { describe, expect, it } from 'vitest'
import { createProxy } from '../src/proxy.ts'
import { testConfig } from './helpers.ts'

function get(port: number, target: string): Promise<number | string> {
  return new Promise((resolve) => {
    let done = false
    const finish = (value: number | string): void => {
      if (!done) {
        done = true
        resolve(value)
      }
    }
    const onUncaught = (): void => finish('uncaught')
    process.once('uncaughtException', onUncaught)
    const req = http.request({ host: '127.0.0.1', port, method: 'GET', path: target }, (response) => {
      finish(response.statusCode ?? 0)
      response.resume()
    })
    req.on('error', error => finish(`error: ${error.message}`))
    req.end()
    setTimeout(finish, 1000, 'timeout').unref()
    // The listener is only a probe: if the proxy crashes, the test sees it.
    setTimeout(() => process.off('uncaughtException', onUncaught), 1100).unref()
  })
}

describe('proxy robustness', () => {
  it('does not throw when a client resets a socket while DNS is pending', async () => {
    const proxy = await createProxy(testConfig({ allowPrivateHosts: new Set() }))
    try {
      for (let index = 0; index < 10; index++) {
        const socket = net.connect(proxy.port, '127.0.0.1')
        await new Promise<void>(resolve => socket.once('connect', resolve))
        socket.write('GET http://unresolved-name.test/ HTTP/1.1\r\nHost: unresolved-name.test\r\n\r\n')
        socket.resetAndDestroy()
      }
      await new Promise(resolve => setTimeout(resolve, 100))
    }
    finally {
      await proxy.close()
    }
  })

  it('does not throw when a client resets a socket during a 403 response', async () => {
    const proxy = await createProxy(testConfig({ allowPrivateHosts: new Set() }))
    try {
      for (let index = 0; index < 10; index++) {
        const socket = net.connect(proxy.port, '127.0.0.1')
        await new Promise<void>(resolve => socket.once('connect', resolve))
        socket.write('CONNECT 127.0.0.1:9 HTTP/1.1\r\nHost: 127.0.0.1:9\r\n\r\n')
        socket.resetAndDestroy()
      }
      await new Promise(resolve => setTimeout(resolve, 100))
    }
    finally {
      await proxy.close()
    }
  })

  it('does not throw when an upgrade client resets the connection', async () => {
    const proxy = await createProxy(testConfig())
    try {
      for (let index = 0; index < 10; index++) {
        const socket = net.connect(proxy.port, '127.0.0.1')
        await new Promise<void>(resolve => socket.once('connect', resolve))
        socket.write('GET http://127.0.0.1:9/ HTTP/1.1\r\nHost: 127.0.0.1:9\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n\r\n')
        socket.resetAndDestroy()
      }
      await new Promise(resolve => setTimeout(resolve, 100))
    }
    finally {
      await proxy.close()
    }
  })

  it('fails one request only when an upstream sends an invalid status line', async () => {
    const server = net.createServer(socket => socket.end('HTTP/1.1 099 Weird\r\nContent-Length: 0\r\n\r\n'))
    await new Promise<void>(resolve => server.listen(0, '127.0.0.1', resolve))
    const port = (server.address() as AddressInfo).port
    const proxy = await createProxy(testConfig({ allowPrivateHosts: new Set(['127.0.0.1']) }))
    try {
      expect(await get(proxy.port, `http://127.0.0.1:${port}/`)).toBe(502)
      // The next request must still be handled; the process survived the bad status.
      expect(await get(proxy.port, 'http://127.0.0.1:1/')).toBe(502)
    }
    finally {
      await proxy.close()
      server.close()
    }
  }, 8000)

  it('ends an upgrade request whose upstream answers with a normal response', async () => {
    const server = net.createServer((socket) => {
      socket.end('HTTP/1.1 204 No Content\r\nContent-Length: 0\r\nConnection: close\r\n\r\n')
    })
    await new Promise<void>(resolve => server.listen(0, '127.0.0.1', resolve))
    const port = (server.address() as AddressInfo).port
    const proxy = await createProxy(testConfig({ allowPrivateHosts: new Set(['127.0.0.1']) }))
    try {
      const status = await new Promise<number | string>((resolve) => {
        const req = http.request({
          host: '127.0.0.1',
          port: proxy.port,
          method: 'GET',
          path: `http://127.0.0.1:${port}/ws`,
          headers: { connection: 'Upgrade', upgrade: 'websocket' },
        })
        req.on('response', response => resolve(response.statusCode ?? 0))
        req.on('upgrade', response => resolve(response.statusCode ?? 0))
        req.on('error', error => resolve(`error: ${error.message}`))
        req.end()
        setTimeout(resolve, 1000, 'timeout')
      })
      expect(status).toBe(204)
    }
    finally {
      await proxy.close()
      server.close()
    }
  }, 8000)
})
