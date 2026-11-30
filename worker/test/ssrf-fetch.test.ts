import type { AddressInfo } from 'node:net'
import http from 'node:http'
import { describe, expect, it } from 'vitest'
import { SiteFetcher } from '../src/http.ts'
import { startFixture, testConfig } from './helpers.ts'

async function startV6(host: string) {
  let hits = 0
  const server = http.createServer((_request, response) => {
    hits++
    response.writeHead(200, { 'content-type': 'text/html' })
    response.end('<html>private</html>')
  })
  await new Promise<void>((resolve, reject) => {
    server.once('error', reject)
    server.listen(0, host, () => {
      server.off('error', reject)
      resolve()
    })
  })
  const port = (server.address() as AddressInfo).port
  return {
    origin: `http://[${host}]:${port}`,
    hits: () => hits,
    close: () => new Promise<void>(resolve => server.close(() => resolve())),
  }
}

describe('iPv6 literals never reach the network', () => {
  for (const host of ['::1', '::ffff:127.0.0.1']) {
    it(`blocks a direct ${host} URL with an empty allow-list`, async () => {
      const privateSite = await startV6(host)
      try {
        const fetcher = new SiteFetcher(testConfig({ allowPrivateHosts: new Set() }))
        await expect(fetcher.fetch(`${privateSite.origin}/`)).rejects.toThrow('Blocked address')
        expect(privateSite.hits()).toBe(0)
      }
      finally {
        await privateSite.close()
      }
    })

    it(`blocks a redirect to ${host} with an empty allow-list`, async () => {
      const privateSite = await startV6(host)
      const redirector = await startFixture((_request, response) => {
        response.writeHead(302, { location: `${privateSite.origin}/` })
        response.end()
      })
      try {
        const fetcher = new SiteFetcher(testConfig({ allowPrivateHosts: new Set() }))
        await expect(fetcher.fetch(`${redirector.origin}/`)).rejects.toThrow('Blocked address')
        expect(privateSite.hits()).toBe(0)
      }
      finally {
        await redirector.close()
        await privateSite.close()
      }
    })
  }
})
