// The SSR sidecar on Node and Bun. TCP binds to localhost only; a Unix socket
// is selected explicitly with SDC_SSR_SOCKET.
// Node: node --permission --allow-net --allow-worker … web/modules/custom/sdc_islands/ssr/server.mjs
//       Add narrowly scoped --allow-fs-read/--allow-fs-write for the socket file.
// Bun:  bun --no-install --preload=/ABS/PATH/sdc_islands_bun/ssr/resolve.bun.mjs \
//         /ABS/PATH/sdc_islands/ssr/server.mjs
//       (absolute paths: Bun finds a relative --preload from the entry point,
//       not from the working directory)
//
// This thread only speaks HTTP: it checks the shared secret and hands the
// payload to a pool of render threads (pool.mjs, worker.mjs). Component code
// never runs here, so a render that hangs cannot block other requests.
//
// Environment:
// - SDC_ISLANDS_SSR_SECRET: shared secret Drupal sends in the
//   X-SDC-Islands-Secret header ($settings['sdc_islands_ssr_secret']). Unset,
//   any local process may render (a warning is logged).
// - SDC_SSR_HOST, SDC_SSR_PORT, SDC_SSR_MAX_BODY: TCP listener, body limit.
// - SDC_SSR_SOCKET: absolute Unix-socket path; nonempty replaces host/port.
// - SDC_SSR_TIMEOUT: ms per request, queueing included (default 1500).
// - SDC_SSR_WORKERS: render threads (default: CPUs - 1, at least 1, at most 4).
// - SDC_SSR_WORKER_MAX_RENDERS: renders before a thread is recycled (1000).
// - SDC_SSR_WORKER_MAX_AGE: seconds before a thread is recycled (600).
import { createHash, timingSafeEqual } from 'node:crypto'
import { lstatSync, unlinkSync } from 'node:fs'
import { createConnection } from 'node:net'
import { availableParallelism } from 'node:os'
import { isAbsolute } from 'node:path'
import { RenderPool } from './pool.mjs'

const host = process.env.SDC_SSR_HOST ?? '127.0.0.1'
const port = Number(process.env.SDC_SSR_PORT ?? 3101)
const socketPath = process.env.SDC_SSR_SOCKET ?? ''
if (socketPath !== '' && !isAbsolute(socketPath)) {
  throw new Error('SDC_SSR_SOCKET must be an absolute path.')
}
const MAX_BODY = Number(process.env.SDC_SSR_MAX_BODY ?? 2 * 1024 * 1024)
const SECRET_HEADER = 'x-sdc-islands-secret'

function positive(value, fallback) {
  return Number.isInteger(Number(value)) && Number(value) > 0 ? Number(value) : fallback
}

// Removed from the environment before any worker starts: workers inherit
// process.env, and component code runs there.
const secret = process.env.SDC_ISLANDS_SSR_SECRET ?? ''
delete process.env.SDC_ISLANDS_SSR_SECRET
const digest = value => createHash('sha256').update(value).digest()
const secretDigest = secret === '' ? null : digest(secret)
if (secretDigest === null) {
  console.warn(
    'sdc_islands SSR: SDC_ISLANDS_SSR_SECRET is not set, so any local process can make this sidecar import and run modules. Set it here and in $settings[\'sdc_islands_ssr_secret\'].',
  )
}

/** Whether the request carries the secret; compared in constant time. */
function authorized(request) {
  return secretDigest === null
    || timingSafeEqual(digest(request.headers.get(SECRET_HEADER) ?? ''), secretDigest)
}

// Bun runs --preload modules in the main thread only; the workers import them
// themselves (see worker.mjs).
const preload = process.execArgv.flatMap((arg, i, args) =>
  arg.startsWith('--preload=')
    ? [arg.slice('--preload='.length)]
    : arg === '--preload' || arg === '-r'
      ? [args[i + 1]]
      : [],
)

const pool = new RenderPool({
  size: positive(process.env.SDC_SSR_WORKERS, Math.min(4, Math.max(1, availableParallelism() - 1))),
  maxRenders: positive(process.env.SDC_SSR_WORKER_MAX_RENDERS, 1000),
  maxAge: positive(process.env.SDC_SSR_WORKER_MAX_AGE, 600) * 1000,
  timeout: positive(process.env.SDC_SSR_TIMEOUT, 1500),
  preload: typeof Bun !== 'undefined' ? preload : [],
})

/** Web-standard request handler: (Request) => Promise<Response>. */
async function handle(request) {
  const { pathname } = new URL(request.url)
  if (request.method === 'GET' && pathname === '/health') {
    // Lets Drupal's status report tell a missing secret from a wrong one.
    return Response.json({
      ok: true,
      secret: secretDigest !== null,
      authorized: authorized(request),
    })
  }
  if (request.method !== 'POST' || pathname !== '/render') {
    return new Response('Not found', { status: 404 })
  }
  if (!authorized(request))
    return new Response('Forbidden', { status: 403 })
  const started = performance.now()
  try {
    const json = await pool.run(await request.text())
    return new Response(json, {
      headers: {
        'content-type': 'application/json',
        'server-timing': `ssr;dur=${(performance.now() - started).toFixed(1)}`,
      },
    })
  }
  catch (error) {
    console.error(String(error?.message ?? error))
    // 503/504 (pool.mjs, handler.mjs): the sidecar could not render in time
    // or in this setup, which Drupal counts as a transport failure; 500: the
    // component failed.
    return Response.json(
      { error: String(error?.message ?? error) },
      { status: error?.status ?? 500 },
    )
  }
}

