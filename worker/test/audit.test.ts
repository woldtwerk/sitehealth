import { readdir } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { describe, expect, it } from 'vitest'
import { shapeAxe } from '../src/audit.ts'
import { browserEnv, launchBrowser } from '../src/browser.ts'
import { testConfig } from './helpers.ts'

describe('axe result shaping', () => {
  it('counts rules once and emits one issue per rule and selector', () => {
    const result = shapeAxe([{
      id: 'image-alt',
      impact: 'critical',
      help: 'Images must have alternative text',
      helpUrl: 'https://dequeuniversity.com/rules/axe/4.14/image-alt',
      nodes: [
        { target: ['main', 'img'], failureSummary: 'Missing alt' },
        { target: ['main', 'img'], failureSummary: 'Duplicate' },
        { target: [['frame', 'inner'], '#target'], failureSummary: 'In a frame' },
      ],
    }], 2)
    expect(result.violations).toBe(1)
    expect(result.incomplete).toBe(2)
    expect(result.issues).toHaveLength(2)
    expect(result.issues[0]).toEqual({
      rule: 'image-alt',
      impact: 'critical',
      selector: 'main >> img',
      summary: 'Images must have alternative text\nMissing alt',
      helpUrl: 'https://dequeuniversity.com/rules/axe/4.14/image-alt',
    })
    expect(result.issues[1].selector).toBe('frame >> inner >> #target')
  })

  it('applies the contract limits and rejects unusable values', () => {
    const nodes = Array.from({ length: 5001 }, (_unused, index) => ({
      target: [String(index), 'x'.repeat(2100)],
      failureSummary: 'y'.repeat(3000),
    }))
    const result = shapeAxe([
      { id: 'x'.repeat(200), impact: 'unknown', helpUrl: 'javascript:alert(1)', nodes },
    ], 0)
    expect(result.issues).toHaveLength(5000)
    expect(result.issues[0].rule).toHaveLength(128)
    expect(result.issues[0].selector).toHaveLength(2000)
    expect(result.issues[0].summary).toHaveLength(2000)
    expect(result.issues[0].impact).toBeNull()
    expect(result.issues[0].helpUrl).toBeNull()
  })

  it('never produces more than 5000 issues across rules', () => {
    const rules = Array.from({ length: 60 }, (_unused, rule) => ({
      id: `rule-${rule}`,
      nodes: Array.from({ length: 100 }, (_none, node) => ({ target: [`${rule}-${node}`] })),
    }))
    expect(shapeAxe(rules, 0).issues).toHaveLength(5000)
  })
})

describe('browser environment', () => {
  it('does not pass any SITEHEALTH variables to Chromium', () => {
    const env = browserEnv()
    expect(Object.keys(env).some(name => name.startsWith('SITEHEALTH_'))).toBe(false)
    expect(env.HOME).toBe('/tmp')
    expect(env.TMPDIR).toBe('/tmp')
  })
})

describe('browser launch', () => {
  it('leaves no profile directory behind when aborted before the launch', async () => {
    const profiles = async (): Promise<string[]> =>
      (await readdir(tmpdir())).filter(name => name.startsWith('sitehealth-browser-')).sort()
    const before = await profiles()
    await expect(launchBrowser(testConfig(), AbortSignal.abort())).rejects.toThrow('Audit aborted')
    expect(await profiles()).toEqual(before)
  })
})
