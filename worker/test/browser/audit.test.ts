import { readFile } from 'node:fs/promises'
import { gunzipSync } from 'node:zlib'
import { describe, expect, it } from 'vitest'
import { audit } from '../../src/audit.ts'
import { SiteFetcher } from '../../src/http.ts'
import { browserConfig, chromiumAvailable, resolver, serve } from './helpers.ts'

describe.skipIf(!chromiumAvailable)('browser audit', () => {
  it('finds the known fixture errors and returns scores and a gzip report', async () => {
    const html = await readFile(new URL('../fixture/a11y.html', import.meta.url), 'utf8')
    const site = await serve((_request, response) => {
      response.writeHead(200, { 'content-type': 'text/html' })
      response.end(html)
    })
    try {
      const config = browserConfig()
      const result = await audit(
        { url: site.hostUrl('/a11y.html'), desktop: false },
        new SiteFetcher(config, resolver),
        config,
        AbortSignal.timeout(120_000),
        resolver,
      )
      expect(result.audits).toHaveLength(1)
      expect(result.audits[0].formFactor).toBe('mobile')
      for (const value of Object.values(result.audits[0].scores)) {
        expect(typeof value).toBe('number')
        expect(value).toBeGreaterThanOrEqual(0)
        expect(value).toBeLessThanOrEqual(100)
      }
      const report = result.audits[0].report
      expect(typeof report).toBe('string')
      const mobileReport = JSON.parse(gunzipSync(Buffer.from(report!, 'base64')).toString('utf8'))
      expect(Object.keys(mobileReport)).toEqual(expect.arrayContaining(['lighthouse', 'axe']))
      const lhr = mobileReport.lighthouse
      expect(Object.keys(lhr.audits).some(name => name.toLowerCase().includes('screenshot'))).toBe(false)
      expect(result.axe.violations).toBeGreaterThanOrEqual(4)
      expect(result.axe.issues.map(issue => issue.rule)).toEqual(
        expect.arrayContaining(['image-alt', 'button-name', 'label', 'link-name']),
      )
      expect(result.axe.issues.every(issue => issue.selector.length <= 2000)).toBe(true)
    }
    finally {
      await site.close()
    }
  }, 150_000)
})
