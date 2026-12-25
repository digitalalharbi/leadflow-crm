/**
 * The promise "a clipped name shows in full on hover", kept in one place for every screen.
 *
 * A text cut with an ellipsis gets its whole text as a tooltip the moment the pointer (or the keyboard focus) reaches it,
 * unless somebody already named it. Screens still write their own `title` where the full text is not the clipped one.
 */
const MARK = 'data-full-auto'

/** The clipped element at or above `start`, or null; stops at the first element that clips. */
function clippedAt(start: Element | null): HTMLElement | null {
  for (let el = start; el instanceof HTMLElement && el !== document.body; el = el.parentElement) {
    if (el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).textOverflow === 'ellipsis') return el
  }

  return null
}

export function nameClipped(target: EventTarget | null): void {
  const el = clippedAt(target instanceof Element ? target : null)
  if (!el) return
  // Ours is refreshed each time (the text may have changed since); a title somebody wrote, on it or around it, is left alone.
  if (!el.hasAttribute(MARK) && el.closest('[title]')) return
  const text = (el.textContent ?? '').replace(/\s+/g, ' ').trim()
  if (text === '') return
  el.title = text
  el.setAttribute(MARK, '')
}

export function installFullTextOnHover(root: Document = document): () => void {
  const on = (event: Event) => nameClipped(event.target)
  root.addEventListener('pointerover', on, { passive: true })
  root.addEventListener('focusin', on)

  return () => { root.removeEventListener('pointerover', on); root.removeEventListener('focusin', on) }
}
