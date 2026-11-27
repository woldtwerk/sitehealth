import { EventEmitter } from 'node:events'
import { afterEach, beforeEach, expect, test, vi } from 'vite-plus/test'
import { RenderPool } from './pool.mjs'

/** A render thread that answers when the test says so. */
class FakeWorker extends EventEmitter {
  static count = 0
  threadId = ++FakeWorker.count
  bodies = []
  terminated = false

  postMessage(body) {
    this.bodies.push(body)
  }

  terminate() {
    this.terminated = true
    queueMicrotask(() => this.emit('exit', 1))
  }

  ready() {
    this.emit('message', { ready: true })
  }

  answer() {
    this.emit('message', { json: `"${this.threadId}:${this.bodies.at(-1)}"` })
  }
}

let workers
function pool(options) {
  return new RenderPool({
    size: 2,
    maxRenders: 1000,
    maxAge: 600_000,
    timeout: 1000,
    createWorker: () => {
      const worker = new FakeWorker()
      workers.push(worker)
      return worker
    },
    ...options,
  })
}
const live = () => workers.filter(worker => !worker.terminated)
const flush = () => vi.advanceTimersByTimeAsync(0)

beforeEach(() => {
  workers = []
  FakeWorker.count = 0
  vi.useFakeTimers()
  // No jitter: limits are exactly the configured ones.
  vi.spyOn(Math, 'random').mockReturnValue(0)
  vi.spyOn(console, 'log').mockImplementation(() => {})
})

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
})

test('recycles after maxRenders without losing capacity or in-flight renders', async () => {
  const renders = pool({ maxRenders: 2 })
  const [a, b] = workers
  a.ready()
  b.ready()
  const render = async (body, worker) => {
    const result = renders.run(body)
    expect(worker.bodies.at(-1)).toBe(body)
    worker.answer()
    return result
  }

  await expect(render('1', a)).resolves.toBe('"1:1"')
  await render('2', b)
  // a reached its limit: its successor starts, a keeps rendering meanwhile.
  await render('3', a)
  expect(workers).toHaveLength(3)
  const c = workers[2]

  const onB = renders.run('4')
  const onA = renders.run('5')
  expect(a.bodies.at(-1)).toBe('5')
  // c is ready: a takes no new job but finishes the one it has.
  c.ready()
  expect(a.terminated).toBe(false)
  a.answer()
  await expect(onA).resolves.toBe('"1:5"')
  await flush()
  expect(a.terminated).toBe(true)
  // b reaches its limit too.
  b.answer()
  await onB
  expect(workers).toHaveLength(4)
  const d = workers[3]
  // a's exit started nothing: c replaced it.
  expect(live()).toEqual([b, c, d])

  // b's last render hangs while d starts: the timeout kills b, and b's exit
  // starts nothing either, because d replaces it.
  await render('6', c)
  const stuck = renders.run('7')
  expect(b.bodies.at(-1)).toBe('7')
  d.ready()
  const timedOut = expect(stuck).rejects.toMatchObject({ status: 504 })
  await vi.advanceTimersByTimeAsync(1000)
  await timedOut
  await vi.advanceTimersByTimeAsync(2000)
  expect(live()).toEqual([c, d])
  expect(workers).toHaveLength(4)
})

test('keeps the status a worker reports with its error', async () => {
  const renders = pool()
  const [a] = workers
  a.ready()
  const result = renders.run('1')
  a.emit('message', { error: 'Cannot find package', status: 503 })
  await expect(result).rejects.toMatchObject({ message: 'Cannot find package', status: 503 })
})

test('recycles after maxAge and retries a successor that fails to start', async () => {
  const renders = pool({ size: 1, maxAge: 10_000 })
  const [a] = workers
  a.ready()

  vi.advanceTimersByTime(10_000)
  const first = renders.run('1')
  a.answer()
  await first
  expect(workers).toHaveLength(2)
  const b = workers[1]

  // The successor dies before it is ready (a broken import): a keeps
  // rendering, and a new successor is tried after the respawn delay.
  b.terminated = true
  b.emit('exit', 1)
  const second = renders.run('2')
  a.answer()
  await expect(second).resolves.toBe('"1:2"')
  await vi.advanceTimersByTimeAsync(1000)
  expect(workers).toHaveLength(3)
  const c = workers[2]
  c.ready()
  await flush()
  expect(a.terminated).toBe(true)
  expect(live()).toEqual([c])

  const third = renders.run('3')
  c.answer()
  await expect(third).resolves.toBe('"3:3"')
})
