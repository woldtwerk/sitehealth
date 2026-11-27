// Scripted check of the SSR sidecar (ssr/server.mjs): run it in the web
// container after changing the sidecar.
//
//   ddev exec node web/modules/custom/sdc_islands/tests/ssr/check-sidecar.mjs [--bun]
//
// It starts its own sidecars (Node with the permission flags of the DDEV
// daemon, or Bun with --bun) on a spare TCP port and a Unix socket with a
// random secret, and stops them afterwards. Not the running daemons: their
// render threads would keep modules linked with the check's minimal import map
// (on Bun even the renderer's dynamic imports), so pages could render
// differently until the threads are recycled.
//
// 1. Concurrent renders with different import maps resolve through their own
//    map, never through another request's (the map is set per render). Each
//    run writes two new importer modules (a module is linked once per thread)
//    that wait before they import, so the other request is in flight while
//    they resolve.
// 2. /render answers 403 without or with a wrong secret.
// 3. Worker recycling: with a limit of 3 renders per thread, 20 renders all
//    succeed while the threads are replaced (the sidecar logs each one).
// 4. Real HTTP health and render requests over a Unix socket succeed. A socket
//    answered by a live daemon is left in place, a stale socket left by a
//    crashed daemon is replaced on startup, and a graceful shutdown removes
//    the socket file.
import { spawn } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { once } from 'node:events'
import { existsSync, lstatSync, mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { request as nodeRequest } from 'node:http'
import { createServer as createNetServer } from 'node:net'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const moduleDir = resolve(here, '../..')
const docroot = resolve(moduleDir, '../../..')
const bun = process.argv.includes('--bun')
const port = bun ? 3191 : 3190
const url = `http://127.0.0.1:${port}`
const secret = randomBytes(16).toString('hex')

const server = resolve(moduleDir, 'ssr/server.mjs')
const args = bun
  ? [
      '--no-install',
      `--preload=${resolve(moduleDir, 'modules/sdc_islands_bun/ssr/resolve.bun.mjs')}`,
      server,
    ]
  : [
      '--permission',
      '--allow-net',
      '--allow-worker',
      ...['modules', 'themes', 'sites/default/files', '../node_modules'].map(
        dir => `--allow-fs-read=${resolve(docroot, dir)}`,
      ),
      server,
    ]

async function startSidecar(socketPath = '') {
  // Node needs exact-path read (lstat) and write (bind/unlink) grants for the
  // socket lifecycle. --allow-net still covers its HTTP listener and probe.
  const childArgs
    = !bun && socketPath !== ''
      ? [
          ...args.slice(0, -1),
          `--allow-fs-read=${socketPath}`,
          `--allow-fs-write=${socketPath}`,
          args.at(-1),
        ]
      : args
  const child = spawn(bun ? 'bun' : process.execPath, childArgs, {
    env: {
      PATH: process.env.PATH,
      SDC_SSR_PORT: String(port),
      ...(socketPath !== '' ? { SDC_SSR_SOCKET: socketPath } : {}),
      SDC_SSR_WORKERS: '2',
      SDC_SSR_WORKER_MAX_RENDERS: '3',
      SDC_ISLANDS_SSR_SECRET: secret,
    },
    stdio: ['ignore', 'pipe', 'pipe'],
  })
  let log = ''
  child.stderr.on('data', chunk => (log += chunk))
  child.stdout.on('data', chunk => (log += chunk))
  await new Promise((ready, fail) => {
    child.stdout.on('data', chunk => String(chunk).includes('listening') && ready())
    child.on('exit', () => fail(new Error(`The sidecar did not start:\n${log}`)))
  })
  return { child, log: () => log }
}
async function stopSidecar(running) {
  if (!running || running.child.exitCode !== null || running.child.signalCode !== null)
    return
  const exited = once(running.child, 'exit')
  running.child.kill('SIGTERM')
  await exited
}

const running = await startSidecar()
const base = '/modules/custom/sdc_islands/tests/ssr/fixtures'
const run = `run-${process.pid}-${Date.now()}`
const runDir = resolve(here, 'fixtures', run)
mkdirSync(runDir)
for (const importer of [1, 2]) {
  writeFileSync(
    resolve(runDir, `importer-${importer}.mjs`),
    'await new Promise((done) => setTimeout(done, 200));\n'
    + 'const { default: value } = await import("sdc-islands-check/value");\n'
    + 'export default () => value;\n',
  )
}

function render(payload, headerSecret = secret) {
  return fetch(`${url}/render`, {
    method: 'POST',
    headers: {
      'content-type': 'application/json',
      ...(headerSecret ? { 'x-sdc-islands-secret': headerSecret } : {}),
    },
    body: JSON.stringify(payload),
  })
}

// The Preact renderer of sdc_islands_preact renders the importers (function
// components returning the value): renderers below tests/ are refused. The
// sidecar only needs the files, not the module enabled.
const canvas = '/modules/contrib/canvas/packages/astro-hydration/dist'
function payload(importer, target) {
  return {
    renderer: 'preact',
    ssr_module: '/modules/custom/sdc_islands/modules/sdc_islands_preact/ssr/renderers/preact.mjs',
    module: `${base}/${run}/importer-${importer}.mjs`,
    importMap: {
      imports: {
        'preact': `${canvas}/preact.module.js`,
        'preact-render-to-string': `${canvas}/preact-render-to-string.js`,
        'sdc-islands-check/value': `${base}/value-${target}.mjs`,
      },
    },
  }
}

let failed = 0
function check(ok, message) {
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${message}`)
  if (!ok)
    failed++
}

async function html(body) {
  const response = await render(body)
  return response.ok ? (await response.json()).html : `HTTP ${response.status}`
}

// A small built-in Node client because undici's fetch() does not accept a
// Unix socket path on every supported release.
function unixRequest(socketPath, method, path, body) {
  return new Promise((resolveRequest, reject) => {
    const request = nodeRequest(
      {
        socketPath,
        method,
        path,
        headers: {
          'x-sdc-islands-secret': secret,
          ...(body
            ? { 'content-type': 'application/json', 'content-length': Buffer.byteLength(body) }
            : {}),
        },
      },
      (response) => {
        let responseBody = ''
        response.setEncoding('utf8')
        response.on('data', chunk => (responseBody += chunk))
        response.on('end', () =>
          resolveRequest({ status: response.statusCode, body: responseBody }))
      },
    )
    request.on('error', reject)
    request.end(body)
  })
}

let unixRunning
let liveDaemon
let unixSocket = ''
let liveSocket = ''
let staleSocket = ''
try {
  const results = await Promise.all([payload(1, 'a'), payload(2, 'b')].map(html))
  const recycled = []
  for (let batch = 0; batch < 5; batch++) {
    recycled.push(...(await Promise.all([1, 2, 1, 2].map(i => html(payload(i, 'ab'[i - 1]))))))
  }
  check(
    results[0] === 'a' && results[1] === 'b',
    `concurrent renders use their own import map (got ${results.join(', ')})`,
  )
  const recycles = running.log().match(/SSR worker \d+ recycled/g)?.length ?? 0
  check(
    recycled.every((value, i) => value === 'ab'[i % 2]) && recycles > 0,
    `20 renders while recycling: ${recycled.filter(value => !/^[ab]$/.test(value)).length} failed, ${recycles} threads recycled`,
  )

  check((await render(payload(1, 'a'), '')).status === 403, 'no secret: 403')
  check((await render(payload(1, 'a'), `${secret}x`)).status === 403, 'wrong secret: 403')
  await stopSidecar(running)

  unixSocket = join(tmpdir(), `sdc-islands-check-${process.pid}-${Date.now()}.sock`)
  unixRunning = await startSidecar(unixSocket)
  const health = await unixRequest(unixSocket, 'GET', '/health')
  check(
    health.status === 200 && JSON.parse(health.body).authorized === true,
    'authorized /health over a Unix socket',
  )
  const rendered = await unixRequest(
    unixSocket,
    'POST',
    '/render',
    JSON.stringify(payload(1, 'a')),
  )
  check(
    rendered.status === 200 && JSON.parse(rendered.body).html === 'a',
    '/render over a Unix socket',
  )
  await stopSidecar(unixRunning)
  check(!existsSync(unixSocket), 'graceful shutdown removes the Unix socket')

  // A sidecar must not take a socket away from a daemon that answers on it.
  liveSocket = join(tmpdir(), `sdc-islands-check-live-${process.pid}-${Date.now()}.sock`)
  liveDaemon = createNetServer(connection => connection.end())
  await new Promise((ready, fail) => {
    liveDaemon.once('error', fail)
    liveDaemon.listen(liveSocket, ready)
  })
  const liveInode = lstatSync(liveSocket).ino
  let refused = false
  try {
    await stopSidecar(await startSidecar(liveSocket))
  }
  catch (error) {
    // Expected: the sidecar refuses to replace a live socket and exits.
    refused = /answered by a live daemon/.test(String(error?.message))
  }
  check(
    refused
    && existsSync(liveSocket)
    && lstatSync(liveSocket).ino === liveInode
    && liveDaemon.listening,
    'a live daemon\'s Unix socket is not displaced',
  )
  await new Promise(closed => liveDaemon.close(closed))
  liveDaemon = undefined
  rmSync(liveSocket, { force: true })

  // A daemon killed without cleanup leaves a stale socket file behind.
  staleSocket = join(tmpdir(), `sdc-islands-check-stale-${process.pid}-${Date.now()}.sock`)
  const crashed = spawn(
    process.execPath,
    [
      '-e',
      'require(\'node:net\').createServer(() => {}).listen(process.argv[1], () => console.log(\'ready\'))',
      staleSocket,
    ],
    { stdio: ['ignore', 'pipe', 'ignore'] },
  )
  await new Promise(ready => crashed.stdout.once('data', ready))
  const exited = once(crashed, 'exit')
  crashed.kill('SIGKILL')
  await exited
  const staleExists = existsSync(staleSocket) && lstatSync(staleSocket).isSocket()
  const recovered = await startSidecar(staleSocket)
  const recoveredHealth = await unixRequest(staleSocket, 'GET', '/health')
  check(
    staleExists
    && recoveredHealth.status === 200
    && JSON.parse(recoveredHealth.body).authorized === true,
    'a stale Unix socket left by a crash is replaced on startup',
  )
  await stopSidecar(recovered)
  check(!existsSync(staleSocket), 'a recovered Unix socket is removed on graceful shutdown')
}
finally {
  await stopSidecar(running)
  await stopSidecar(unixRunning)
  liveDaemon?.close()
  rmSync(runDir, { recursive: true, force: true })
  for (const socket of [unixSocket, liveSocket, staleSocket]) {
    if (socket !== '')
      rmSync(socket, { force: true })
  }
}
if (failed)
  console.log(running.log() + (unixRunning?.log() ?? ''))
process.exitCode = failed ? 1 : 0
