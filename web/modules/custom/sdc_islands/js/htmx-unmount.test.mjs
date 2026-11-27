import { afterEach, beforeEach, expect, test, vi } from 'vite-plus/test'

// No DOM library here: a document that is an EventTarget, and islands that
// behave like Astro's (unmount() sends astro:unmount only when disconnected).
function island(localName = 'canvas-island') {
  const element = Object.assign(new EventTarget(), { localName, isConnected: true })
  element.unmount = vi.fn(() => {
    if (!element.isConnected)
      element.dispatchEvent(new CustomEvent('astro:unmount'))
  })
  return element
}

// htmx's cleanUpElement(): one event per removed element, the element first.
function cleanUp(element, ...descendants) {
  for (const target of [element, ...descendants]) {
    const event = new Event('htmx:beforeCleanupElement', { bubbles: true })
    Object.defineProperty(event, 'target', { value: target })
    document.dispatchEvent(event)
  }
}

const flush = () => new Promise(resolve => queueMicrotask(resolve))

beforeEach(async () => {
  vi.stubGlobal('document', new EventTarget())
  vi.resetModules()
  await import('./htmx-unmount.ts')
})

afterEach(() => vi.unstubAllGlobals())

test('islands in removed content, at any depth, get astro:unmount', async () => {
  const outer = island('astro-island')
  const inner = island()
  const unmounted = vi.fn()
  outer.addEventListener('astro:unmount', unmounted)
  inner.addEventListener('astro:unmount', unmounted)
  outer.isConnected = inner.isConnected = false
  const wrapper = { localName: 'div' }

  cleanUp(wrapper, outer, inner)
  await flush()

  expect(unmounted).toHaveBeenCalledTimes(2)
})

test('an island that is still connected after the swap keeps its root', async () => {
  const moved = island()
  const unmounted = vi.fn()
  moved.addEventListener('astro:unmount', unmounted)

  cleanUp(moved)
  await flush()

  expect(moved.unmount).toHaveBeenCalledOnce()
  expect(unmounted).not.toHaveBeenCalled()
})

test('Astro\'s pending view transition listener is dropped', async () => {
  const removed = island()
  removed.isConnected = false
  const afterSwap = vi.fn()
  removed.unmount = afterSwap
  document.addEventListener('astro:after-swap', afterSwap, { once: true })

  cleanUp(removed)
  await flush()
  document.dispatchEvent(new Event('astro:after-swap'))

  expect(afterSwap).toHaveBeenCalledOnce()
})

test('other elements and not yet upgraded islands are ignored', async () => {
  const plain = { localName: 'div', unmount: vi.fn() }
  const pending = { localName: 'canvas-island' }

  cleanUp(plain, pending)
  await flush()

  expect(plain.unmount).not.toHaveBeenCalled()
})
