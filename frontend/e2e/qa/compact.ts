import type { Page } from '@playwright/test'
import type { CompactMetrics } from '../../src/test/compactRatchet'

/**
 * What "compact" means as numbers, measured in the page. scrollHeight/innerHeight alone says how long a page is, not why:
 * ten tiny cards and two giant ones are the same length. These count the things a person feels.
 */
export async function measureCompact(page: Page): Promise<Omit<CompactMetrics, 'loadMs'>> {
  return page.evaluate(() => {
    const vw = document.documentElement.clientWidth
    const vh = window.innerHeight
    const visible = (el: Element) => {
      const r = el.getBoundingClientRect()
      const s = getComputedStyle(el)
      return r.width > 2 && r.height > 2 && s.visibility !== 'hidden' && s.display !== 'none' && Number(s.opacity) > 0.01
    }
    const all = Array.from(document.body.querySelectorAll<HTMLElement>('*')).filter((e) => !['SCRIPT', 'STYLE', 'PATH', 'SVG', 'G', 'DEFS', 'CIRCLE', 'RECT', 'LINE', 'POLYLINE'].includes(e.tagName.toUpperCase()) && visible(e))
    const main = document.querySelector<HTMLElement>('main, [role=main]') ?? document.body
    const isCard = (el: HTMLElement) => {
      const s = getComputedStyle(el)
      const border = ['Top', 'Right', 'Bottom', 'Left'].some((k) => parseFloat((s as unknown as Record<string, string>)[`border${k}Width`]) > 0 && (s as unknown as Record<string, string>)[`border${k}Style`] !== 'none')
      const radius = parseFloat(s.borderTopLeftRadius) >= 6
      const bg = s.backgroundColor !== 'rgba(0, 0, 0, 0)' && s.backgroundColor !== 'transparent'
      return radius && (border || (bg && s.boxShadow !== 'none'))
    }
    const cards = all.filter((e) => main.contains(e) && e !== main && isCard(e) && e.getBoundingClientRect().width >= 120)

    // Big blocks: cards over 200px high that hold no other such card (a page-sized wrapper is a layout, not a block).
    const big = cards.filter((c) => c.getBoundingClientRect().height > 200)
    const bigBlocks = big.filter((c) => !big.some((o) => o !== c && c.contains(o))).length

    // Cards inside cards.
    const nestedCards = cards.filter((c) => cards.some((o) => o !== c && o.contains(c))).length

    // Scroll areas other than the page: a real overflow, not a declaration.
    const scrollAreas = all.filter((e) => {
      if (e === document.documentElement || e === document.body) return false
      const s = getComputedStyle(e)
      return /(auto|scroll)/.test(s.overflowY) && e.scrollHeight > e.clientHeight + 4 && e.clientHeight > 40
    }).length

    // Wasted space: sample the main area on a grid; a point is "wasted" when the element under it is a bare container
    // (no text of its own, not a control, not a card, not a drawing).
    const mr = main.getBoundingClientRect()
    let seen = 0
    let bare = 0
    const x0 = Math.max(0, mr.left)
    const x1 = Math.min(vw, mr.right)
    const y1 = Math.min(vh, mr.bottom)
    for (let y = Math.max(0, mr.top) + 8; y < y1; y += 24) {
      for (let x = x0 + 8; x < x1; x += 24) {
        const el = document.elementFromPoint(x, y) as HTMLElement | null
        if (!el) continue
        seen++
        const hasText = Array.from(el.childNodes).some((n) => n.nodeType === 3 && (n.textContent ?? '').trim())
        const control = el.closest('button, a, input, textarea, select, [role=button], [role=tab], svg, img, canvas, table')
        if (!hasText && !control && !isCard(el) && !el.closest('[class*=card], [class*=Card]')) bare++
      }
    }
    const wastedPct = seen ? Math.round((bare / seen) * 100) : 0

    // Controls the person cannot reach: drawn outside the window sideways, or covered / clipped at their own centre.
    let unreachable = 0
    for (const el of Array.from(document.body.querySelectorAll<HTMLElement>('button, a[href], [role=button], [role=tab], input:not([type=hidden]), textarea'))) {
      if (!visible(el) || getComputedStyle(el).position === 'fixed') continue
      const r = el.getBoundingClientRect()
      if (r.right < 0 || r.left > vw) { unreachable++; continue }
      // Only judge what is inside the window vertically; the rest is reached by scrolling.
      if (r.top < 0 || r.bottom > vh) continue
      const hit = document.elementFromPoint(Math.min(Math.max(r.left + r.width / 2, 0), vw - 1), r.top + r.height / 2)
      if (hit && hit !== el && !el.contains(hit) && !hit.contains(el)) unreachable++
    }

    // Content cut by a fixed box with neither an ellipsis nor a scroll.
    const clipped = all.filter((e) => {
      const s = getComputedStyle(e)
      return /(hidden|clip)/.test(s.overflowY) && s.textOverflow !== 'ellipsis' && e.scrollHeight > e.clientHeight + 3 && e.clientHeight > 0 && !/^(HTML|BODY)$/.test(e.tagName) && !e.matches('[class*=line-clamp]') && s.display !== 'inline'
    }).length

    // Beyond the window edge with nothing to clip it.
    let outside = 0
    for (const e of all) {
      if (getComputedStyle(e).position === 'fixed') continue
      const r = e.getBoundingClientRect()
      if (r.right > vw + 1 || r.left < -1) {
        let clippedBy = false
        for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) if (/(hidden|auto|scroll|clip)/.test(getComputedStyle(p).overflowX)) { clippedBy = true; break }
        if (!clippedBy) outside++
      }
    }
    const doc = document.documentElement
    return { screens: Math.round((doc.scrollHeight / vh) * 100) / 100, bigBlocks, nestedCards, scrollAreas, wastedPct, unreachable, clipped, outside }
  })
}
