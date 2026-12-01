import type { Config } from './config.ts'
import type { SiteFetcher } from './http.ts'
import type { Resolver } from './ssrf.ts'
import type { AuditPage, AuditResult, AuditScores, AxeIssue } from './types.ts'
import { gzipSync } from 'node:zlib'
import AxeBuilder from '@axe-core/playwright'
import lighthouse, { desktopConfig } from 'lighthouse'
import { launchBrowser } from './browser.ts'
import { hostKey } from './urls.ts'

const TIMEOUT_MS = 180_000
const REPORT_LIMIT = 5 * 1024 * 1024
const MAX_ISSUES = 5000
const CATEGORIES = ['performance', 'accessibility', 'best-practices', 'seo']
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']
const IMPACTS = new Set(['minor', 'moderate', 'serious', 'critical'])
const SCREENSHOT_AUDITS = ['screenshot-thumbnails', 'final-screenshot', 'full-page-screenshot']

interface AxeNode {
  target?: unknown
  failureSummary?: string
}

interface AxeRule {
  id?: string
  impact?: string | null
  help?: string
  helpUrl?: string
  nodes?: AxeNode[]
}

function isHtml(contentType: string): boolean {
  return /^(?:text\/html|application\/xhtml\+xml)\b/i.test(contentType)
}

function scored(categories: Record<string, { score?: number | null } | undefined>, id: string): number | null {
  const value = categories[id]?.score
  return typeof value === 'number' && Number.isFinite(value) ? Math.round(value * 10_000) / 100 : null
}

function encodeReport(value: unknown): string | null {
  const encoded = gzipSync(Buffer.from(JSON.stringify(value))).toString('base64')
  return encoded.length <= REPORT_LIMIT ? encoded : null
}

function flattenTarget(target: unknown): string {
  if (typeof target === 'string') {
    return target
  }
  if (Array.isArray(target)) {
    return target.map(flattenTarget).join(' >> ')
  }
  return ''
}

function helpUrl(value: string | undefined): string | null {
  if (!value || value.length > 512) {
    return null
  }
  try {
    const url = new URL(value)
    return url.protocol === 'http:' || url.protocol === 'https:' ? value : null
  }
  catch {
    return null
  }
}

/** Violations become issues; incomplete rules are only counted. */
export function shapeAxe(violations: AxeRule[], incomplete: number): AuditResult['axe'] {
  const issues: AxeIssue[] = []
  const seen = new Set<string>()
  for (const violation of violations) {
    const rule = violation.id?.slice(0, 128) ?? ''
    if (!rule) {
      continue
    }
    for (const node of violation.nodes ?? []) {
      const selector = flattenTarget(node.target).slice(0, 2000)
      const key = `${rule}\n${selector}`
      if (seen.has(key) || issues.length >= MAX_ISSUES) {
        continue
      }
      seen.add(key)
      issues.push({
        rule,
        impact: violation.impact && IMPACTS.has(violation.impact) ? violation.impact : null,
        selector,
        summary: `${violation.help ?? ''}\n${node.failureSummary ?? ''}`.trim().slice(0, 2000),
        helpUrl: helpUrl(violation.helpUrl),
      })
    }
  }
  return { violations: violations.length, incomplete, issues }
}

interface LighthouseRun {
  formFactor: 'mobile' | 'desktop'
  scores: AuditScores
  lhr: unknown
}

async function runLighthouse(url: string, port: number, formFactor: 'mobile' | 'desktop'): Promise<LighthouseRun> {
  const result = await lighthouse(url, {
    port,
    hostname: '127.0.0.1',
    logLevel: 'silent',
    onlyCategories: CATEGORIES,
    disableFullPageScreenshot: true,
    skipAudits: SCREENSHOT_AUDITS,
    ...(formFactor === 'desktop' ? { formFactor: 'desktop' as const } : {}),
  }, formFactor === 'desktop' ? desktopConfig : undefined)
  const lhr = result?.lhr
  if (!lhr) {
    throw new Error('Lighthouse returned no report')
  }
  if (lhr.runtimeError) {
    throw new Error(`Lighthouse failed: ${lhr.runtimeError.message ?? lhr.runtimeError.code}`)
  }
  const categories = lhr.categories as Record<string, { score?: number | null } | undefined>
  return {
    formFactor,
    scores: {
      performance: scored(categories, 'performance'),
      accessibility: scored(categories, 'accessibility'),
      bestPractices: scored(categories, 'best-practices'),
      seo: scored(categories, 'seo'),
    },
    lhr,
  }
}

function abortPromise(signal: AbortSignal): Promise<never> {
  const promise = new Promise<never>((_resolve, reject) => {
    signal.addEventListener('abort', () => reject(new Error('Audit aborted')), { once: true })
  })
  // A race may be abandoned when another branch wins first.
  promise.catch(() => {})
  return promise
}

export async function audit(
  page: AuditPage,
  fetcher: Pick<SiteFetcher, 'fetch'>,
  config: Config,
  signal: AbortSignal,
  resolver?: Resolver,
): Promise<AuditResult> {
  const deadline = AbortSignal.any([signal, AbortSignal.timeout(TIMEOUT_MS)])
  if (deadline.aborted) {
    throw new Error('Audit aborted')
  }
  const aborted = abortPromise(deadline)
  const preflight = await Promise.race([
    fetcher.fetch(page.url, { shouldFollow: () => false, discardBody: true, signal: deadline }),
    aborted,
  ])
  if (preflight.stoppedTarget !== null) {
    throw new Error(`Page now redirects to ${preflight.stoppedTarget}`)
  }
  if (preflight.status < 200 || preflight.status >= 300) {
    throw new Error(`The page returned status ${preflight.status}`)
  }
  if (!isHtml(preflight.contentType)) {
    throw new Error('The page did not return HTML')
  }

  const session = await Promise.race([launchBrowser(config, deadline, resolver), aborted])
  try {
    const runs: LighthouseRun[] = [await Promise.race([
      runLighthouse(page.url, session.debugPort, 'mobile'),
      aborted,
    ])]
    if (page.desktop) {
      runs.push(await Promise.race([
        runLighthouse(page.url, session.debugPort, 'desktop'),
        aborted,
      ]))
    }

    const context = await session.browser.newContext({
      viewport: { width: 412, height: 823 },
      deviceScaleFactor: 1.75,
      isMobile: true,
      serviceWorkers: 'block',
    })
    try {
      const axePage = await context.newPage()
      await axePage.goto(page.url, { signal: deadline, waitUntil: 'load' })
      if (hostKey(new URL(axePage.url())) !== hostKey(new URL(page.url))) {
        throw new Error('The page redirected to another host')
      }
      const results = await Promise.race([
        new AxeBuilder({ page: axePage }).withTags(AXE_TAGS).analyze(),
        aborted,
      ])
      const audits = runs.map(run => ({
        formFactor: run.formFactor,
        scores: run.scores,
        report: encodeReport(run.formFactor === 'mobile'
          ? { lighthouse: run.lhr, axe: results }
          : { lighthouse: run.lhr }),
      }))
      return {
        audits,
        axe: shapeAxe(results.violations as AxeRule[], results.incomplete.length),
      }
    }
    finally {
      await context.close()
    }
  }
  finally {
    await session.close()
  }
}
