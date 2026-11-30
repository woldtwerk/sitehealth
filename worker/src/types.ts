export interface ProjectConfig {
  baseUrl: string
  pageLimit: number
  includePatterns: string[]
  excludePatterns: string[]
}

export interface Job {
  id: number
  type: string
  leaseToken: string
  leaseSeconds: number
  project: ProjectConfig
}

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
