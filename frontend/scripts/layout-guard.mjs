// Layout guard for the compact workspace. Not part of CI (it needs a running dev server):
//   [ROLE=marketing_manager] [ROUTES=/dashboard,/inbox] node scripts/layout-guard.mjs http://localhost:5173 [outDir] [ar|en] [light|dark] [w1,w2,...]
// ROLE picks the signed-in role (default admin); ROUTES the screens measured (default dashboard and pipeline);
// the inbox and the marketing manager's decisions use fixture rows below. A dashboard run also prints each block's height.
// Fails (exit 1) on page-level horizontal scroll, an element that sticks out past the viewport edge,
// or a scroll area nested inside the page that is not marked data-scroll-area.
import { chromium } from 'playwright'
const [base, outDir = '', lang = 'ar', theme = 'light', widths = ''] = process.argv.slice(2)
const prefix = `${lang}-${theme}${process.env.ROLE ? '-' + process.env.ROLE : ''}${process.env.TAG ? '-' + process.env.TAG : ''}`
let failures = 0
const names = ['عميل ١', 'عميل ٢', 'عميل ٣', 'عميل ٤', 'عميل بإسم طويل جدًا لاختبار القص في البطاقة والعنوان في الشاشة الضيقة']
const iso = (h) => new Date(Date.now() + h * 36e5).toISOString()
const lead = (i, status) => ({ id: `l${i}`, full_name: names[i % 5], phone: '+966500000000', status })
const visit = (i, status, extra = {}) => ({ id: `v${i}`, status, source: 'customer', scheduled_at: null, requested_at: iso(-30 - i * 9), duration_minutes: 60, rescheduled_count: 0, outcome: null, location: null, moves: status === 'requested' ? ['confirmed', 'cancelled'] : status === 'completed' ? [] : ['completed', 'no_show', 'cancelled', 'rescheduled'], is_past: false, lead: lead(i, 'appointment'), project: { id: 'p', name: 'مشروع تجريبي' }, property: null, assignee: null, ...extra })
const visits = [visit(0, 'requested'), visit(1, 'completed', { is_past: true, scheduled_at: iso(-60) }), visit(2, 'no_show', { scheduled_at: iso(-26) }), visit(3, 'confirmed', { scheduled_at: iso(20) }), visit(4, 'confirmed', { is_past: true, scheduled_at: iso(-5) })]
const summary = { buckets: { requested: 120, upcoming: 40, needs_result: 9, no_show: 3 }, funnel: { asked: 300, booked: 180, held: 90, reservation: 12 }, no_show_rate: 25, attention_total: 131, holds: { open: 9, expiring: 3 }, attention: [{ id: 'v0', kind: 'unanswered', hours: 80, lead: { id: 'l0', name: names[0] } }, { id: 'v1', kind: 'no_result', hours: 52, lead: { id: 'l1', name: names[4] } }, { id: 'v2', kind: 'missed', hours: 26, lead: { id: 'l2', name: names[2] } }, { id: 'v4', kind: 'past_unclosed', hours: 5, lead: { id: 'l4', name: names[3] } }] }
const reservations = [{ id: 'r1', status: 'pending', amount: null, expires_at: iso(5), reserved_at: iso(-19), moves: ['confirm', 'extend', 'release'], lead: lead(0, 'x'), project: { id: 'p', name: 'مشروع تجريبي' }, property: { id: 'u', title: 'وحدة ٤', price: 950000, status: 'held' } }, { id: 'r2', status: 'confirmed', amount: null, expires_at: null, reserved_at: iso(-90), moves: ['convert', 'release'], lead: lead(1, 'x'), project: null, property: { id: 'u2', title: null, price: null, status: 'held' } }]
// The server's real stage keys (DashboardController), so every label resolves like it does in the product.
const funnel = [['total', 500, null], ['contacted', 450, 90], ['replied', 150, 33.3], ['qualified', 120, 80], ['appointment', 60, 50], ['won', 20, 33.3]].map(([key, count, keep]) => ({ key, count, keep }))
const days = Array.from({ length: 14 }, (_, i) => ({ date: `2026-12-${String(i + 10).padStart(2,'0')}`, leads: 20 + i, qualified: 5, won: 1 }))
const dash = { velocity: [], timeline: days, summary: { total_leads: 1618, new: 400, contacted: 600, qualified: 120, appointments: 60, won: 20, lost: 300, conversion_rate: 1.2, hot_leads: 12, unassigned: 30 }, today: { new_leads: 24, follow_ups_today: 8, follow_ups_overdue: 1603, appointments: 3, awaiting_first_contact: 820, first_contact_target_minutes: 15 }, charts: { by_platform: [{ key: 'meta', count: 700, values: ['meta'] }, { key: 'tiktok', count: 400, values: ['tiktok'] }, { key: 'snapchat', count: 300, values: ['snapchat'] }, { key: 'google', count: 120, values: ['google'] }, { key: 'a_long_landing_page_source_name', count: 98, values: ['a_long_landing_page_source_name'] }], by_status: [], by_campaign: [], trend: [] }, funnel: funnel.map((f) => ({ key: f.key, count: f.count, of_total: 50, from_previous: f.keep ?? 100 })), quality: [{ key: 'hot', count: 12, share: 2 }], response_time: { buckets: [{ key: 'under_5', count: 40 }, { key: 'under_15', count: 20 }, { key: 'under_30', count: 10 }, { key: 'over_30', count: 30 }], contacted: 100, uncontacted: 820, average_seconds: 900, median_seconds: 600 }, comparison: null, filters: { projects: [], users: [] } }
const overview = { currency: 'SAR', health: { total: 600, open: 400, hot: 12, stalled: 30, won: 20, open_value: 0, won_value: 0, win_rate: 8.1, avg_response_seconds: 5400, stalled_after_days: 7 }, funnel, stages: ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'].map((status, i) => ({ status, total: 100 - i * 12, value: 0, avg_age_days: 3, hot: 1 })), classification: [{ key: 'hot', count: 12 }, { key: 'warm', count: 80 }, { key: 'cold', count: 300 }], hot: [], stalled: [], workload: [{ user_id: 'u1', name: 'عضو ١', open: 90, hot: 3, stalled: 12 }] }
const forecast = { stages: [], totals: { count: 400, valued: 0, pipeline_value: null, weighted_value: null, weighted_complete: false, stalled: 30 }, stalled_after_days: 7, min_sample: 5, currency: 'SAR', configured: {} }
const item = (i, bucket, extra = {}) => ({ kind: i % 2 ? 'task' : 'follow_up', id: `t${i}`, bucket, title: i % 2 ? 'مهمة بعنوان طويل جدًا لاختبار القص في البطاقة الضيقة' : null, note: null, priority: null, due_at: iso(bucket === 'overdue' ? -50 - i : bucket === 'today' ? 2 + i : 60), hot: false, lead: { id: `l${i}`, name: names[i % 5], phone: '0500000000', whatsapp: '966500000000', temperature: 'cold' }, assignee: null, ...extra })
const board = { counts: { overdue: 1643, today: 2, upcoming: 5 }, more: { overdue: true, today: false, upcoming: false }, items: [item(0, 'overdue', { hot: true, lead: { id: 'lh', name: names[1], phone: '0500000000', whatsapp: '966500000000', temperature: 'hot' } }), item(2, 'overdue'), item(3, 'overdue'), item(4, 'today'), item(5, 'upcoming')], load: null, summary: { oldest_overdue_hours: 96, hot_overdue: 37, done_7d: 120, on_time_pct: 64 } }
const branding = { tenant_id: 't', slug: 'demo', company_name: 'شركة العرض التجريبية', system_name: null, logo_url: null, login_logo_url: null, login_background_url: null, favicon_url: null, primary_color: '#0f766e', secondary_color: '#0b4f4a', support_email: null, support_phone: null, locale: 'ar', currency: 'SAR' }
const ROLE = process.env.ROLE || 'admin'
const me = { user: { id: 'me', name: 'مدير تجريبي', email: 'admin@example.test', role: ROLE, ...(!['admin', 'manager', 'sales'].includes(ROLE) ? { permissions: ['leads.view', 'analytics.view', 'automation.view', 'campaigns.view', 'revenue.view', 'dashboard.view'] } : {}), phone: null, avatar_url: null, is_active: true, email_verified: true }, branding, is_super_admin: false, workspace_language: 'ar', demo_mode: false, subscription: null }
const inboxItem = (i) => ({ lead: { id: `l${i}`, full_name: names[i % 5] }, owner: i % 2 ? 'عضو ١' : null, owner_id: null, stage: 'contacted', qualification: null, unread: i % 2 === 0, snoozed_until: null, closed: false, channel: i % 2 ? 'whatsapp' : 'email', direction: 'inbound', awaiting_reply: true, sla: { state: i % 3 ? 'late' : 'soon', target_minutes: 15, deadline: iso(-1), minutes_left: -40 }, next_action: { action: 'call_now', urgency: 'high', reason: 'ينتظر ردًّا من أمس' }, preview: 'رسالة طويلة جدًا لاختبار القص في البطاقة الضيقة وعدم خروجها عن الشاشة', at: iso(-3 - i) })
const campaignRow = (name, o = {}) => ({ platform: 'meta', campaign: name, leads: 80, contacted: 60, replied: 20, qualified: 30, hot: 4, appointments: 3, won: 1, lost: 9, contact_rate: 75, reply_rate: 25, qualification_rate: 37, appointment_rate: 4, win_rate: 1, spend: null, cost_per_lead: null, ...o })
const share = (v, n = 30, d = 80) => ({ value: v, numerator: n, denominator: d, sample: d, reason: null })
const coverage = { period: { from: '2026-12-01', to: '2026-12-30', timezone: 'Asia/Riyadh' }, scope: { kind: 'all', project: null, owner: null, first_contact_target_minutes: 15, clock: 'received' }, eligible: 80, metrics: { attempt_coverage: share(80), successful_contact: share(60), reached_of_attempted: share(70), attempted_in_target: share(40), without_attempt: { count: 12, denominator: 80, sample: 80 }, first_attempt_minutes: { median: 25, p90: 140, sample: 60, reason: null }, qualification_rate: share(37), visit_rate: share(8), close_rate: share(3), reply_rate: { ...share(33), window_days: 7 }, first_reply_minutes: { median: 40, p90: 300, sample: 20, reason: null }, unanswered: { count: 9, denominator: 40, sample: 40 }, overdue: { count: 4 }, follow_up_compliance: share(55) }, by_owner: [{ owner: { id: 'u1', name: 'عضو ١' }, leads: 40, attempted: share(80), reached: share(60), without_attempt: 6, qualification_rate: share(35), visit_rate: share(8), close_rate: share(2) }], generated_at: iso(0) }
const centre = { attention: 4, cards: [{ key: 'waiting', channel: 'all', tone: 'attention', count: 6, happened: { code: 'waiting', n: 6, minutes: 40 }, required: { code: 'reply', actor: 'rep' }, to: '/inbox?show=awaiting' }, { key: 'failed', channel: 'whatsapp', tone: 'blocked', count: 3, happened: { code: 'failed', n: 3 }, required: { code: 'retry', actor: 'admin' }, to: '/leads?view=message_failed', slices: [] }, { key: 'email', channel: 'email', tone: 'ok', count: null, happened: { code: 'email_ok', n: null }, required: null, to: '/settings', state: 'configured', provider: 'smtp', replies_tracked: true }] }
const leadRow = (i) => ({ id: `lead${i}`, full_name: names[i % 5] + (i > 4 ? ' الطويل جدا للاختبار' : ''), phone: `+96650000000${i}`, whatsapp: `+96650000000${i}`, language: 'ar', email: null, city: 'الرياض', status: ['new', 'contacted', 'qualified', 'appointment'][i % 4], is_priority: i % 3 === 0, tags: [], automation_state: null, needs_human_reason: null, classification: 'qualified', wrong_fit: false, next_action: { action: 'call_now', urgency: i % 2 ? 'high' : 'critical', reason: 'ينتظر أول تواصل' }, health: { value: 70 - i * 5, level: 'medium' }, temperature: ['hot', 'warm', 'cold'][i % 3], score: 80 - i * 4, expected_value: null, platform: ['meta', 'tiktok', 'snapchat'][i % 3], campaign_name: `حملة ${i}`, project: { id: 'p1', name: 'مشروع تجريبي' }, assignee: { id: 'u1', name: 'عضو ١' }, next_follow_up_at: null, last_contact_at: null, sla: { target_minutes: 15, elapsed_minutes: 20 + i, breached: true }, is_overdue: i % 2 === 0, created_at: '2026-12-25T08:00:00Z', qualification_status: 'needs_review' })
const campRow = (i) => ({ id: `c${i}`, name: `حملة تجريبية رقم ${i} باسم طويل للاختبار`, platform: ['meta', 'tiktok', 'snapchat', 'google_ads'][i % 4], status: i === 3 ? 'paused' : 'active', origin: 'sync', objective: 'leads', project: { id: 'p1', name: 'مشروع تجريبي' }, account: 'حساب ١', daily_budget: 300, currency: 'SAR', last_synced_at: '2026-12-26T08:00:00Z', quality_score: 60 + i, quality_previous: 58, spend_source: 'platform', impressions: 12000, clicks: 340, ctr: 2.8, daily: [{ date: '2026-12-24', spend: 280 }, { date: '2026-12-25', spend: 300 }], leads: 80 - i * 7, valid: 70, engaged: 40, qualified: 25, interested: 18, visits: 6, reservations: 2, appointments: 5, won: 2, cold: 10, hot: 8, revenue: 40000, spend: 2400 + i * 100, cpl: 30, cpql: 96, cost_per_appointment: 480, cost_per_interested: 133, cost_per_visit: 400, cost_per_reservation: 1200, cac: 1200, cpa: 1200, roas: 16, revenue_per_lead: 500, qualified_rate: 31, won_rate: 2.5, cold_rate: 12 })
const campTotals = { campaigns: 5, spend: 12500, leads: 300, valid: 260, engaged: 150, qualified: 90, interested: 70, visits: 20, reservations: 8, appointments: 18, won: 8, revenue: 160000, cpl: 41, cpql: 138, cost_per_interested: 178, cost_per_visit: 625, cost_per_reservation: 1562, cac: 1562, cpa: 1562, roas: 12.8, qualified_rate: 30, won_rate: 2.6, mixed_currencies: false }
function answer(path, q) {
  if (path === '/leads') return [[0, 1, 2, 3, 4, 5, 6, 7].map(leadRow), { current_page: 1, last_page: 4, per_page: 25, total: 98 }]
  if (path === '/leads/segments') return [{ all: 98, awaiting_contact: 12, overdue: 6, replied: 4, hot: 14, new_today: 9, unassigned: 3, hot_unassigned: 1, priority: 5, mine_today: 8, due_today: 3, qualified: 22 }]
  if (path === '/leads/overview') return [{ health: { total: 98, today: 9, awaiting_follow_up: 4, hot: 14, qualified: 22, qualified_rate: 22, win_rate: 4, avg_response_seconds: 900 }, classification: [{ key: 'qualified', count: 22 }], sources: [{ key: 'meta', count: 50 }, { key: 'tiktok', count: 30 }], trend: [{ date: '2026-12-24', count: 3 }, { date: '2026-12-25', count: 5 }] }]
  if (path === '/qualification/board') return [{ counts: { qualified: 3, not_qualified: 2, needs_review: 7, unreachable: 1, unassessed: 5, open: 17 }, by_source: { rule: 6, manual: 4, none: 7 }, reasons: [], rules_on: true }]
  if (path === '/leads/custom-fields') return [[]]
  if (path === '/campaigns') return [{ campaigns: [0, 1, 2, 3, 4].map(campRow), derived: [], totals: campTotals, currency: 'SAR', from: '2026-11-27', to: '2026-12-26' }]
  if (path === '/campaigns/platforms') return [{ platforms: [] }]
  if (path === '/communications/centre') return [centre]
  if (path === '/communications/channels') return [{ whatsapp: { provider: 'meta', label: 'واتساب', official: true, state: 'configured', can_send: true, capabilities: {}, catalogue: [], templates: { active: 4, approved: 3 } }, email: { provider: 'smtp', state: 'configured', can_send: true, replies_tracked: true }, rules: { whatsapp_window_hours: 24, template_only_outside_window: true, opt_out_respected: true, per_lead_per_minute: 2, quiet_hours: { enabled: false, start: null, end: null } }, approvals: { waiting: 0 } }]
  if (path === '/inbox/needs-assignment') return [{ items: [], count: 0 }]
  if (path === '/reports/contact-coverage') return [coverage]
  if (path === '/inbox') return [[0, 1, 2, 3, 4, 5].map(inboxItem), { current_page: 1, last_page: 1, per_page: 24, total: 6 }]
  if (path === '/inbox/counts') return [{ show: { awaiting: 6, soon: 2, late: 4, unread: 3, all: 6 }, where: { open: 6, snoozed: 0, closed: 0 }, channel: { all: 6, whatsapp: 3, email: 3 }, who: { all: 6, mine: 2, unassigned: 3 }, owners: [], approvals: 0 }]
  if (path === '/reports/campaign-quality') return [{ rows: [campaignRow('حملة ضعيفة التأهيل', { qualification_rate: 6 }), campaignRow('حملة بتواصل قليل', { contact_rate: 20 }), campaignRow('حملة غالية', { spend: 9000, cost_per_lead: 112 })], totals: campaignRow('الكل'), currency: 'SAR' }]
  if (path.startsWith('/auth/me')) return [me]
  if (path === '/dashboard') return [dash]
  if (path === '/pipeline/overview') return [overview]
  if (path === '/pipeline/forecast') return [forecast]
  if (path === '/pipeline/win-loss') return [{ closed: { won: 20, lost: 40, win_rate: 33.3 }, source: [], campaign: [], owner: [], reason: { total: 0, rows: [] } }]
  if (path === '/pipeline') return [{ columns: ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won', 'lost'].map((status, i) => ({ status, position: i, total: 40 - i * 4, leads: [0, 1, 2, 3, 4].slice(0, i < 6 ? 5 : 1).map((k) => ({ id: `${status}${k}`, full_name: names[k], phone: '+966500000000', status, temperature: k === 0 ? 'hot' : 'cold', assigned_to: null, platform: 'meta', created_at: iso(-k * 20) })) })) }]
  if (path === '/onboarding/checklist') return [{ steps: [], done: 0, total: 0, complete: true, dismissed: true }]
  if (path === '/dashboard/manager') return [{ days: 30, kpis: { leads_today: 24, leads_period: 824, qualified: 0, overdue_follow_ups: 1603, stalled: 30, avg_response_seconds: null, appointment_rate: null, conversion_rate: 1.2, revenue: 0 }, sla: { target_minutes: 15, compliance: { percent: null, within: 0, total: 0 }, first_automated: { median_seconds: null, average_seconds: null, samples: 0 }, first_human: { median_seconds: null, average_seconds: null, samples: 0 }, stages: [], overdue_follow_ups: 1603, breached_first_contact: 820, stalled: { count: 30, leads: [] } }, automation: { coverage_percent: null, human_percent: null, leads: 0, avg_seconds_to_qualify: null }, team: [], sources: [], campaigns: [] }]
  if (path === '/dashboard/command') return [{ open_leads: 1618, attention_leads: 820, attention: [{ key: 'sla_breached', severity: 'critical', count: 820, href: '/leads?awaiting_contact=1', minutes: 15 }, { key: 'overdue_follow_ups', severity: 'critical', count: 1603, href: '/follow-ups' }, { key: 'stalled', severity: 'warning', count: 30, href: '/leads?view=stalled' }, { key: 'unassigned', severity: 'warning', count: 30, href: '/leads?unassigned=true' }, { key: 'message_failures', severity: 'warning', count: 6, href: '/leads?view=message_failed' }, { key: 'appointments_awaiting_outcome', severity: 'warning', count: 2, href: '/follow-ups' }], recommended: [], appointments_today: [], workload: [], target_minutes: 15 }]
  if (path === '/dashboard/ops') return [{ answers: { leads_today: 24, interested: 5, hot: 12, needs_follow_up: 1603, needs_human: 3, sla_late: 820, visits_today: 2, reservations_pending: 1, won_today: 0 }, lights: [], items: [] }]
  if (path === '/insights') return [{ cards: [], anomalies: [] }]
  if (path === '/insights/recommendations') return [{ items: [], days: 30 }]
  if (path === '/anomaly-settings') return [{ alerts: [{ kind: 'spend_spike', enabled: true, value: 30, source: 'default' }, { kind: 'cpl_spike', enabled: false, value: null, source: 'default' }], project: null }]
  if (path === '/settings/self-approval') return [{ enabled: false, enabled_source: 'default', actions: [], actions_source: 'default', max_budget_change_pct: 0, max_budget_change_pct_source: 'default', configurable: [] }]
  if (path === '/settings/qualification-rules') return [{ is_enabled: true, min_matches: 2, criteria: {}, reasons: [] }]
  if (path === '/settings') return [{ branding, settings: { locale: 'ar', currency: 'SAR', timezone: 'Asia/Riyadh', default_country_code: '+966', assignment_mode: 'manual', score_warm_threshold: 40, score_hot_threshold: 70, first_contact_target_minutes: 15, whatsapp_template: null, work_days: null, work_starts_at: null, work_ends_at: null, quiet_hours_enabled: false, quiet_hours_start: '22:00', quiet_hours_end: '08:00', max_contacts_per_day: 3, contact_cooldown_minutes: 60, score_priority_threshold: null, high_value_from: null, stalled_after_days: null, stalled_stage_factor: null, sla_hot_minutes: null, sla_interested_minutes: null, sla_visit_minutes: null, sla_reservation_minutes: null }, subscription: { plan: 'growth', status: 'active', trial_ends_at: null, subscription_ends_at: null }, lost_reasons: [{ id: 'r1', label: 'السعر', is_active: true }], custom_fields: [] }]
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
    if (process.env.LOG_API) console.log('API', u.pathname.replace('/api/v1', ''), u.search)
    const [data, meta] = answer(u.pathname.replace('/api/v1', ''), u.searchParams)
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data, ...(meta ? { meta } : {}) }) })
  })
  const page = await ctx.newPage()
  if (process.env.LOG_API) { page.on('pageerror', (e) => console.log('PAGEERR', e.message.slice(0, 200))); page.on('console', (m) => m.type() === 'error' && console.log('CONSOLE', m.text().slice(0, 200))) }
  const routes = (process.env.ROUTES || '/dashboard,/pipeline').split(',').map((u) => [u.slice(1), u])
  for (const [name, url] of routes) {
    await page.goto(base + url, { waitUntil: 'networkidle' }).catch(() => {})
    await page.waitForTimeout(1200)
    const m = await page.evaluate(() => {
      const de = document.documentElement
      const vw = de.clientWidth
      const nested = [...document.querySelectorAll('body *')].filter((el) => {
        const cs = getComputedStyle(el)
        const scrolls = /(auto|scroll)/.test(cs.overflowY + cs.overflowX) && (el.scrollHeight > el.clientHeight + 1 || el.scrollWidth > el.clientWidth + 1)
        return scrolls && el !== document.body && !el.closest('[data-scroll-area]') && !el.hasAttribute('data-scroll-area') && el.getBoundingClientRect().width > 0
      }).slice(0, 5).map((el) => `${el.tagName.toLowerCase()}${el.getAttribute('data-testid') ? '[' + el.getAttribute('data-testid') + ']' : '.' + String(el.className).split(' ').slice(0, 3).join('.')}`)
      const outside = [...document.querySelectorAll('main *')].filter((el) => {
        const r = el.getBoundingClientRect()
        return r.width > 0 && (r.right > vw + 1 || r.left < -1) && !el.closest('[data-scroll-area]')
      }).slice(0, 5).map((el) => `${el.tagName.toLowerCase()}${el.getAttribute('data-testid') ? '[' + el.getAttribute('data-testid') + ']' : '.' + String(el.className).split(' ').slice(0, 3).join('.')}`)
      const board = document.querySelector('[data-testid="dashboard-board"]')
      const blocks = board ? [...board.children].map((el) => `${el.getAttribute('data-testid') || el.tagName.toLowerCase()}:${Math.round(el.getBoundingClientRect().height)}`) : []
      return { h: de.scrollHeight, x: de.scrollWidth - vw, nested, outside, blocks, marketing: Boolean(document.querySelector('[data-testid="marketing-decisions"]')), rankedClipped: [...document.querySelectorAll('[data-testid^="ranked-link-"]')].filter((el) => el.scrollWidth > el.clientWidth + 1).map((el) => el.textContent.length + 'ch/' + Math.round(el.clientWidth) + 'px').join(','), flowDrawn: board ? Boolean([...document.querySelectorAll('[data-testid="lead-flow"] svg[role="img"]')].some((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 })) : true }
    })
    // The deck switches panels on a phone: the flow chart must draw when its chip is pressed.
    if (!m.flowDrawn && (await page.getByTestId('analysis-deck-flow').count()) > 0) {
      await page.screenshot({ path: outDir ? `${outDir}/${prefix}-${name}-${w}x${h}.png` : undefined, fullPage: w <= 768 })
      await page.getByTestId('analysis-deck-flow').click()
      await page.waitForTimeout(400)
      m.flowDrawn = await page.evaluate(() => [...document.querySelectorAll('[data-testid="lead-flow"] svg[role="img"]')].some((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 }))
      if (outDir) await page.screenshot({ path: `${outDir}/${prefix}-${name}-${w}x${h}-flow.png`, fullPage: w <= 768 })
    }
    else await page.screenshot({ path: outDir ? `${outDir}/${prefix}-${name}-${w}x${h}.png` : undefined, fullPage: w <= 768 })
    const broken = await page.getByText(/تعذ.ر تحميل/).count()
    const bad = m.x > 0 || m.nested.length > 0 || m.outside.length > 0 || broken > 0 || !m.flowDrawn
    if (bad) failures++
    console.log(bad ? 'FAIL' : 'ok  ', prefix, name, w, 'screens', (m.h / h).toFixed(2), 'hscroll', m.x, 'nested', m.nested.join(','), 'outside', m.outside.join(','), broken ? 'LOAD-ERROR' : '', m.flowDrawn ? '' : 'NO-FLOW-CHART', `clipped[${m.rankedClipped}]`, m.blocks.length ? `blocks ${m.blocks.join(' ')}` : '', m.marketing ? 'marketing-block' : '')
  }
  await ctx.close()
}
await b.close()
process.exit(failures ? 1 : 0)
