import type { Page, Route } from '@playwright/test'

/**
 * The states a screen has to survive besides "a little data": loading, failing, empty, and far too much.
 * Each is a network shaping rule on `/api/v1/**`, applied before navigation, so the real screen runs against it.
 */
export type QaState = 'normal' | 'loading' | 'error' | 'empty' | 'stress'

const LONG = ' — اسم طويل جدا يتجاوز عرض البطاقة ويختبر القص مع إظهار الاسم كاملا عند التمرير فوق العنصر وعند اللمس المطول'
const NAMEY = /(^|_)(name|title|label|full_name|company|campaign|project|subject|description)$/i
const AMOUNTY = /(count|total|spend|cost|revenue|value|amount|leads|clicks|impressions|sales|budget)/i

function stress(value: unknown, key = ''): unknown {
  if (Array.isArray(value)) return value.map((v) => stress(v, key))
  if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value as Record<string, unknown>).map(([k, v]) => [k, stress(v, k)]))
  if (typeof value === 'string' && NAMEY.test(key) && value.length > 1 && value.length < 80 && !/^[0-9a-f-]{20,}$/i.test(value)) return value + LONG
  if (typeof value === 'number' && Number.isFinite(value) && AMOUNTY.test(key) && !/(percent|rate|ratio|pct|id)$/i.test(key)) return Math.abs(value) < 1e6 ? Math.round(value * 100_000 + 987_654_321) : value
  return value
}

/** An empty envelope that keeps the shape of the real one: lists become [], numbers 0 are left to the screen to mark as absent. */
function empty(value: unknown): unknown {
  if (Array.isArray(value)) return []
  if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value as Record<string, unknown>).map(([k, v]) => [k, Array.isArray(v) ? [] : v && typeof v === 'object' && !/(permission|user|branding|tenant|subscription|features|settings|meta)/i.test(k) ? empty(v) : v]))
  return value
}

export async function applyState(page: Page, state: QaState) {
  if (state === 'normal') return
  await page.route('**/api/v1/**', async (route: Route) => {
    const req = route.request()
    const url = req.url()
    // The session and the shell must still work, or every state would just be "signed out".
    if (req.method() !== 'GET' || /\/auth\/|\/branding|\/broadcasting|\/csrf/.test(url)) return route.continue()
    if (state === 'loading') {
      await new Promise((r) => setTimeout(r, 6_000))
      return route.continue()
    }
    if (state === 'error') return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ success: false, message: 'SQLSTATE[HY000] internal secret detail', data: null }) })
    const response = await route.fetch()
    let body: unknown
    try { body = await response.json() } catch { return route.fulfill({ response }) }
    const data = body as { data?: unknown }
    const shaped = state === 'empty' ? { ...(body as object), data: empty(data.data) } : stress(body)
    return route.fulfill({ response, json: shaped })
  })
}
