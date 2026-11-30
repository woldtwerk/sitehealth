import type { Config } from './config.ts'
import type { ShouldFollow, SiteFetcher } from './http.ts'
import type { BrokenLink, ProjectConfig, UrlStatus } from './types.ts'
import { gunzipSync } from 'node:zlib'
import { DomUtils, parseDocument } from 'htmlparser2'
import robotsParser from 'robots-parser'
import { matchesPattern, parsePatterns } from './patterns.ts'
import { hostKey, normalizeUrl, shortError } from './urls.ts'

const HTML_LIMIT = 5 * 1024 * 1024
const SITEMAP_LIMIT = 10 * 1024 * 1024
const ROBOTS_LIMIT = 500 * 1024
const MAX_SITEMAP_FILES = 50
const MAX_SITEMAP_URLS = 50_000
const MAX_LINK_TARGETS = 10_000
const MAX_BROKEN_LINKS = 20_000
const MAX_QUEUE = 50_000
const LINK_CHECK_POOL = 10

type Robots = ReturnType<typeof robotsParser>
type Fetcher = Pick<SiteFetcher, 'fetch'>

class CrawlError extends Error {}

function aborted(): Error {
  return new CrawlError('Crawl aborted')
}

function isHtml(contentType: string): boolean {
  return /^(?:text\/html|application\/xhtml\+xml)\b/i.test(contentType)
}

async function fetchRobots(fetcher: Fetcher, origin: URL, signal: AbortSignal): Promise<Robots> {
  const url = new URL('/robots.txt', origin.origin).toString()
  let response
  try {
    response = await fetcher.fetch(url, { maxBytes: ROBOTS_LIMIT, signal })
  }
  catch {
    throw signal.aborted ? aborted() : new CrawlError('Could not fetch robots.txt')
  }
  if (signal.aborted) {
    throw aborted()
  }
  if (response.status >= 500) {
    throw new CrawlError('robots.txt failed')
  }
  if (response.status >= 400 && response.status < 500) {
    return robotsParser(url, '')
  }
  if (response.status !== 200 || response.body === null) {
    throw new CrawlError('Could not fetch robots.txt')
  }
  return robotsParser(url, response.body)
}

function allows(robots: Robots, url: URL, userAgent: string): boolean {
  return robots.isAllowed(url.toString(), userAgent) !== false
}

function locsOf(xml: string): string[] {
  const document = parseDocument(xml, { xmlMode: true })
  return DomUtils.findAll(element => element.type === 'tag' && element.name.toLowerCase() === 'loc', document)
    .map(element => DomUtils.textContent(element).trim())
    .map(text => normalizeUrl(text))
    .filter((url): url is string => url !== null)
}

function sitemapXml(response: { body: string | null, binary?: Buffer }): string | null {
  const bytes = response.binary
  if (!bytes) {
    return response.body
  }
  if (bytes.length >= 2 && bytes[0] === 0x1F && bytes[1] === 0x8B) {
    try {
      // maxOutputLength bounds the decompressed size as well as the file size.
      return gunzipSync(bytes, { maxOutputLength: SITEMAP_LIMIT }).toString('utf8')
    }
    catch {
      return null
    }
  }
  return bytes.toString('utf8')
}

async function collectSitemaps(
  fetcher: Fetcher,
  robots: Robots,
  base: URL,
  signal: AbortSignal,
): Promise<string[]> {
  const host = hostKey(base)
  const seenFiles = new Set<string>()
  const files: Array<{ url: string, depth: number }> = []
  for (const candidate of [...robots.getSitemaps(), new URL('/sitemap.xml', base.origin).toString()]) {
    const url = normalizeUrl(candidate)
    if (url !== null && !seenFiles.has(url) && hostKey(new URL(url)) === host) {
      seenFiles.add(url)
      files.push({ url, depth: 0 })
    }
  }
  const found: string[] = []
  const seenUrls = new Set<string>()
  let fileCount = 0
  while (files.length > 0 && fileCount < MAX_SITEMAP_FILES && found.length < MAX_SITEMAP_URLS) {
    if (signal.aborted) {
      throw aborted()
    }
    const file = files.shift()!
    fileCount++
    let response
    try {
      response = await fetcher.fetch(file.url, {
        maxBytes: SITEMAP_LIMIT,
        raw: true,
        signal,
        shouldFollow: url => hostKey(url) === host,
      })
    }
    catch {
      if (signal.aborted) {
        throw aborted()
      }
      continue
    }
    if (signal.aborted) {
      throw aborted()
    }
    if (response.status < 200 || response.status >= 300) {
      continue
    }
    const xml = sitemapXml(response)
    if (xml === null) {
      continue
    }
    const document = parseDocument(xml, { xmlMode: true })
    const isIndex = DomUtils.findOne(element =>
      element.type === 'tag' && element.name.toLowerCase() === 'sitemapindex', document) !== null
    for (const loc of locsOf(xml)) {
      if (hostKey(new URL(loc)) !== host) {
        continue
      }
      if (isIndex && file.depth < 2) {
        if (!seenFiles.has(loc)) {
          seenFiles.add(loc)
          files.push({ url: loc, depth: file.depth + 1 })
        }
      }
      else if (!seenUrls.has(loc)) {
        seenUrls.add(loc)
        found.push(loc)
      }
      if (found.length >= MAX_SITEMAP_URLS) {
        break
      }
    }
  }
  return found
}