/** Refuses live or non-socket files and removes only a confirmed stale socket. */
async function prepareSocket(path) {
  let original
  try {
    original = lstatSync(path)
  }
  catch (error) {
    if (error?.code === 'ENOENT')
      return
    throw error
  }
  if (!original.isSocket()) {
    throw new Error(`SDC_SSR_SOCKET exists and is not a socket; refusing to remove ${path}`)
  }

  const stale = await new Promise((resolve, reject) => {
    const connection = createConnection({ path })
    let settled = false
    const timer = setTimeout(
      () => finish(reject, new Error(`SDC_SSR_SOCKET did not answer; refusing to remove ${path}`)),
      500,
    )
    function finish(done, value) {
      if (settled)
        return
      settled = true
      clearTimeout(timer)
      connection.destroy()
      done(value)
    }
    connection.once('connect', () =>
      finish(
        reject,
        new Error(`SDC_SSR_SOCKET is answered by a live daemon; refusing to remove ${path}`),
      ))
    connection.once('error', (error) => {
      if (error?.code === 'ECONNREFUSED')
        finish(resolve, true)
      else if (error?.code === 'ENOENT')
        finish(resolve, false)
      else finish(reject, error)
    })
  })
  if (!stale)
    return

  try {
    const current = lstatSync(path)
    // Do not unlink a socket another process replaced during the probe.
    if (!current.isSocket() || current.dev !== original.dev || current.ino !== original.ino) {
      throw new Error(`SDC_SSR_SOCKET changed during its stale check; refusing to remove ${path}`)
    }
    unlinkSync(path)
  }
  catch (error) {
    if (error?.code !== 'ENOENT')
      throw error
  }
}

// Only the socket this process successfully bound may be cleaned up. Device
// and inode checks avoid removing a successor's socket during a slow shutdown.
let ownedSocket = null
function claimSocket(path) {
  const stats = lstatSync(path)
  ownedSocket = { path, dev: stats.dev, ino: stats.ino }
  process.once('exit', cleanupSocket)
}
function cleanupSocket() {
  if (ownedSocket === null)
    return
  const owned = ownedSocket
  ownedSocket = null
  try {
    const stats = lstatSync(owned.path)
    if (stats.isSocket() && stats.dev === owned.dev && stats.ino === owned.ino)
      unlinkSync(owned.path)
  }
  catch (error) {
    if (error?.code !== 'ENOENT')
      console.error(`Could not remove SSR socket ${owned.path}: ${error}`)
  }
}

/** Closes the listener before removing its socket on supervisor signals. */
function shutdownOnSignals(close) {
  let closing = false
  const shutdown = () => {
    if (closing)
      return
    closing = true
    void (async () => {
      let exitCode = 0
      try {
        await close()
      }
      catch (error) {
        console.error(error)
        exitCode = 1
      }
      finally {
        cleanupSocket()
        process.exit(exitCode)
      }
    })()
  }
  process.once('SIGINT', shutdown)
  process.once('SIGTERM', shutdown)
}

if (socketPath !== '')
  await prepareSocket(socketPath)

if (typeof Bun !== 'undefined') {
  // Bun serves the web-standard handler directly: no node:http adapter, so
  // nothing depends on Node stream interop. Body size limit included.
  const listener = Bun.serve({
    ...(socketPath === '' ? { hostname: host, port } : { unix: socketPath }),
    maxRequestBodySize: MAX_BODY,
    fetch: handle,
  })
  if (socketPath !== '') {
    claimSocket(socketPath)
    shutdownOnSignals(() => listener.stop(true))
  }
  console.log(
    socketPath === ''
      ? `sdc_islands SSR (bun) listening on http://${host}:${port}`
      : `sdc_islands SSR (bun) listening on unix://${socketPath}`,
  )
}
else {
  const { createServer } = await import('node:http')
  const { Readable } = await import('node:stream')
  const listener = createServer(async (req, res) => {
    try {
      if (Number(req.headers['content-length'] ?? 0) > MAX_BODY) {
        res.writeHead(413).end()
        return
      }
      const origin = socketPath === '' ? `http://${host}:${port}` : 'http://localhost'
      const request = new Request(new URL(req.url ?? '/', origin), {
        method: req.method,
        headers: req.headers,
        body: req.method === 'GET' || req.method === 'HEAD' ? undefined : Readable.toWeb(req),
        duplex: 'half',
      })
      const response = await handle(request)
      res.writeHead(response.status, Object.fromEntries(response.headers))
      res.end(Buffer.from(await response.arrayBuffer()))
    }
    catch {
      if (!res.headersSent)
        res.writeHead(400)
      res.end()
    }
  })
  await new Promise((resolve, reject) => {
    const onError = error => reject(error)
    listener.once('error', onError)
    const listening = () => {
      listener.off('error', onError)
      resolve()
    }
    if (socketPath === '')
      listener.listen(port, host, listening)
    else listener.listen(socketPath, listening)
  })
  if (socketPath !== '') {
    claimSocket(socketPath)
    shutdownOnSignals(
      () =>
        new Promise((resolve) => {
          listener.close(resolve)
          listener.closeIdleConnections()
        }),
    )
  }
  console.log(
    socketPath === ''
      ? `sdc_islands SSR (node) listening on http://${host}:${port}`
      : `sdc_islands SSR (node) listening on unix://${socketPath}`,
  )
}
