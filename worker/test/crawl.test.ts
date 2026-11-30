import type http from 'node:http'
import type { InFlight } from './helpers.ts'
import { readFile } from 'node:fs/promises'
import { gzipSync } from 'node:zlib'
import { describe, expect, it } from 'vitest'
import { crawl } from '../src/crawl.ts'
import { SiteFetcher } from '../src/http.ts'
import { fakeFetcher, project, startFixture, testConfig } from './helpers.ts'

function send(response: http.ServerResponse, status: number, type: string, body: string): void {
  response.writeHead(status, { 'content-type': type })
  response.end(body)
}

function page(body: string): string {
  return `<!doctype html><html><body>${body}</body></html>`
}

describe('crawl', () => {
  it('uses sitemaps, robots and patterns, and stores broken internal and external links', async () => {
    const external = await startFixture((_request, response) => {
      send(response, 404, 'text/html', 'gone')
    })
    const fixture = await startFixture((request, response) => {
      const path = request.url ?? '/'
      const origin = `http://${request.headers.host}`
      if (path === '/robots.txt') {
        send(response, 200, 'text/plain', `User-agent: *\nDisallow: /private\nSitemap: ${origin}/sitemap.xml\n`)
      }
      else if (path === '/sitemap.xml') {
        send(response, 200, 'application/xml', `<?xml version="1.0"?><urlset>${['/a', '/b', '/private']
          .map(entry => `<url><loc>${origin}${entry}</loc></url>`)
          .join('')}</urlset>`)
      }
      else if (path === '/') {
        send(response, 200, 'text/html', page('<a href="/a">a</a><a href="/b">b</a><a href="/private">private</a>'))
      }
      else if (path === '/a') {
        send(response, 200, 'text/html', page(`<a href="/broken">broken</a><a href="${external.origin}/x">outside</a>`))
      }
      else if (path === '/b') {
        send(response, 200, 'text/plain', 'not html')
      }
      else {
        send(response, 404, 'text/html', 'gone')
      }
    })
    try {
      const config = testConfig()
      const result = await crawl(
        project(fixture.origin, { includePatterns: ['/a'], excludePatterns: ['/private'] }),
        new SiteFetcher(config),
        config,
        new AbortController().signal,
      )
      expect(result.pages).toEqual([`${fixture.origin}/a`])
      expect(result.brokenLinks).toEqual([
        { source: `${fixture.origin}/a`, target: `${fixture.origin}/broken`, httpStatus: 404, error: '' },
        { source: `${fixture.origin}/a`, target: `${external.origin}/x`, httpStatus: 404, error: '' },
      ])
      expect(fixture.requests.some(entry => entry.path === '/private')).toBe(false)
      expect(fixture.requests.some(entry => entry.path === '/sitemap.xml')).toBe(true)
    }
    finally {
      await fixture.close()
      await external.close()
    }
  })

  it('stops at the page limit', async () => {
    const fixture = await startFixture((request, response) => {
      const path = request.url ?? '/'
      const origin = `http://${request.headers.host}`
      if (path === '/robots.txt') {
        send(response, 404, 'text/plain', 'none')
      }
      else if (path === '/sitemap.xml') {
        send(response, 200, 'application/xml', `<?xml version="1.0"?><urlset>${[1, 2, 3, 4, 5]
          .map(number => `<url><loc>${origin}/p${number}</loc></url>`)
          .join('')}</urlset>`)
      }
      else {
        send(response, 200, 'text/html', page('hello'))
      }
    })
    try {
      const config = testConfig()
      const result = await crawl(project(fixture.origin, { pageLimit: 2 }), new SiteFetcher(config), config, new AbortController().signal)
      expect(result.pages).toHaveLength(2)
      expect(result.pages[0]).toBe(`${fixture.origin}/`)
    }
    finally {
      await fixture.close()
    }
  })

  it('follows internal redirects and reports redirects to blocked addresses', async () => {
    const fixture = await startFixture((request, response) => {
      const path = request.url ?? '/'
      if (path === '/robots.txt') {
        send(response, 404, 'text/plain', 'none')
      }
      else if (path === '/') {
        send(response, 200, 'text/html', page('<a href="/redir">r</a><a href="/blocked">b</a>'))
      }
      else if (path === '/redir') {
        response.writeHead(302, { location: '/target' })
        response.end()
      }
      else if (path === '/blocked') {
        response.writeHead(302, { location: 'http://169.254.169.254/' })
        response.end()
      }
      else {
        send(response, 200, 'text/html', page('target'))
      }
    })
    try {
      const config = testConfig()
      const result = await crawl(project(fixture.origin), new SiteFetcher(config), config, new AbortController().signal)
      expect(result.pages).toContain(`${fixture.origin}/target`)
      expect(result.pages).not.toContain(`${fixture.origin}/redir`)
      expect(result.brokenLinks).toEqual([
        { source: `${fixture.origin}/`, target: `${fixture.origin}/blocked`, httpStatus: null, error: 'Blocked address' },
      ])
      expect(fixture.requests.some(entry => entry.path === '/')).toBe(true)
    }
    finally {
      await fixture.close()
    }
  })

  it('fails when the base URL leaves its host', async () => {
    const other = await startFixture((_request, response) => send(response, 200, 'text/html', page('other')))
    const fixture = await startFixture((request, response) => {
      if (request.url === '/robots.txt') {
        send(response, 404, 'text/plain', 'none')
      }
      else {
        response.writeHead(302, { location: `${other.origin}/` })
        response.end()
      }
    })
    try {
      const config = testConfig()
      await expect(crawl(project(fixture.origin), new SiteFetcher(config), config, new AbortController().signal))
        .rejects
        .toThrow(`The base URL redirects to ${other.origin}/. Set that as the base URL.`)
      expect(other.requests).toHaveLength(0)
    }
    finally {
      await fixture.close()
      await other.close()
    }
  })

  it('fails on a non-HTML base URL and on a robots.txt disallow', async () => {
    const plain = await startFixture((request, response) => {
      send(response, 200, request.url === '/robots.txt' ? 'text/plain' : 'text/plain', 'plain')
    })
    const disallowed = await startFixture((request, response) => {
      if (request.url === '/robots.txt') {
        send(response, 200, 'text/plain', 'User-agent: *\nDisallow: /')
      }
      else {
        send(response, 200, 'text/html', page('hello'))
      }
    })
    try {
      const config = testConfig()
      const fetcher = new SiteFetcher(config)
      await expect(crawl(project(plain.origin), fetcher, config, new AbortController().signal))
        .rejects
        .toThrow('The base URL did not return HTML')
      await expect(crawl(project(disallowed.origin), fetcher, config, new AbortController().signal))
        .rejects
        .toThrow('robots.txt disallows the base URL')
    }
    finally {
      await plain.close()
      await disallowed.close()
    }
  })

  it('resolves links against base href', async () => {
    const fixture = await startFixture((request, response) => {
      const path = request.url ?? '/'
      if (path === '/robots.txt') {
        send(response, 404, 'text/plain', 'none')
      }
      else if (path === '/sub/') {
        send(response, 200, 'text/html', page('<base href="/sub/"><a href="x">x</a><area href="/sub/y">'))
      }
      else {
        send(response, 200, 'text/html', page('child'))
      }
    })
    try {
      const config = testConfig()
      const result = await crawl(project(`${fixture.origin}/sub/`), new SiteFetcher(config), config, new AbortController().signal)
      expect(result.pages).toContain(`${fixture.origin}/sub/x`)
      expect(result.pages).toContain(`${fixture.origin}/sub/y`)
    }
    finally {
      await fixture.close()
    }
  })

  it('crawls the accessibility fixture kept for step 4', async () => {
    const html = await readFile(new URL('./fixture/a11y.html', import.meta.url), 'utf8')
    const fixture = await startFixture((request, response) => {
      send(response, request.url === '/robots.txt' ? 404 : 200, request.url === '/robots.txt' ? 'text/plain' : 'text/html', request.url === '/robots.txt' ? 'none' : html)
    })
    try {
      const config = testConfig()
      const result = await crawl(project(fixture.origin), new SiteFetcher(config), config, new AbortController().signal)
      expect(result.pages).toEqual([`${fixture.origin}/`])
    }
    finally {
      await fixture.close()
    }
  })

  it('decompresses gzip sitemaps and enforces the 10 MB decompressed cap', async () => {
    const sitemap = (paths: string[]): string =>
      `<?xml version="1.0"?><urlset>${paths.map(path => `<url><loc>${path}</loc></url>`).join('')}</urlset>`
    const bomb = gzipSync(Buffer.from(sitemap(['/ignored']).padEnd(11 * 1024 * 1024, ' ')))
    const fixture = await startFixture((request, response) => {
      const path = request.url ?? '/'
      const origin = `http://${request.headers.host}`
      if (path === '/robots.txt') {
        send(response, 200, 'text/plain', `User-agent: *\nSitemap: ${origin}/sitemap.xml.gz\nSitemap: ${origin}/bomb.gz\n`)
      }
      else if (path === '/sitemap.xml.gz') {
        response.writeHead(200, { 'content-type': 'application/gzip' })
        response.end(gzipSync(Buffer.from(sitemap([`${origin}/gz1`, `${origin}/gz2`]))))
      }
      else if (path === '/bomb.gz') {
        response.writeHead(200, { 'content-type': 'application/gzip' })
        response.end(bomb)
      }
      else {
        send(response, 200, 'text/html', page('gzip page'))
      }
    })
    try {
      const config = testConfig()
      const result = await crawl(project(fixture.origin), new SiteFetcher(config), config, new AbortController().signal)
      expect(result.pages).toContain(`${fixture.origin}/gz1`)
      expect(result.pages).toContain(`${fixture.origin}/gz2`)
      expect(result.pages).not.toContain(`${fixture.origin}/ignored`)
    }
    finally {
      await fixture.close()
    }
  })

  it('crawls pages concurrently without exceeding the page limit', async () => {
    const inflight: InFlight = { current: 0, peak: 0 }
    const fixture = await startFixture((request, response) => {
      inflight.current++
      inflight.peak = Math.max(inflight.peak, inflight.current)
      setTimeout(() => {
        inflight.current--
        if (request.url === '/robots.txt') {
          send(response, 200, 'text/plain', `User-agent: *\nSitemap: http://${request.headers.host}/sitemap-urls\n`)
        }
        else if (request.url === '/sitemap.xml') {
          send(response, 404, 'text/plain', 'none')
        }
        else if (request.url === '/') {
          send(response, 200, 'text/html', page('base'))
        }
        else if (request.url === '/sitemap-urls') {
          const origin = `http://${request.headers.host}`
          send(response, 200, 'application/xml', `<?xml version="1.0"?><urlset>${Array.from({ length: 30 }, (_, index) =>
            `<url><loc>${origin}/p${index}</loc></url>`).join('')}</urlset>`)
        }
        else {
          send(response, 200, 'text/html', page('page'))
        }
      }, 10)
    })
    try {
      const config = testConfig({ hostConcurrency: 4 })
      const result = await crawl(project(fixture.origin, { pageLimit: 5 }), new SiteFetcher(config), config, new AbortController().signal)
      expect(inflight.peak).toBeGreaterThan(1)
      expect(result.pages).toHaveLength(5)
    }
    finally {
      await fixture.close()
    }
  })

  it('does not report a link whose redirect stops at an excluded same-host URL', async () => {
    const fixture = await startFixture((request, response) => {
      const path = request.url ?? '/'
      if (path === '/robots.txt') {
        send(response, 404, 'text/plain', 'none')
      }
      else if (path === '/') {
        send(response, 200, 'text/html', page('<a href="/only">only</a>'))
      }
      else if (path === '/only') {
        send(response, 200, 'text/html', page('<a href="/hop">hop</a>'))
      }
      else if (path === '/hop') {
        response.writeHead(302, { location: '/excluded' })
        response.end()
      }
      else {
        send(response, 200, 'text/html', page('excluded'))
      }
    })
    try {
      const config = testConfig()
      const result = await crawl(project(fixture.origin, {
        includePatterns: ['/only'],
        excludePatterns: ['/excluded'],
      }), new SiteFetcher(config), config, new AbortController().signal)
      expect(fixture.requests.some(entry => entry.path === '/excluded')).toBe(false)
      expect(result.brokenLinks).toEqual([])
    }
    finally {
      await fixture.close()
    }
  })

  it('lets a link check follow a crawled URL that redirected off host', async () => {
    const other = await startFixture((_request, response) => send(response, 404, 'text/html', 'gone'))
    const fixture = await startFixture((request, response) => {
      const path = request.url ?? '/'
      if (path === '/robots.txt') {
        send(response, 404, 'text/plain', 'none')
      }
      else if (path === '/') {
        send(response, 200, 'text/html', page('<a href="/out">out</a>'))
      }
      else if (path === '/out') {
        response.writeHead(302, { location: `${other.origin}/missing` })
        response.end()
      }
      else {
        send(response, 200, 'text/html', page('page'))
      }
    })
    try {
      const config = testConfig()
      const result = await crawl(project(fixture.origin), new SiteFetcher(config), config, new AbortController().signal)
      expect(result.brokenLinks).toEqual([
        { source: `${fixture.origin}/`, target: `${fixture.origin}/out`, httpStatus: 404, error: '' },
      ])
    }
    finally {
      await fixture.close()
      await other.close()
    }
  })

  it('applies robots.txt of both schemes of a same host', async () => {
    const base = 'https://example.test:8443/'
    const privateUrl = 'http://example.test:8443/private'
    const routes = {
      'https://example.test:8443/robots.txt': { status: 200, contentType: 'text/plain', body: 'User-agent: *\nAllow: /\n' },
      'http://example.test:8443/robots.txt': { status: 200, contentType: 'text/plain', body: 'User-agent: *\nDisallow: /private\n' },
      'https://example.test:8443/': { status: 200, contentType: 'text/html', body: page(`<a href="${privateUrl}">direct</a><a href="/hop">hop</a>`) },
      'https://example.test:8443/hop': { status: 302, location: privateUrl },
      'http://example.test:8443/private': { status: 200, contentType: 'text/html', body: page('private') },
    }
    const calls: string[] = []
    const result = await crawl(project(base), fakeFetcher(routes, calls), testConfig(), new AbortController().signal)
    expect(calls).not.toContain(privateUrl)
    expect(result.pages).not.toContain(privateUrl)
    expect(result.brokenLinks).toEqual([])
  })

  it('requests robots.txt once per origin and treats an unreadable one as disallowed', async () => {
    const down = 'http://example.test:8443/x'
    const routes = {
      'https://example.test:8443/robots.txt': { status: 404, contentType: 'text/plain', body: '' },
      'http://example.test:8443/robots.txt': { status: 500, contentType: 'text/plain', body: '' },
      'https://example.test:8443/': { status: 200, contentType: 'text/html', body: page(`<a href="/a">a</a><a href="/b">b</a><a href="${down}">x</a><a href="${down}y">y</a>`) },
      'https://example.test:8443/a': { status: 200, contentType: 'text/html', body: page('<a href="/missing">m</a>') },
      'https://example.test:8443/b': { status: 200, contentType: 'text/html', body: page('') },
    }
    const calls: string[] = []
    const result = await crawl(project('https://example.test:8443/'), fakeFetcher(routes, calls), testConfig(), new AbortController().signal)
    expect(calls.filter(url => url.endsWith('/robots.txt')).sort()).toEqual([
      'http://example.test:8443/robots.txt',
      'https://example.test:8443/robots.txt',
    ])
    expect(calls).not.toContain(down)
    expect(result.pages).toHaveLength(3)
  })

  it('checks links with a bounded worker pool', async () => {
    const links = Array.from({ length: 24 }, (_, index) => `http://link${index}.test/n`)
    const routes: Record<string, { status: number, contentType: string, body: string }> = {
      'https://example.test/robots.txt': { status: 404, contentType: 'text/plain', body: '' },
      'https://example.test/': { status: 200, contentType: 'text/html', body: page(links.map(link => `<a href="${link}">x</a>`).join('')) },
    }
    for (const link of links) {
      routes[link] = { status: 404, contentType: 'text/html', body: '' }
    }
    const calls: string[] = []
    const inflight: InFlight = { current: 0, peak: 0 }
    const result = await crawl(project('https://example.test/'), fakeFetcher(routes, calls, inflight), testConfig(), new AbortController().signal)
    expect(inflight.peak).toBeGreaterThan(1)
    expect(inflight.peak).toBeLessThanOrEqual(10)
    expect(result.brokenLinks).toHaveLength(24)
  })

  it('emits broken links found after the first 20000 (source, target) pairs', async () => {
    const base = 'https://example.test/'
    const broken = `${base}broken-page`
    const routes: Record<string, { status: number, contentType: string, body: string }> = {
      'https://example.test/robots.txt': { status: 404, contentType: 'text/plain', body: '' },
      'https://example.test/sitemap.xml': { status: 404, contentType: 'text/plain', body: '' },
      'https://example.test/': { status: 200, contentType: 'text/html', body: page(`${Array.from({ length: 21 }, (_, index) => `<a href="/p${index}">p</a>`).join('')}<a href="/broken-page">broken</a>`) },
      'https://example.test/broken-page': { status: 404, contentType: 'text/html', body: '' },
    }
    for (let index = 0; index < 21; index++) {
      const targets = Array.from({ length: 1000 }, (_, target) => `<a href="http://target.test/${index}/${target}">x</a>`).join('')
      routes[`https://example.test/p${index}`] = { status: 200, contentType: 'text/html', body: page(`${targets}<a href="/broken-page">broken</a>`) }
    }
    const calls: string[] = []
    const result = await crawl(project(base, { pageLimit: 30 }), fakeFetcher(routes, calls), testConfig(), new AbortController().signal)
    expect(result.brokenLinks).toContainEqual({
      source: `${base}p20`,
      target: broken,
      httpStatus: 404,
      error: '',
    })
  })

  it('follows an http to https base redirect on the same host', async () => {
    const routes = {
      'http://example.test/robots.txt': { status: 404, contentType: 'text/plain', body: '' },
      'http://example.test/': { status: 302, location: 'https://example.test/' },
      'https://example.test/robots.txt': { status: 200, contentType: 'text/plain', body: 'User-agent: *\nAllow: /\n' },
      'https://example.test/sitemap.xml': { status: 404, contentType: 'text/plain', body: '' },
      'https://example.test/': { status: 200, contentType: 'text/html', body: page('secure page') },
    }
    const calls: string[] = []
    const result = await crawl(project('http://example.test/'), fakeFetcher(routes, calls), testConfig(), new AbortController().signal)
    expect(result.pages).toEqual(['https://example.test/'])
    expect(result.brokenLinks).toEqual([])
  })

  it('does not fetch a redirect final URL twice', async () => {
    const base = 'https://example.test/'
    const final = `${base}final`
    const calls: string[] = []
    // The response reports its final URL, but its hops only name what was
    // actually requested — exactly the case remember() must cover.
    const fetcher = {
      fetch: async (reference: string) => {
        calls.push(reference)
        if (reference.endsWith('/robots.txt') || reference.endsWith('/sitemap.xml')) {
          return { url: reference, status: 404, contentType: 'text/plain', body: '', hops: [reference], stoppedTarget: null }
        }
        if (reference === base) {
          return { url: reference, status: 200, contentType: 'text/html', body: page('<a href="/alias">a</a><a href="/final">f</a>'), hops: [reference], stoppedTarget: null }
        }
        if (reference === `${base}alias`) {
          // SiteFetcher really requests the redirect target as well.
          calls.push(final)
          return { url: final, status: 200, contentType: 'text/html', body: page('final'), hops: [reference], stoppedTarget: null }
        }
        return { url: reference, status: 200, contentType: 'text/html', body: page('final'), hops: [reference], stoppedTarget: null }
      },
    }
    const result = await crawl(project(base), fetcher, testConfig({ hostConcurrency: 1 }), new AbortController().signal)
    expect(calls.filter(url => url === final)).toHaveLength(1)
    expect(result.pages).toContain(final)
    expect(result.brokenLinks).toEqual([])
  })

  it('does not let a failing duplicate overwrite a successful final URL', async () => {
    const base = 'https://example.test/'
    const final = `${base}final`
    const answer = (url: string, status: number, body: string) => ({
      url,
      status,
      contentType: 'text/html',
      body,
      hops: [url],
      stoppedTarget: null,
    })
    const fetcher = {
      fetch: async (reference: string): Promise<ReturnType<typeof answer>> => {
        if (reference.endsWith('/robots.txt') || reference.endsWith('/sitemap.xml')) {
          return answer(reference, 404, '')
        }
        if (reference === base) {
          return answer(reference, 200, page('<a href="/good">g</a><a href="/fail">f</a><a href="/final">x</a>'))
        }
        if (reference === `${base}good`) {
          await new Promise(resolve => setTimeout(resolve, 5))
          return { ...answer(reference, 200, page('ok')), url: final, hops: [reference, final] }
        }
        if (reference === `${base}fail`) {
          await new Promise(resolve => setTimeout(resolve, 20))
          return { ...answer(reference, 500, ''), url: final, hops: [reference, final] }
        }
        return answer(reference, 200, page('final'))
      },
    }
    const result = await crawl(project(base), fetcher, testConfig(), new AbortController().signal)
    expect(result.brokenLinks.map(link => link.target)).not.toContain(final)
  })

  it('does not follow sitemap redirects off the host', async () => {
    const routes = {
      'https://example.test/robots.txt': { status: 200, contentType: 'text/plain', body: 'User-agent: *\nSitemap: https://example.test/sitemap.xml\n' },
      'https://example.test/sitemap.xml': { status: 302, location: 'http://off.test/sitemap.xml' },
      'http://off.test/sitemap.xml': { status: 200, contentType: 'application/xml', body: '<?xml version="1.0"?><urlset><url><loc>https://example.test/secret</loc></url></urlset>' },
      'https://example.test/': { status: 200, contentType: 'text/html', body: page('base') },
      'https://example.test/secret': { status: 200, contentType: 'text/html', body: page('secret') },
    }
    const calls: string[] = []
    const result = await crawl(project('https://example.test/'), fakeFetcher(routes, calls), testConfig(), new AbortController().signal)
    expect(calls).not.toContain('http://off.test/sitemap.xml')
    expect(result.pages).not.toContain('https://example.test/secret')
  })

  it('throws when the signal is aborted during the crawl', async () => {
    const controller = new AbortController()
    const fetcher = {
      fetch: async (reference: string) => {
        if (reference.endsWith('/robots.txt')) {
          return { url: reference, status: 404, contentType: 'text/plain', body: '', hops: [reference], stoppedTarget: null }
        }
        if (reference === 'https://example.test/') {
          controller.abort()
        }
        return { url: reference, status: 200, contentType: 'text/html', body: page('page'), hops: [reference], stoppedTarget: null }
      },
    }
    await expect(crawl(project('https://example.test/'), fetcher, testConfig(), controller.signal))
      .rejects
      .toThrow('Crawl aborted')
  })
})