function extractLinks(html: string, pageUrl: string): string[] {
  const document = parseDocument(html)
  const baseElement = DomUtils.findOne(element =>
    element.type === 'tag' && element.name === 'base' && !!DomUtils.getAttributeValue(element, 'href'), document)
  const declaredBase = baseElement ? DomUtils.getAttributeValue(baseElement, 'href')! : pageUrl
  const resolvedBase = normalizeUrl(declaredBase, pageUrl) ?? pageUrl
  const links = new Set<string>()
  for (const element of DomUtils.findAll(node =>
    node.type === 'tag' && (node.name === 'a' || node.name === 'area'), document)) {
    const href = DomUtils.getAttributeValue(element, 'href')
    if (!href) {
      continue
    }
    const url = normalizeUrl(href, resolvedBase)
    if (url !== null) {
      links.add(url)
    }
    if (links.size >= MAX_LINK_TARGETS) {
      break
    }
  }
  return [...links]
}

async function checkLink(
  target: string,
  fetcher: Fetcher,
  shouldFollow: ShouldFollow,
  signal: AbortSignal,
): Promise<UrlStatus> {
  if (signal.aborted) {
    throw aborted()
  }
  // A stopped redirect at an excluded/disallowed same-host URL is not a
  // broken link: that URL must never be requested or reported.
  const stopped: UrlStatus = { status: null, error: '', ignored: true }
  const confirm = async (): Promise<UrlStatus> => {
    try {
      const get = await fetcher.fetch(target, { method: 'GET', discardBody: true, signal, shouldFollow })
      if (signal.aborted) {
        throw aborted()
      }
      return get.stoppedTarget !== null ? stopped : { status: get.status, error: '' }
    }
    catch (error) {
      if (signal.aborted) {
        throw error
      }
      return { status: null, error: shortError(error) }
    }
  }
  try {
    const head = await fetcher.fetch(target, { method: 'HEAD', signal, shouldFollow })
    if (signal.aborted) {
      throw aborted()
    }
    if (head.stoppedTarget !== null) {
      return stopped
    }
    return head.status >= 400 && head.status !== 429 ? await confirm() : { status: head.status, error: '' }
  }
  catch (error) {
    if (signal.aborted) {
      throw error
    }
    return confirm()
  }
}

