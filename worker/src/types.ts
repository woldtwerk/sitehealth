export interface ProjectConfig {
  baseUrl: string
  pageLimit: number
  includePatterns: string[]
  excludePatterns: string[]
}

interface BaseJob {
  id: number
  type: string
  leaseToken: string
  leaseSeconds: number
}

export interface CrawlJob extends BaseJob {
  type: 'crawl'
  project: ProjectConfig
}

export interface AuditPage {
  url: string
  desktop?: boolean
}

export interface AuditJob extends BaseJob {
  type: 'audit'
  page: AuditPage
}

export type Job = CrawlJob | AuditJob

export interface BrokenLink {
  source: string
  target: string
  httpStatus: number | null
  error: string
}

export interface CrawlResult {
  pages: string[]
  brokenLinks: BrokenLink[]
}

export interface UrlStatus {
  status: number | null
  error: string
  ignored?: boolean
}

export interface AuditScores {
  performance: number | null
  accessibility: number | null
  bestPractices: number | null
  seo: number | null
}

export interface LighthouseAudit {
  formFactor: 'mobile' | 'desktop'
  scores: AuditScores
  report: string | null
}

export interface AxeIssue {
  rule: string
  impact: string | null
  selector: string
  summary: string
  helpUrl: string | null
}

export interface AuditResult {
  audits: LighthouseAudit[]
  axe: {
    violations: number
    incomplete: number
    issues: AxeIssue[]
  }
}
