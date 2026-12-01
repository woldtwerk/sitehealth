import type { Config } from './config.ts'
import type { Resolver } from './ssrf.ts'
import http from 'node:http'
import net, { isIP } from 'node:net'
import { bareHost, isBlockedAddress, makeLookup } from './ssrf.ts'

export interface FilteringProxy {
  port: number
  url: string
  close: () => Promise<void>
}

const HOP_BY_HOP = [
  'connection',
  'keep-alive',
  'proxy-authenticate',
  'proxy-authorization',
  'te',
  'trailer',
  'transfer-encoding',
  'upgrade',
]

// Longer than Lighthouse waits for a page load (45 s), so a quiet WebSocket or
// a slow first byte does not change what an audit sees.
const DEFAULT_IDLE_TIMEOUT_MS = 60_000
const DEFAULT_MAX_CONNECTIONS = 128

export interface ProxyOptions {
  /** Destroy a proxied connection after this long without activity. */
  idleTimeoutMs?: number
  /** Most concurrently proxied connections; further ones get 503. */
  maxConnections?: number
}

interface IdleGuard {
  bump: () => void
  clear: () => void
}

/** Resets on activity; fires once after the connection has been quiet for too long. */
function idleGuard(timeoutMs: number, onIdle: () => void): IdleGuard {
  let timer: NodeJS.Timeout | undefined
  let stopped = false
  return {
    bump: () => {
      if (stopped) {
        return
      }
      if (timer !== undefined) {
        clearTimeout(timer)
      }
      timer = setTimeout(() => {
        stopped = true
        timer = undefined
        onIdle()
      }, timeoutMs)
      timer.unref()
    },
    clear: () => {
      stopped = true
      if (timer !== undefined) {
        clearTimeout(timer)
        timer = undefined
      }
    },
  }
}

/** Remove hop-by-hop and proxy headers; a WebSocket tunnel keeps its handshake pair. */
function cleanHeaders(headers: http.IncomingHttpHeaders, tunnel = false): http.OutgoingHttpHeaders {
  const connection = typeof headers.connection === 'string' ? headers.connection.toLowerCase() : ''
  const removable = new Set([
    ...HOP_BY_HOP.filter(name => !tunnel || (name !== 'connection' && name !== 'upgrade')),
    ...(tunnel ? [] : connection.split(',').map(name => name.trim())),
  ])
  const result: http.OutgoingHttpHeaders = {}
  for (const [name, value] of Object.entries(headers)) {
    if (name.startsWith('proxy-') || removable.has(name.toLowerCase())) {
      continue
    }
    result[name] = value
  }
  return result
}

function authority(text: string): { host: string, port: number } | null {
  const match = /^(?:\[([^\]]+)\]|([^:]+))(?::(\d{1,5}))?$/.exec(text)
  if (!match) {
    return null
  }
  const port = match[3] ? Number(match[3]) : 80
  if (port < 1 || port > 65535) {
    return null
  }
  return { host: match[1] ?? match[2], port }
}

/**
 * An HTTP forward proxy bound to loopback. Every absolute request, CONNECT and
 * upgrade is resolved through the same guard as SiteFetcher, and the checked
 * address is the one we connect to (no second, unchecked DNS lookup).
 */