export async function crawl(
  project: ProjectConfig,
  fetcher: Fetcher,
  config: Config,
  signal: AbortSignal,
): Promise<{ pages: string[], brokenLinks: BrokenLink[] }> {
  const assertActive = (): void => {
    if (signal.aborted) {
      throw aborted()
    }
  }
  assertActive()
  const initialUrl = normalizeUrl(project.baseUrl)
  if (initialUrl === null) {
    throw new CrawlError('Invalid base URL')
  }
  const base = new URL(initialUrl)
  const host = hostKey(base)
  const include = parsePatterns(project.includePatterns ?? [])
  const exclude = parsePatterns(project.excludePatterns ?? [])
  const pageLimit = Math.max(1, project.pageLimit || 500)
  const robotsByOrigin = new Map<string, Promise<Robots>>()
  const statuses = new Map<string, UrlStatus>()
  const requested = new Set<string>()
  const queue: string[] = []
  const queued = new Set<string>()
  const pageLinks = new Map<string, string[]>()
  const pages: string[] = []
  const pageSet = new Set<string>()
  const interned = new Map<string, string>()

  // Links from many pages point at the same few URLs: store one string object
  // per URL instead of a copy for every page that links to it.
  const intern = (url: string): string => {
    let value = interned.get(url)
    if (value === undefined) {
      value = url
      interned.set(url, value)
    }
    return value
  }

  const sameHost = (url: URL): boolean => hostKey(url) === host
  const pathAndQuery = (url: URL): string => url.pathname + url.search
  const excluded = (url: URL): boolean => exclude.some(pattern => matchesPattern(pattern, pathAndQuery(url)))
  const included = (url: URL): boolean => include.length === 0
    || include.some(pattern => matchesPattern(pattern, pathAndQuery(url)))
  // One robots.txt request per origin; a failure is remembered too.
  const robotsFor = (url: URL): Promise<Robots> => {
    let robots = robotsByOrigin.get(url.origin)
    if (!robots) {
      robots = fetchRobots(fetcher, url, signal)
      robotsByOrigin.set(url.origin, robots)
    }
    return robots
  }
  // An origin whose robots.txt cannot be read (e.g. http on an https-only
  // site) is disallowed; it does not fail the crawl.
  const robotsAllows = async (url: URL): Promise<boolean> => {
    if (!sameHost(url)) {
      return true
    }
    try {
      return allows(await robotsFor(url), url, config.userAgent)
    }
    catch {
      assertActive()
      return false
    }
  }
  const crawlable = async (url: URL): Promise<boolean> => {
    if (!sameHost(url) || excluded(url) || !included(url)) {
      return false
    }
    return robotsAllows(url)
  }
  const crawlFollow: ShouldFollow = async (url) => {
    if (!sameHost(url) || excluded(url)) {
      return false
    }
    return robotsAllows(url)
  }
  const linkFollow: ShouldFollow = async url =>
    !sameHost(url) || (!excluded(url) && await robotsAllows(url))
  const enqueue = (target: string): void => {
    const url = normalizeUrl(target)
    if (url === null) {
      return
    }
    const key = intern(url)
    if (queued.has(key) || queued.size >= MAX_QUEUE) {
      return
    }
    queued.add(key)
    queue.push(key)
  }
  const record = (url: string, value: UrlStatus): void => {
    const previous = statuses.get(url)
    // A failed duplicate must not overwrite an already successful response.
    if (previous && previous.status !== null && previous.status < 400
      && (value.status === null || value.status >= 400)) {
      return
    }
    statuses.set(url, value)
  }
  // Only call this for a response that was really received: a stopped
  // redirect has no final URL and must not mark its target as requested.
  const remember = (response: { url: string, hops: string[], status: number }): void => {
    const value: UrlStatus = { status: response.status, error: '' }
    for (const hop of response.hops) {
      requested.add(hop)
      record(hop, value)
    }
    requested.add(response.url)
    record(response.url, value)
  }

  const initialRobots = await robotsFor(base)
  assertActive()
  if (!allows(initialRobots, base, config.userAgent)) {
    throw new CrawlError('robots.txt disallows the base URL')
  }

  const baseResponse = await fetcher.fetch(initialUrl, {
    maxBytes: HTML_LIMIT,
    truncate: true,
    signal,
    shouldFollow: crawlFollow,
  })
  assertActive()
  if (baseResponse.stoppedTarget !== null) {
    if (!sameHost(new URL(baseResponse.stoppedTarget))) {
      throw new CrawlError(`The base URL redirects to ${baseResponse.stoppedTarget}. Set that as the base URL.`)
    }
  }
  else {
    remember(baseResponse)
  }
  if (baseResponse.status < 200 || baseResponse.status >= 300) {
    throw new CrawlError(`The base URL returned status ${baseResponse.status}`)
  }
  if (!isHtml(baseResponse.contentType)) {
    throw new CrawlError('The base URL did not return HTML')
  }
  const finalUrl = intern(normalizeUrl(baseResponse.url)!)
  const finalBase = new URL(finalUrl)
  if (finalBase.origin !== base.origin) {
    const robots = await robotsFor(finalBase)
    assertActive()
    if (!allows(robots, finalBase, config.userAgent)) {
      throw new CrawlError('robots.txt disallows the base URL')
    }
  }

  // The base URL was already fetched for discovery; it is a page only when
  // its patterns allow it, but its links are queued either way.
  const baseLinks = extractLinks(baseResponse.body ?? '', finalUrl).map(intern)
  if (await crawlable(finalBase)) {
    assertActive()
    pages.push(finalUrl)
    pageSet.add(finalUrl)
    pageLinks.set(finalUrl, baseLinks)
  }
  enqueue(finalUrl)
  for (const url of await collectSitemaps(fetcher, await robotsFor(finalBase), finalBase, signal)) {
    assertActive()
    enqueue(url)
  }
  for (const link of baseLinks) {
    if (sameHost(new URL(link))) {
      enqueue(link)
    }
  }

  const crawlOne = async (url: string): Promise<void> => {
    if (!await crawlable(new URL(url))) {
      return
    }
    assertActive()
    let response
    try {
      response = await fetcher.fetch(url, {
        maxBytes: HTML_LIMIT,
        truncate: true,
        signal,
        shouldFollow: crawlFollow,
      })
    }
    catch (error) {
      assertActive()
      requested.add(url)
      record(url, { status: null, error: shortError(error) })
      return
    }
    assertActive()
    if (response.stoppedTarget !== null) {
      requested.add(url)
      if (sameHost(new URL(response.stoppedTarget))) {
        statuses.set(url, { status: null, error: '', ignored: true })
      }
      // A stopped off-host redirect has no final status: let link checks
      // follow it themselves.
      return
    }
    remember(response)
    if (response.status < 200 || response.status >= 300
      || !isHtml(response.contentType) || response.body === null) {
      return
    }
    const pageUrl = intern(normalizeUrl(response.url)!)
    if (!await crawlable(new URL(pageUrl)) || pageSet.has(pageUrl)) {
      return
    }
    assertActive()
    pages.push(pageUrl)
    pageSet.add(pageUrl)
    const links = extractLinks(response.body, pageUrl).map(intern)
    pageLinks.set(pageUrl, links)
    for (const link of links) {
      if (sameHost(new URL(link))) {
        enqueue(link)
      }
    }
  }

  // Keep up to hostConcurrency requests in flight. A request in flight counts
  // against the page limit, and may still add URLs to an empty queue.
  const running = new Set<Promise<void>>()
  let index = 0
  for (;;) {
    while (index < queue.length && running.size < config.hostConcurrency
      && pages.length + running.size < pageLimit) {
      const url = queue[index++]
      if (requested.has(url)) {
        continue
      }
      const task: Promise<void> = crawlOne(url).finally(() => running.delete(task))
      running.add(task)
    }
    if (running.size === 0) {
      break
    }
    await Promise.race(running)
  }
  assertActive()

  const toCheck: string[] = []
  const checkSeen = new Set<string>()
  for (const links of pageLinks.values()) {
    for (const target of links) {
      assertActive()
      if (statuses.has(target) || checkSeen.has(target)) {
        continue
      }
      const url = new URL(target)
      if (sameHost(url) && (excluded(url) || !await robotsAllows(url))) {
        assertActive()
        continue
      }
      if (toCheck.length >= MAX_LINK_TARGETS) {
        break
      }
      checkSeen.add(target)
      toCheck.push(target)
    }
    if (toCheck.length >= MAX_LINK_TARGETS) {
      break
    }
  }
  let checkIndex = 0
  const checkOne = async (): Promise<void> => {
    while (checkIndex < toCheck.length) {
      assertActive()
      const target = toCheck[checkIndex++]
      statuses.set(target, await checkLink(target, fetcher, linkFollow, signal))
      assertActive()
    }
  }
  await Promise.all(Array.from({ length: Math.min(LINK_CHECK_POOL, toCheck.length) }, () => checkOne()))
  assertActive()

  const brokenLinks: BrokenLink[] = []
  for (const [source, links] of pageLinks) {
    for (const target of links) {
      assertActive()
      const status = statuses.get(target)
      if (!status || status.ignored
        || (status.status !== null && (status.status < 400 || status.status === 429))) {
        continue
      }
      brokenLinks.push({ source, target, httpStatus: status.status, error: status.error.slice(0, 255) })
      if (brokenLinks.length >= MAX_BROKEN_LINKS) {
        return { pages, brokenLinks }
      }
    }
  }
  if (pages.length === 0) {
    throw new CrawlError('No pages found')
  }
  return { pages, brokenLinks }
}
