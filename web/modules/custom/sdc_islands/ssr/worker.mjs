import { pathToFileURL } from 'node:url'
// One render thread of the sidecar's pool (pool.mjs). It lives across
// requests, so the modules it imported stay warm, and renders one payload at
// a time: the pool posts the next one only after this one answered.
//
// Messages: in, the request body (a JSON payload string); out,
// { ready: true } once, then { json } or { error, status? } per payload
// (status: see pool.mjs).
import { parentPort, workerData } from 'node:worker_threads'

// Bun does not run --preload modules in workers, so the pool passes them on:
// sdc_islands_bun's resolve.bun.mjs registers its module plugin per thread.
for (const path of workerData?.preload ?? []) {
  await import(pathToFileURL(path).href)
}
// Node's module hooks are per thread too (registerHooks in resolve.mjs).
await import('./resolve.mjs')
await import('./fetch-scope.mjs')
const { render } = await import('./handler.mjs')

// The builtin block in resolve.mjs works on import resolution only;
// process.getBuiltinModule() would hand component code node:net,
// node:worker_threads and friends without resolving anything. None of the
// packages the sidecar loads uses it, so it is removed before any renderer or
// component module runs in this thread.
delete process.getBuiltinModule

parentPort.on('message', async (body) => {
  try {
    parentPort.postMessage({ json: JSON.stringify(await render(JSON.parse(body))) })
  }
  catch (error) {
    console.error(error)
    parentPort.postMessage({
      error: String(error?.message ?? error),
      ...(error?.status ? { status: error.status } : {}),
    })
  }
})
parentPort.postMessage({ ready: true })
