// Layout guard for the compact workspace. Not part of CI (it needs a running dev server):
//   node scripts/layout-guard.mjs http://localhost:5173 [outDir] [ar|en] [light|dark] [w1,w2,...]
// Fails (exit 1) on page-level horizontal scroll, an element that sticks out past the viewport edge,
// or a scroll area nested inside the page that is not marked data-scroll-area.
import { chromium } from 'playwright'
const [base, outDir = '', lang = 'ar', theme = 'light', widths = ''] = process.argv.slice(2)
const prefix = `${lang}-${theme}`
let failures = 0
const names = ['عميل ١', 'عميل ٢', 'عميل ٣', 'عميل ٤', 'عميل بإسم طويل جدًا لاختبار القص في البطاقة والعنوان في الشاشة الضيقة']
const iso = (h) => new Date(Date.now() + h * 36e5).toISOString()
const lead = (i, status) => ({ id: `l${i}`, full_name: names[i % 5], phone: '+966500000000', status })
const visit = (i, status, extra = {}) => ({ id: `v${i}`, status, source: 'customer', scheduled_at: null, requested_at: iso(-30 - i * 9), duration_minutes: 60, rescheduled_count: 0, outcome: null, location: null, moves: status === 'requested' ? ['confirmed', 'cancelled'] : status === 'completed' ? [] : ['completed', 'no_show', 'cancelled', 'rescheduled'], is_past: false, lead: lead(i, 'appointment'), project: { id: 'p', name: 'مشروع تجريبي' }, property: null, assignee: null, ...extra })
const visits = [visit(0, 'requested'), visit(1, 'completed', { is_past: true, scheduled_at: iso(-60) }), visit(2, 'no_show', { scheduled_at: iso(-26) }), visit(3, 'confirmed', { scheduled_at: iso(20) }), visit(4, 'confirmed', { is_past: true, scheduled_at: iso(-5) })]
const summary = { buckets: { requested: 120, upcoming: 40, needs_result: 9, no_show: 3 }, funnel: { asked: 300, booked: 180, held: 90, reservation: 12 }, no_show_rate: 25, attention_total: 131, holds: { open: 9, expiring: 3 }, attention: [{ id: 'v0', kind: 'unanswered', hours: 80, lead: { id: 'l0', name: names[0] } }, { id: 'v1', kind: 'no_result', hours: 52, lead: { id: 'l1', name: names[4] } }, { id: 'v2', kind: 'missed', hours: 26, lead: { id: 'l2', name: names[2] } }, { id: 'v4', kind: 'past_unclosed', hours: 5, lead: { id: 'l4', name: names[3] } }] }
const reservations = [{ id: 'r1', status: 'pending', amount: null, expires_at: iso(5), reserved_at: iso(-19), moves: ['confirm', 'extend', 'release'], lead: lead(0, 'x'), project: { id: 'p', name: 'مشروع تجريبي' }, property: { id: 'u', title: 'وحدة ٤', price: 950000, status: 'held' } }, { id: 'r2', status: 'confirmed', amount: null, expires_at: null, reserved_at: iso(-90), moves: ['convert', 'release'], lead: lead(1, 'x'), project: null, property: { id: 'u2', title: null, price: null, status: 'held' } }]
const funnel = [['new', 500, null], ['contacted', 450, 90], ['replied', 150, 33.3], ['qualified', 120, 80], ['appointment', 60, 50], ['negotiation', 30, 50], ['won', 20, 66.7]].map(([key, count, keep]) => ({ key, count, keep }))
const days = Array.from({ length: 14 }, (_, i) => ({ date: `2026-12-${String(i + 10).padStart(2,'0')}`, leads: 20 + i, qualified: 5, won: 1 }))
const dash = { velocity: [], timeline: days, summary: { total_leads: 1618, new: 400, contacted: 600, qualified: 120, appointments: 60, won: 20, lost: 300, conversion_rate: 1.2, hot_leads: 12, unassigned: 30 }, today: { new_leads: 24, follow_ups_today: 8, follow_ups_overdue: 1603, appointments: 3, awaiting_first_contact: 820, first_contact_target_minutes: 15 }, charts: { by_platform: [], by_status: [], by_campaign: [], trend: [] }, funnel: funnel.map((f) => ({ key: f.key, count: f.count, of_total: 50, from_previous: f.keep ?? 100 })), quality: [{ key: 'hot', count: 12, share: 2 }], response_time: { buckets: [], contacted: 0, uncontacted: 0, average_seconds: null, median_seconds: null }, comparison: null, filters: { projects: [], users: [] } }
const overview = { currency: 'SAR', health: { total: 600, open: 400, hot: 12, stalled: 30, won: 20, open_value: 0, won_value: 0, win_rate: 8.1, avg_response_seconds: 5400, stalled_after_days: 7 }, funnel, stages: ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'].map((status, i) => ({ status, total: 100 - i * 12, value: 0, avg_age_days: 3, hot: 1 })), classification: [{ key: 'hot', count: 12 }, { key: 'warm', count: 80 }, { key: 'cold', count: 300 }], hot: [], stalled: [], workload: [{ user_id: 'u1', name: 'عضو ١', open: 90, hot: 3, stalled: 12 }] }
const forecast = { stages: [], totals: { count: 400, valued: 0, pipeline_value: null, weighted_value: null, weighted_complete: false, stalled: 30 }, stalled_after_days: 7, min_sample: 5, currency: 'SAR', configured: {} }
const item = (i, bucket, extra = {}) => ({ kind: i % 2 ? 'task' : 'follow_up', id: `t${i}`, bucket, title: i % 2 ? 'مهمة بعنوان طويل جدًا لاختبار القص في البطاقة الضيقة' : null, note: null, priority: null, due_at: iso(bucket === 'overdue' ? -50 - i : bucket === 'today' ? 2 + i : 60), hot: false, lead: { id: `l${i}`, name: names[i % 5], phone: '0500000000', whatsapp: '966500000000', temperature: 'cold' }, assignee: null, ...extra })
const board = { counts: { overdue: 1643, today: 2, upcoming: 5 }, more: { overdue: true, today: false, upcoming: false }, items: [item(0, 'overdue', { hot: true, lead: { id: 'lh', name: names[1], phone: '0500000000', whatsapp: '966500000000', temperature: 'hot' } }), item(2, 'overdue'), item(3, 'overdue'), item(4, 'today'), item(5, 'upcoming')], load: null, summary: { oldest_overdue_hours: 96, hot_overdue: 37, done_7d: 120, on_time_pct: 64 } }
const branding = { tenant_id: 't', slug: 'demo', company_name: 'شركة العرض التجريبية', system_name: null, logo_url: null, login_logo_url: null, login_background_url: null, favicon_url: null, primary_color: '#0f766e', secondary_color: '#0b4f4a', support_email: null, support_phone: null, locale: 'ar', currency: 'SAR' }
const me = { user: { id: 'me', name: 'مدير تجريبي', email: 'admin@example.test', role: 'admin', phone: null, avatar_url: null, is_active: true, email_verified: true }, branding, is_super_admin: false, workspace_language: 'ar', demo_mode: false, subscription: null }
function answer(path, q) {
  if (path.startsWith('/auth/me')) return [me]
  if (path === '/dashboard') return [dash]
  if (path === '/pipeline/overview') return [overview]
  if (path === '/pipeline/forecast') return [forecast]
  if (path === '/pipeline/win-loss') return [{ closed: { won: 20, lost: 40, win_rate: 33.3 }, source: [], campaign: [], owner: [], reason: { total: 0, rows: [] } }]
  if (path === '/pipeline') return [{ columns: ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won', 'lost'].map((status, i) => ({ status, position: i, total: 40 - i * 4, leads: [0, 1, 2, 3, 4].slice(0, i < 6 ? 5 : 1).map((k) => ({ id: `${status}${k}`, full_name: names[k], phone: '+966500000000', status, temperature: k === 0 ? 'hot' : 'cold', assigned_to: null, platform: 'meta', created_at: iso(-k * 20) })) })) }]
  if (path === '/onboarding/checklist') return [{ steps: [], done: 0, total: 0, complete: true, dismissed: true }]
  if (path === '/dashboard/manager') return [{ days: 30, kpis: { leads_today: 24, leads_period: 824, qualified: 0, overdue_follow_ups: 1603, stalled: 30, avg_response_seconds: null, appointment_rate: null, conversion_rate: 1.2, revenue: 0 }, sla: { target_minutes: 15, compliance: { percent: null, within: 0, total: 0 }, first_automated: { median_seconds: null, average_seconds: null, samples: 0 }, first_human: { median_seconds: null, average_seconds: null, samples: 0 }, stages: [], overdue_follow_ups: 1603, breached_first_contact: 820, stalled: { count: 30, leads: [] } }, automation: { coverage_percent: null, human_percent: null, leads: 0, avg_seconds_to_qualify: null }, team: [], sources: [], campaigns: [] }]
  if (path === '/dashboard/command') return [{ open_leads: 1618, attention_leads: 820, attention: [{ key: 'first_contact', count: 820, kind: 'lead' }, { key: 'overdue', count: 1603, kind: 'followup' }], recommended: [], appointments_today: [], workload: [], target_minutes: 15 }]
  if (path === '/dashboard/ops') return [{ answers: { leads_today: 24, interested: 5, hot: 12, needs_follow_up: 1603, needs_human: 3, sla_late: 820, visits_today: 2, reservations_pending: 1, won_today: 0 }, lights: [], items: [] }]
  if (path === '/insights') return [{ cards: [], anomalies: [] }]
  if (path === '/insights/recommendations') return [{ items: [], days: 30 }]
  if (path === '/settings') return [{ lost_reasons: [] }]
  if (path.startsWith('/projects')) return [{ projects: [], metrics: [] }]
  if (/(counts|segments|notifications|companies|insights|recommendations|attention)/.test(path)) return [[]]
  return [{}]
}
const all = [[320, 700], [390, 844], [768, 1024], [1084, 737], [1280, 800], [1440, 900], [1920, 1080]]
const sizes = widths ? all.filter(([w]) => widths.split(',').map(Number).includes(w)) : all
const b = await chromium.launch()
for (const [w, h] of sizes) {
  const ctx = await b.newContext({ viewport: { width: w, height: h }, locale: lang === 'ar' ? 'ar-SA' : 'en-US' })
  await ctx.addInitScript(({ l, th }) => { localStorage.setItem('leadflow.token', 'fixture'); localStorage.setItem('leadflow.locale', l); localStorage.setItem('leadflow.appearance', th) }, { l: lang, th: theme })
  await ctx.route('**/api/v1/**', (route) => {
    const u = new URL(route.request().url())
    const [data, meta] = answer(u.pathname.replace('/api/v1', ''), u.searchParams)
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data, ...(meta ? { meta } : {}) }) })
  })
  const page = await ctx.newPage()
  for (const [name, url] of [['dashboard', '/dashboard'], ['pipeline', '/pipeline']]) {
    await page.goto(base + url, { waitUntil: 'networkidle' }).catch(() => {})
    await page.waitForTimeout(1200)
    const m = await page.evaluate(() => {
      const de = document.documentElement
      const vw = de.clientWidth
      const nested = [...document.querySelectorAll('body *')].filter((el) => {
        const cs = getComputedStyle(el)
        const scrolls = /(auto|scroll)/.test(cs.overflowY + cs.overflowX) && (el.scrollHeight > el.clientHeight + 1 || el.scrollWidth > el.clientWidth + 1)
        return scrolls && el !== document.body && !el.closest('[data-scroll-area]') && !el.hasAttribute('data-scroll-area') && el.getBoundingClientRect().width > 0
      }).slice(0, 5).map((el) => `${el.tagName.toLowerCase()}${el.getAttribute('data-testid') ? '[' + el.getAttribute('data-testid') + ']' : ''}`)
      const outside = [...document.querySelectorAll('main *')].filter((el) => {
        const r = el.getBoundingClientRect()
        return r.width > 0 && (r.right > vw + 1 || r.left < -1) && !el.closest('[data-scroll-area]')
      }).slice(0, 5).map((el) => `${el.tagName.toLowerCase()}${el.getAttribute('data-testid') ? '[' + el.getAttribute('data-testid') + ']' : ''}`)
      return { h: de.scrollHeight, x: de.scrollWidth - vw, nested, outside }
    })
    await page.screenshot({ path: outDir ? `${outDir}/${prefix}-${name}-${w}x${h}.png` : undefined, fullPage: w <= 768 })
    const bad = m.x > 0 || m.nested.length > 0 || m.outside.length > 0
    if (bad) failures++
    console.log(bad ? 'FAIL' : 'ok  ', prefix, name, w, 'screens', (m.h / h).toFixed(2), 'hscroll', m.x, 'nested', m.nested.join(','), 'outside', m.outside.join(','))
  }
  await ctx.close()
}
await b.close()
process.exit(failures ? 1 : 0)
