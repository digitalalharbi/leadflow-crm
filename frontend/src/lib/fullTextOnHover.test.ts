import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { installFullTextOnHover } from './fullTextOnHover'

const LONG = 'مشروع بواسق الشمال المرحلة الثانية'

/** jsdom lays nothing out, so the two widths are stated. */
function clip(html: string, scroll = 300, client = 100): HTMLElement {
  document.body.innerHTML = html
  const el = document.querySelector<HTMLElement>('[data-t]')!
  el.style.textOverflow = 'ellipsis'
  Object.defineProperty(el, 'scrollWidth', { value: scroll, configurable: true })
  Object.defineProperty(el, 'clientWidth', { value: client, configurable: true })

  return el
}
const hover = (el: Element) => el.dispatchEvent(new Event('pointerover', { bubbles: true }))

describe('full text on hover', () => {
  let remove = () => {}
  beforeEach(() => { remove = installFullTextOnHover() })
  afterEach(() => { remove(); document.body.innerHTML = '' })

  it('names a clipped text, also when the pointer is on something inside it', () => {
    const el = clip(`<p data-t><b>${LONG}</b></p>`)
    hover(el.querySelector('b')!)
    expect(el.title).toBe(LONG)
  })

  it('follows the text when it changes', () => {
    const el = clip(`<p data-t>${LONG}</p>`)
    hover(el)
    el.textContent = 'اسم آخر'
    hover(el)
    expect(el.title).toBe('اسم آخر')
  })

  it('leaves alone a text that fits and one that already has a name', () => {
    const fits = clip(`<p data-t>${LONG}</p>`, 100, 100)
    hover(fits)
    expect(fits.hasAttribute('title')).toBe(false)

    const named = clip(`<div title="الاسم الرسمي"><p data-t>${LONG}</p></div>`)
    hover(named)
    expect(named.hasAttribute('title')).toBe(false)
  })
})
