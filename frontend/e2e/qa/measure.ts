import type { Page } from '@playwright/test'

/**
 * What the QA sweep asks of a rendered screen. Runs inside the page, so it is plain DOM code with no imports.
 * Hard findings fail the sweep; soft findings are written to the report and fail only with QA_STRICT=1, because
 * they are judgements about layout balance that need a look, not facts about breakage.
 */
export interface Finding {
  kind: string
  hard: boolean
  detail: string
}

export async function measure(page: Page): Promise<Finding[]> {
  return page.evaluate(() => {
    const out: { kind: string; hard: boolean; detail: string }[] = []
    const vw = document.documentElement.clientWidth
    const label = (el: Element) => {
      const id = el.getAttribute('data-testid')
      const text = (el.textContent ?? '').trim().replace(/\s+/g, ' ').slice(0, 40)
      return `${el.tagName.toLowerCase()}${id ? `[${id}]` : ''}${text ? ` "${text}"` : ''}`
    }
    const visible = (el: Element) => {
      const r = el.getBoundingClientRect()
      const s = getComputedStyle(el)
      // 1px boxes are screen-reader-only text (sr-only): not drawn, so not measured.
      return r.width > 2 && r.height > 2 && s.visibility !== 'hidden' && s.display !== 'none' && Number(s.opacity) > 0.01
    }
    const clippedByAncestor = (el: Element) => {
      for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
        const o = getComputedStyle(p)
        if (/(hidden|auto|scroll|clip)/.test(o.overflowX)) return true
      }
      return false
    }

    // 1. The page scrolls sideways.
    const over = document.documentElement.scrollWidth - vw
    if (over > 1) out.push({ kind: 'page-overflow-x', hard: true, detail: `scrollWidth exceeds the window by ${over}px` })

    // 2. Something is drawn outside the window and nothing clips it.
    const offenders: string[] = []
    for (const el of Array.from(document.body.querySelectorAll('*'))) {
      if (offenders.length >= 6) break
      if (!visible(el) || ['SCRIPT', 'STYLE', 'PATH', 'SVG', 'G'].includes(el.tagName.toUpperCase())) continue
      if (getComputedStyle(el).position === 'fixed') continue
      const r = el.getBoundingClientRect()
      if ((r.right > vw + 1 || r.left < -1) && !clippedByAncestor(el)) offenders.push(`${label(el)} [${Math.round(r.left)}..${Math.round(r.right)}] of ${vw}`)
    }
    if (offenders.length) out.push({ kind: 'element-outside-window', hard: true, detail: offenders.join(' ; ') })

    // 3. A native list.
    const selects = document.querySelectorAll('select, datalist')
    if (selects.length) out.push({ kind: 'native-select', hard: true, detail: `${selects.length} native select/datalist in the page` })

    // 4. Text the user must never see: a raw key, a placeholder, a JS value.
    const bad: string[] = []
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
      const t = (n.textContent ?? '').trim()
      const parent = n.parentElement
      if (!t || !parent || ['SCRIPT', 'STYLE', 'NOSCRIPT'].includes(parent.tagName)) continue
      // `{{name}}` is shown on purpose where a template is edited or previewed (textarea, input, template cards); anywhere else it is a leak.
      const inTemplate = !!parent.closest('textarea, input, [data-testid*="template"], [data-testid*="preview"]') || /textarea|input/i.test(parent.tagName)
      if (/\b(NaN|undefined|Infinity)\b|\[object |%\{|\bnull\b/.test(t) || (!inTemplate && /\{\{|\}\}/.test(t) && !/\{\{\s*\w+\s*\}\}.{20,}/.test(t)) || /^[a-z][a-zA-Z]*(\.[a-zA-Z_]+){2,}$/.test(t)) bad.push(`"${t.slice(0, 50)}" in ${label(parent)}`)
      if (bad.length >= 5) break
    }
    if (bad.length) out.push({ kind: 'raw-text', hard: true, detail: bad.join(' ; ') })

    // 5. A name cut with an ellipsis that gives no way to read it in full.
    const noTitle: string[] = []
    for (const el of Array.from(document.body.querySelectorAll<HTMLElement>('*'))) {
      if (noTitle.length >= 6) break
      const s = getComputedStyle(el)
      if (s.textOverflow !== 'ellipsis' || !visible(el)) continue
      if (el.scrollWidth <= el.clientWidth + 1) continue
      const hasFull = el.title || el.getAttribute('aria-label') || el.closest('[title]') || el.querySelector('[title]') || el.closest('[data-full]')
      if (!hasFull) noTitle.push(label(el))
    }
    if (noTitle.length) out.push({ kind: 'ellipsis-without-full-name', hard: true, detail: noTitle.join(' ; ') })

    // 6. Text cut off with no ellipsis and no scroll (a clipped name that cannot be read at all).
    const clipped: string[] = []
    for (const el of Array.from(document.body.querySelectorAll<HTMLElement>('h1,h2,h3,h4,button,a,[role=tab],label,p,span'))) {
      if (clipped.length >= 6) break
      if (!visible(el) || !el.textContent?.trim()) continue
      const s = getComputedStyle(el)
      if (/(hidden|clip)/.test(s.overflowX) && s.textOverflow !== 'ellipsis' && el.scrollWidth > el.clientWidth + 2 && s.whiteSpace !== 'normal') clipped.push(label(el))
    }
    if (clipped.length) out.push({ kind: 'text-clipped-silently', hard: true, detail: clipped.join(' ; ') })

    // 7. Touch targets on a phone: below 24px either way is unreachable (WCAG 2.2 AA minimum), below 32 is a soft finding.
    if (vw <= 768) {
      const tiny: string[] = []
      const small: string[] = []
      for (const el of Array.from(document.body.querySelectorAll<HTMLElement>('button, a[href], [role=button], [role=tab], input:not([type=hidden]), textarea'))) {
        if (!visible(el)) continue
        if ((el as HTMLInputElement).type === 'checkbox' || (el as HTMLInputElement).type === 'radio') continue
        const r = el.getBoundingClientRect()
        if (r.height < 24 || r.width < 24) { if (tiny.length < 6) tiny.push(`${label(el)} ${Math.round(r.width)}x${Math.round(r.height)}`) }
        else if (r.height < 32 && small.length < 6) small.push(`${label(el)} ${Math.round(r.width)}x${Math.round(r.height)}`)
      }
      if (tiny.length) out.push({ kind: 'touch-target-below-24', hard: true, detail: tiny.join(' ; ') })
      if (small.length) out.push({ kind: 'touch-target-below-32', hard: false, detail: small.join(' ; ') })
    }

    // 8. Balance: cards of one grid row of different heights, and rows that do not reach the container's width (holes).
    const unequal: string[] = []
    const holes: string[] = []
    for (const grid of Array.from(document.body.querySelectorAll<HTMLElement>('*'))) {
      const s = getComputedStyle(grid)
      if (s.display !== 'grid' || !visible(grid)) continue
      const kids = Array.from(grid.children).filter((c) => visible(c) && getComputedStyle(c).position !== 'absolute') as HTMLElement[]
      if (kids.length < 2) continue
      const rows = new Map<number, HTMLElement[]>()
      kids.forEach((k) => { const top = Math.round(k.getBoundingClientRect().top / 4); rows.set(top, [...(rows.get(top) ?? []), k]) })
      const gr = grid.getBoundingClientRect()
      const padL = parseFloat(s.paddingLeft) || 0
      const padR = parseFloat(s.paddingRight) || 0
      const inner = gr.width - padL - padR
      for (const row of rows.values()) {
        if (row.length >= 2) {
          const hs = row.map((k) => k.getBoundingClientRect().height)
          if (Math.max(...hs) - Math.min(...hs) > 3 && unequal.length < 5) unequal.push(`${label(grid)} row of ${row.length}: ${hs.map(Math.round).join('/')}`)
        }
        const left = Math.min(...row.map((k) => k.getBoundingClientRect().left))
        const right = Math.max(...row.map((k) => k.getBoundingClientRect().right))
        if (inner > 200 && (right - left) < inner * 0.8 && kids.length > row.length && holes.length < 5) holes.push(`${label(grid)} row of ${row.length} fills ${Math.round(((right - left) / inner) * 100)}%`)
      }
    }
    if (unequal.length) out.push({ kind: 'unequal-card-heights', hard: false, detail: unequal.join(' ; ') })
    if (holes.length) out.push({ kind: 'layout-hole', hard: false, detail: holes.join(' ; ') })

    // 9. A tab or card the user can press that has no accessible name.
    const nameless: string[] = []
    for (const el of Array.from(document.body.querySelectorAll<HTMLElement>('button, [role=button], [role=tab], a[href]'))) {
      if (!visible(el) || nameless.length >= 5) continue
      const name = (el.textContent ?? '').trim() || el.getAttribute('aria-label') || el.getAttribute('title') || el.querySelector('img[alt]')?.getAttribute('alt')
      if (!name) nameless.push(label(el))
    }
    if (nameless.length) out.push({ kind: 'control-without-name', hard: true, detail: nameless.join(' ; ') })

    return out
  })
}
