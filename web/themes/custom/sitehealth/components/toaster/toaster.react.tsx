import { useEffect, useLayoutEffect, useRef } from 'react'
import { toast } from 'sonner'
import { Toaster } from '../../ui/sonner'

interface Props {
  labels: { notifications: string, close: string }
}

// One element per message: marked by the theme's status-messages.html.twig, or
// added by Drupal.Message (with an ID, the content directly inside).
const MESSAGE = '[data-drupal-message], [data-drupal-message-id]'

/** The messages not shown yet: `root` itself or below it. */
function newMessages(root: Element): Element[] {
  const found = Array.from(root.querySelectorAll(MESSAGE))
  if (root.matches(MESSAGE)) {
    found.unshift(root)
  }
  return found.filter(element => element.isConnected
    && !element.hasAttribute('data-toasted')
    && element.closest('[data-drupal-messages]'))
}

/** The content of a message as a toast: DOM nodes, which may be long. */
function MessageContent({ nodes }: { nodes: Node[] }) {
  const ref = useRef<HTMLDivElement>(null)
  // A layout effect, so sonner measures the toast with its content. Copies, so
  // a remount does not come up empty.
  useLayoutEffect(() => {
    ref.current?.replaceChildren(...nodes.map(node => node.cloneNode(true)))
  }, [nodes])
  return <div ref={ref} className="max-h-[25svh] overflow-auto [&_a]:underline [&_ul]:list-disc [&_ul]:pl-4" />
}

/**
 * The Drupal status messages as toasts. The Toaster and every toast() call are
 * in this island, so they share one sonner instance. The server-rendered
 * messages stay in the page (Drupal.Message.remove() needs them); the
 * data-toaster attribute on <html> hides them.
 */
export default function MessageToaster({ labels }: Props) {
  // The Toaster is a child: it has subscribed when this effect runs.
  useEffect(() => {
    // Toasts that stay as long as their message is in the page.
    const persistent = new Map<Element, string | number>()

    function show(message: Element) {
      message.setAttribute('data-toasted', '')
      const type = message.closest('[data-drupal-message-type]')?.getAttribute('data-drupal-message-type')
      // Copied now: the message may be gone before the toast renders. A theme
      // may put the screen reader heading inside the message.
      const nodes = Array.from(message.childNodes)
        .filter(node => !(node instanceof Element && node.matches('h2.visually-hidden')))
        .map(node => node.cloneNode(true))
      const content = <MessageContent nodes={nodes} />
      if (type === 'error' || type === 'warning') {
        persistent.set(message, toast[type](content, { duration: Infinity, closeButton: true }))
      }
      else if (type === 'status') {
        toast.success(content)
      }
      else {
        toast(content)
      }
    }

    // The body, not #main: admin pages replace #main itself.
    const observer = new MutationObserver((records) => {
      let removed = false
      for (const record of records) {
        removed ||= record.removedNodes.length > 0
        for (const node of record.addedNodes) {
          if (node instanceof Element) {
            newMessages(node).forEach(show)
          }
        }
      }
      if (!removed) {
        return
      }
      // Navigation or Drupal.Message removed them: no stale errors.
      for (const [message, id] of persistent) {
        if (!message.isConnected) {
          toast.dismiss(id)
          persistent.delete(message)
        }
      }
    })
    observer.observe(document.body, { childList: true, subtree: true })
    newMessages(document.body).forEach(show)
    // Last: if anything above fails, the messages stay visible inline.
    document.documentElement.setAttribute('data-toaster', '')

    return () => {
      observer.disconnect()
      document.documentElement.removeAttribute('data-toaster')
    }
  }, [])

  return <Toaster containerAriaLabel={labels.notifications} toastOptions={{ closeButtonAriaLabel: labels.close }} />
}
