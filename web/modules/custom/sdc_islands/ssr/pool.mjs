// A fixed number of render threads (worker.mjs), each rendering one payload
// at a time.
//
// A render is synchronous JavaScript, so a timer in the same thread cannot
// stop one that never returns (an infinite loop in a component). Rendering in
// workers keeps the HTTP thread free: when a request's deadline passes, its
// worker is terminated and replaced, and the request gets a timeout error.
// Errors carry the HTTP status the sidecar answers with: 503 when the request
// never got a thread (all busy or none ready) or its thread died, 504 when its
// render ran out of time. An error a thread reports with a status (a renderer
// that cannot be loaded, 503, see handler.mjs) keeps it. A component's own
// error has none and is answered with 500.
//
// Workers are also recycled after a number of renders or an age. That bounds
// the module cache (every edit of a component adds a content-hashed module
// that is never unloaded) and how long module-level state a component left
// behind can live. A recycled thread keeps rendering until its successor is
// ready, then finishes its current render and exits, so capacity never drops.
import { Worker } from 'node:worker_threads'

const WORKER_URL = new URL('./worker.mjs', import.meta.url)

// A worker that dies before it is ready (a broken import) is replaced after
// this delay instead of in a tight loop.
const RESPAWN_DELAY = 1000

// Each thread's limits are up to this fraction below the configured ones.
// Threads start together and share the load round-robin, so without it they
// would all be recycled, and render cold, at the same time.
const JITTER = 0.2

const poolError = (message, status) => Object.assign(new Error(message), { status })

export class RenderPool {
  #idle = []
  #queue = []

  /**
   * @param {object} options
   * @param {number} options.size Number of render threads.
   * @param {number} options.maxRenders Renders after which a thread is recycled.
   * @param {number} options.maxAge Age in ms after which a thread is recycled.
   * @param {number} options.timeout Deadline of a request in ms, queueing included.
   * @param {string[]} [options.preload] Modules each thread imports first.
   * @param {(workerData: object) => Worker} [options.createWorker] Starts a
   *   thread; replaceable for tests.
   */
  constructor({
    size,
    maxRenders,
    maxAge,
    timeout,
    preload = [],
    createWorker = workerData => new Worker(WORKER_URL, { workerData }),
  }) {
    this.maxRenders = maxRenders
    this.maxAge = maxAge
    this.timeout = timeout
    this.preload = preload
    this.createWorker = createWorker
    for (let i = 0; i < size; i++) this.#spawn(null)
  }

  /**
   * Renders a JSON payload in the next free thread.
   *
   * @param {string} body The payload as JSON.
   * @returns {Promise<string>} The result as JSON.
   */
  run(body) {
    return new Promise((resolve, reject) => {
      const job = { body, resolve, reject, slot: null }
      job.timer = setTimeout(() => this.#expire(job), this.timeout)
      this.#queue.push(job)
      this.#dispatch()
    })
  }

  /**
   * Starts a thread.
   *
   * @param {object|null} predecessor The thread this one replaces: it is
   *   drained once this one is ready.
   */
  #spawn(predecessor) {
    const worker = this.createWorker({ preload: this.preload })
    const scale = 1 - Math.random() * JITTER
    const slot = {
      worker,
      ready: false,
      renders: 0,
      maxRenders: Math.max(1, Math.round(this.maxRenders * scale)),
      expires: Infinity,
      job: null,
      // Terminating: late answers are ignored.
      retired: false,
      // Takes no new jobs; exits after the current one.
      draining: false,
      successor: null,
    }
    if (predecessor)
      predecessor.successor = slot
    worker.on('message', (message) => {
      // A late answer of a thread that is being terminated.
      if (slot.retired)
        return
      if (message?.ready) {
        slot.ready = true
        slot.started = Date.now()
        slot.expires = slot.started + this.maxAge * scale
        if (predecessor)
          this.#drain(predecessor)
        this.#release(slot)
        return
      }
      const job = slot.job
      slot.job = null
      slot.renders++
      if (job) {
        clearTimeout(job.timer)
        if (typeof message?.json === 'string')
          job.resolve(message.json)
        else job.reject(poolError(message?.error ?? 'Render failed', message?.status))
      }
      this.#release(slot)
    })
    worker.on('error', error => console.error('SSR worker failed:', error))
    worker.on('exit', () => {
      slot.retired = true
      this.#idle = this.#idle.filter(idle => idle !== slot)
      if (slot.job) {
        clearTimeout(slot.job.timer)
        slot.job.reject(poolError('SSR worker exited during the render', 503))
      }
      // Recycled: the successor is running or starting already.
      if (slot.successor)
        return
      if (slot.ready)
        this.#spawn(null)
      // A successor that never got ready is retried, still replacing the
      // thread that keeps rendering meanwhile.
      else setTimeout(() => this.#spawn(predecessor), RESPAWN_DELAY)
    })
  }

  /** Makes a thread available again, or ends it if it is being drained. */
  #release(slot) {
    if (slot.draining) {
      this.#retire(slot)
      return
    }
    if (
      slot.successor === null
      && (slot.renders >= slot.maxRenders || Date.now() >= slot.expires)
    ) {
      console.log(
        `SSR worker ${slot.worker.threadId} recycled after ${slot.renders} renders and ${Math.round((Date.now() - slot.started) / 1000)}s`,
      )
      this.#spawn(slot)
    }
    this.#idle.push(slot)
    this.#dispatch()
  }

  #dispatch() {
    while (this.#idle.length > 0 && this.#queue.length > 0) {
      const slot = this.#idle.shift()
      const job = this.#queue.shift()
      slot.job = job
      job.slot = slot
      slot.worker.postMessage(job.body)
    }
  }

  #expire(job) {
    const slot = job.slot
    if (slot === null) {
      this.#queue = this.#queue.filter(queued => queued !== job)
      job.reject(poolError(`No SSR worker free within ${this.timeout}ms`, 503))
      return
    }
    job.reject(poolError(`SSR timeout after ${this.timeout}ms`, 504))
    // Still rendering: the thread may be stuck in a loop that never yields,
    // so it is replaced (on "exit") rather than waited for.
    slot.job = null
    this.#retire(slot)
  }

  /** Stops giving a recycled thread jobs; it exits after its current one. */
  #drain(slot) {
    slot.draining = true
    this.#idle = this.#idle.filter(idle => idle !== slot)
    if (slot.job === null)
      this.#retire(slot)
  }

  /** Terminates a thread; its "exit" handler starts a replacement if needed. */
  #retire(slot) {
    if (slot.retired)
      return
    slot.retired = true
    slot.worker.terminate()
  }
}