export async function createProxy(
  config: Config,
  resolver?: Resolver,
  options: ProxyOptions = {},
): Promise<FilteringProxy> {
  const lookup = makeLookup(config.allowPrivateHosts, resolver)
  const idleTimeoutMs = options.idleTimeoutMs ?? DEFAULT_IDLE_TIMEOUT_MS
  const maxConnections = options.maxConnections ?? DEFAULT_MAX_CONNECTIONS
  let activeConnections = 0
  /** Reserves one connection slot; null when the cap is reached. */
  const acquire = (): (() => void) | null => {
    if (activeConnections >= maxConnections) {
      return null
    }
    activeConnections++
    let released = false
    return () => {
      if (!released) {
        released = true
        activeConnections--
      }
    }
  }
  const sockets = new Set<net.Socket>()
  const track = (socket: net.Socket): void => {
    sockets.add(socket)
    socket.once('close', () => sockets.delete(socket))
    // A peer can reset at any point, including while a lookup or a response is
    // pending, before a handler specific to that stage is attached.
    socket.on('error', () => socket.destroy())
  }

  const badGateway = (response: http.ServerResponse): void => {
    if (!response.headersSent && !response.destroyed) {
      try {
        response.writeHead(502, { 'content-length': '0' })
        response.end()
      }
      catch {
        response.destroy()
      }
      return
    }
    response.destroy()
  }

  /** Returns the address to connect to, or null when the target is blocked. */
  const addressFor = (hostname: string): Promise<string | null> => {
    const host = bareHost(hostname).toLowerCase()
    if (isIP(host) !== 0) {
      return Promise.resolve(
        config.allowPrivateHosts.has(host) || !isBlockedAddress(host) ? host : null,
      )
    }
    return new Promise((resolve) => {
      lookup(host, { all: true }, (error, addresses) => {
        if (error !== null || !Array.isArray(addresses) || addresses.length === 0) {
          resolve(null)
          return
        }
        resolve(addresses[0].address)
      })
    })
  }

  const guardUrl = async (target: string): Promise<{ address: string, port: number, host: string, path: string } | null> => {
    let url: URL
    try {
      url = new URL(target, 'http://proxy.invalid')
    }
    catch {
      return null
    }
    if (url.protocol !== 'http:' || url.username || url.password) {
      return null
    }
    const address = await addressFor(url.hostname)
    return address === null
      ? null
      : { address, port: Number(url.port || 80), host: url.host, path: `${url.pathname}${url.search}` }
  }

  const server = http.createServer()
  server.on('connection', track)

  server.on('request', (request, response) => {
    void (async () => {
      const release = acquire()
      if (release === null) {
        response.writeHead(503, { 'content-length': '0', 'connection': 'close' }).end()
        return
      }

      let upstream: http.ClientRequest | undefined
      let settled = false
      const idle = idleGuard(idleTimeoutMs, () => {
        upstream?.destroy()
        if (!response.headersSent && !response.destroyed) {
          try {
            response.writeHead(504, { 'content-length': '0', 'connection': 'close' })
            response.end()
            return
          }
          catch {
            // The socket went away underneath us; fall through to a hard destroy.
          }
        }
        response.destroy()
      })
      const settle = (): void => {
        if (settled) {
          return
        }
        settled = true
        idle.clear()
        release()
      }
      idle.bump()
      response.once('close', settle)

      const target = await guardUrl(request.url ?? '')
      if (settled || response.destroyed) {
        return
      }
      if (target === null) {
        response.writeHead(403).end()
        return
      }
      const headers = cleanHeaders(request.headers)
      headers.host = target.host
      upstream = http.request({
        host: target.address,
        port: target.port,
        method: request.method,
        path: target.path,
        headers,
        agent: false,
      })
      upstream.on('socket', socket => track(socket))
      upstream.on('response', (incoming) => {
        idle.bump()
        try {
          response.writeHead(incoming.statusCode ?? 502, cleanHeaders(incoming.headers))
          incoming.pipe(response)
          incoming.on('data', idle.bump)
        }
        catch {
          incoming.resume()
          badGateway(response)
        }
      })
      upstream.on('error', () => badGateway(response))
      response.on('close', () => upstream?.destroy())
      request.pipe(upstream)
      request.on('data', idle.bump)
    })()
  })

  server.on('upgrade', (request, client, head) => {
    void (async () => {
      const release = acquire()
      if (release === null) {
        client.end('HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n')
        return
      }

      let upstream: http.ClientRequest | undefined
      let tunnel: net.Socket | undefined
      let settled = false
      const idle = idleGuard(idleTimeoutMs, () => {
        upstream?.destroy()
        tunnel?.destroy()
        client.destroy()
      })
      const settle = (): void => {
        if (settled) {
          return
        }
        settled = true
        idle.clear()
        release()
      }
      idle.bump()
      client.once('close', () => {
        upstream?.destroy()
        tunnel?.destroy()
        settle()
      })

      const target = await guardUrl(request.url ?? '')
      if (settled || client.destroyed) {
        return
      }
      if (target === null) {
        client.end('HTTP/1.1 403 Forbidden\r\n\r\n')
        return
      }
      const headers = cleanHeaders(request.headers, true)
      headers.host = target.host
      upstream = http.request({
        host: target.address,
        port: target.port,
        method: request.method,
        path: target.path,
        headers,
        agent: false,
      })
      // Node's agent otherwise replaces Connection with keep-alive.
      upstream.setHeader('connection', 'Upgrade')
      upstream.on('socket', socket => track(socket))
      upstream.on('upgrade', (incoming, socket, responseHead) => {
        tunnel = socket
        track(socket)
        if (client.destroyed) {
          socket.destroy()
          return
        }
        client.write(`HTTP/1.1 ${incoming.statusCode} ${incoming.statusMessage}\r\n`)
        for (const [name, value] of Object.entries(cleanHeaders(incoming.headers, true))) {
          if (Array.isArray(value)) {
            for (const item of value) {
              client.write(`${name}: ${item}\r\n`)
            }
          }
          else if (value !== undefined) {
            client.write(`${name}: ${value}\r\n`)
          }
        }
        client.write('\r\n')
        if (responseHead.length > 0) {
          client.write(responseHead)
        }
        if (head.length > 0) {
          socket.write(head)
        }
        socket.pipe(client)
        client.pipe(socket)
        socket.on('data', idle.bump)
        client.on('data', idle.bump)
      })
      upstream.on('response', (incoming) => {
        // An upstream that answers the upgrade with a normal response leaves
        // the client waiting for 101 forever unless we finish the handshake.
        incoming.resume()
        client.end(`HTTP/1.1 ${incoming.statusCode ?? 502} ${incoming.statusMessage ?? ''}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n`)
      })
      upstream.on('error', () => client.destroy())
      upstream.end()
    })()
  })

  server.on('connect', (request, client, head) => {
    void (async () => {
      const release = acquire()
      if (release === null) {
        client.end('HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n')
        return
      }

      let upstream: net.Socket | undefined
      let settled = false
      const idle = idleGuard(idleTimeoutMs, () => {
        upstream?.destroy()
        client.destroy()
      })
      const settle = (): void => {
        if (settled) {
          return
        }
        settled = true
        idle.clear()
        release()
      }
      idle.bump()
      client.once('close', () => {
        upstream?.destroy()
        settle()
      })

      const target = authority(request.url ?? '')
      const address = target === null ? null : await addressFor(target.host)
      if (settled || client.destroyed) {
        return
      }
      if (target === null || address === null) {
        client.end('HTTP/1.1 403 Forbidden\r\n\r\n')
        return
      }
      const socket = net.connect({ host: address, port: target.port })
      upstream = socket
      track(socket)
      socket.on('connect', () => {
        if (client.destroyed) {
          socket.destroy()
          return
        }
        client.write('HTTP/1.1 200 Connection Established\r\n\r\n')
        if (head.length > 0) {
          socket.write(head)
        }
        client.pipe(socket)
        socket.pipe(client)
        client.on('data', idle.bump)
        socket.on('data', idle.bump)
      })
      socket.on('error', () => client.destroy())
    })()
  })

  await new Promise<void>((resolve, reject) => {
    server.once('error', reject)
    server.listen(0, '127.0.0.1', () => {
      server.off('error', reject)
      resolve()
    })
  })

  let closed = false
  const port = (server.address() as net.AddressInfo).port
  return {
    port,
    url: `http://127.0.0.1:${port}`,
    close: () => {
      if (closed) {
        return Promise.resolve()
      }
      closed = true
      for (const socket of sockets) {
        socket.destroy()
      }
      return new Promise<void>(resolve => server.close(() => resolve()))
    },
  }
}
