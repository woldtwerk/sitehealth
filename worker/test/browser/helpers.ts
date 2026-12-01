import type { AddressInfo } from 'node:net'
import type { Config } from '../../src/config.ts'
import type { Resolver } from '../../src/ssrf.ts'
import dgram from 'node:dgram'
import { existsSync } from 'node:fs'
import http from 'node:http'
import net from 'node:net'
import { chromium } from 'playwright'

// localhost is a secure context, so a service worker can be registered on it.
export const allowedHost = 'localhost'
export const chromiumAvailable = existsSync(chromium.executablePath())

/** The page host is allow-listed; every other name and loopback literal is not. */
export const resolver: Resolver = (_hostname, callback) => callback(null, [{ address: '127.0.0.1', family: 4 }])

export function browserConfig(): Config {
  return {
    apiUrl: 'http://api',
    token: 'test-token',
    allowPrivateHosts: new Set([allowedHost]),
    userAgent: 'SitehealthBot/0.1',
    hostConcurrency: 2,
    hostDelayMs: 0,
  }
}

export interface Site {
  hostUrl: (path?: string) => string
  requests: string[]
  close: () => Promise<void>
}

export async function serve(handler: (request: http.IncomingMessage, response: http.ServerResponse) => void): Promise<Site> {
  const requests: string[] = []
  const server = http.createServer((request, response) => {
    requests.push(request.url ?? '/')
    handler(request, response)
  })
  await new Promise<void>(resolve => server.listen(0, '127.0.0.1', resolve))
  const port = (server.address() as AddressInfo).port
  return {
    hostUrl: path => `http://${allowedHost}:${port}${path ?? '/'}`,
    requests,
    close: () => new Promise<void>(resolve => server.close(() => resolve())),
  }
}

export async function blockedTcp(host = '127.0.0.1') {
  const sockets = new Set<net.Socket>()
  let connections = 0
  const server = net.createServer((socket) => {
    connections++
    sockets.add(socket)
    socket.once('close', () => sockets.delete(socket))
    socket.end('HTTP/1.1 200 OK\r\nContent-Length: 19\r\n\r\nPRIVATE-SITE-REACHED')
  })
  await new Promise<void>(resolve => server.listen(0, host, resolve))
  const port = (server.address() as AddressInfo).port
  return {
    port,
    url: `http://${host.includes(':') ? `[${host}]` : host}:${port}/hit`,
    wsUrl: `ws://${host.includes(':') ? `[${host}]` : host}:${port}/hit`,
    hits: () => connections,
    close: async () => {
      for (const socket of sockets) {
        socket.destroy()
      }
      await new Promise<void>(resolve => server.close(() => resolve()))
    },
  }
}

export async function blockedUdp() {
  let packets = 0
  const socket = dgram.createSocket('udp4')
  socket.on('message', () => packets++)
  await new Promise<void>(resolve => socket.bind(0, '127.0.0.1', resolve))
  const port = (socket.address() as AddressInfo).port
  return {
    port,
    stunUrl: `stun:127.0.0.1:${port}`,
    transportUrl: `https://127.0.0.1:${port}/`,
    packets: () => packets,
    close: () => new Promise<void>(resolve => socket.close(() => resolve())),
  }
}

export function wait(ms: number): Promise<void> {
  return new Promise(resolve => setTimeout(resolve, ms))
}
