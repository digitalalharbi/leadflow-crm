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
const AD5 = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin']
const hubCh = (key, over = {}) => ({ key, kind: 'lead_source', tone: 'ok', state: null, last_sync_at: null, last_event_at: iso(-3), next_run_at: null, rows_in: 12, rows_out: null, failed: 0, error: null, action: 'none', can_pause: false, paused: false, integration_id: null, status: 'connected', expires_at: null, backing_off_until: null, oauth_available: null, test_via: null, ...over })
// The receiving sources, one of each state a person meets: working, failing with a long reason, never used, paused.
const hub = { channels: [hubCh('landing_form', { tone: 'error', status: 'failing', failed: 3, error: 'HTTP 422 الجوال مفقود في النموذج المرسل من صفحة الهبوط بإسم طويل جدًا لاختبار القص', action: 'retry' }), hubCh('generic_webhook', { rows_in: null, last_event_at: null, tone: 'idle', status: 'idle', action: 'connect' }), hubCh('email', { kind: 'messaging', rows_in: 480 }), hubCh('whatsapp', { kind: 'messaging', tone: 'paused', status: 'paused', paused: true, action: 'resume', integration_id: 'i1', can_pause: false }), ...AD5.map((k) => hubCh(k, { tone: 'idle', status: 'awaiting_credentials', action: 'connect', oauth_available: false, rows_in: null, last_event_at: null })), hubCh('mailbox', { tone: 'idle', status: 'idle', action: 'connect', rows_in: null, last_event_at: null })], failed_total: 3, summary: { days: 30, received: 492, last_received_at: iso(-3) } }
const capCell = (status) => ({ status })
const capRow = { oauth: capCell('AWAITING_CREDENTIALS'), lead_pull: capCell('AWAITING_CREDENTIALS'), webhook: capCell('AWAITING_CREDENTIALS'), periodic_sync: capCell('AWAITING_CREDENTIALS'), history_import: { status: null, reason: 'not_built' }, conversions: capCell('AWAITING_CREDENTIALS'), messaging: { status: null, reason: 'not_offered' }, reconnect: capCell('AWAITING_CREDENTIALS') }
const capabilities = { platforms: Object.fromEntries(AD5.map((k) => [k, capRow])), summary: Object.fromEntries(AD5.map((k) => [k, { status: 'AWAITING_CREDENTIALS', awaiting: ['META_APP_ID', 'META_APP_SECRET'] }])) }
function answer(path, q) {
  if (path.startsWith('/agents/briefings/journey/')) return [{ briefing: null, counts: {} }]
  if (/\/same-number$/.test(path)) return [{ total: 0, items: [] }]
  if (/^\/leads\/[^/]+\/workspace$/.test(path)) return [{ stage: { status: 'contacted', entered_at: iso(-72), dwell_days: 3, stalled: false }, opportunity: { is_opportunity: false, value_minor: null, expected_value_minor: null }, source: { family: 'meta', campaign: { id: 'A1', name: 'حملة بإسم طويل جدًا لاختبار القص', cost_per_opportunity: null }, ad: { id: 'A1', name: 'إعلان' } }, delay: { key: 'late', label: 'تأخر الرد' }, signals: [], past_actions: [], upcoming_actions: [], next_action: { action: 'call', urgency: 'high', reason: 'متابعة' } }]
  if (path === '/tasks') return [[]]
  if (/^\/leads\/[^/]+\/timeline$/.test(path)) return [{ items: [], entries: [], meta: { has_more: false, page: 1 } }]
  if (/^\/leads\/[^/]+\/(files|shares|share-links)/.test(path)) return [{ suggested: null, reason: null, reasons: [], available: [], shares: [], items: [] }]
  if (/^\/leads\/[^/]+\/qualification$/.test(path)) return [{ score: 72, temperature: 'hot', reasons: [] }]
  if (path === '/qualification/options') return [{}]
  if (path === '/work/summary') return [{ open: 120, open_live: 100, uncontacted: 30, overdue_first_contact: 12, overdue_follow_ups: 40, hot: 9, automated: 4 }]
  if (path === '/work/next') return [{ lead: { id: 'l1', full_name: names[4], phone: '0500000001', whatsapp: '966500000001', status: 'new', temperature: 'hot', score: 72, is_priority: false, city: 'الرياض', created_at: iso(-30), project: null, campaign_name: null, platform: 'meta', language: 'ar' }, action: { action: 'first_contact', urgency: 'critical', reason: 'تأخر الرد على عميل ساخن منذ أكثر من ساعتين' }, remaining: 5, queue: [0, 1, 2, 3, 4].map((i) => ({ id: `q${i}`, name: names[i], urgency: i < 2 ? 'high' : null, action: 'call', city: 'جدة', rank_reason: 'ينتظر من ساعة وأكثر بلا أي محاولة' })), timeline: [0, 1, 2].map((i) => ({ id: `t${i}`, type: 'note', actor: null, at: iso(-i - 1) })), signals: [], rank: { score: 9, reason: 'متأخر' } }]
  if (path === '/users/assignable') return [{ users: [] }]
  if (/^\/leads\/[^/]+\/ad-chain$/.test(path)) return [{ chain: [{ level: 'account', id: 'AC', name: 'حساب' }, { level: 'campaign', id: 'A1', name: 'حملة بإسم طويل جدًا لاختبار القص في بطاقة الإعلان على الشاشة الضيقة' }, { level: 'ad_set', id: null, name: null }, { level: 'ad', id: 'A1', name: 'إعلان' }] }]
  if (path === '/ad-kpis') return [{ rows: [{ id: 'u', external_id: 'A1', name: 'حملة', level: q.get('level'), breakdown: { lost_reasons: [{ key: 'price', label: 'سبب خسارة بإسم طويل جدًا لاختبار القص في الصف', count: 2 }, { key: 'unspecified', label: null, count: 1 }], last_outcomes: [{ outcome: 'no_answer', count: 1 }] }, kpis: { lost: { value: 3, reason: null } } }] }]
  if (/^\/leads\/[^/]+\/(opportunity)/.test(path)) return [{ opportunity: null }]
  if (/^\/leads\/[^/]+\/(journey|briefing|brief)/.test(path)) return [{ steps: [], entries: [], items: [], summary: null, brief: null, briefing: null, counts: {} }]
  if (/^\/leads\/[^/]+\/(messages|messaging|conversation)/.test(path)) return [[], { current_page: 1, last_page: 1, per_page: 24, total: 0 }]
  if (/^\/leads\/[^/]+$/.test(path) && path !== '/leads/custom-fields') return [{ lead: { id: 'l1', full_name: names[4], phone: '0500000001', whatsapp: '966500000001', status: 'contacted', temperature: 'hot', score: 72, is_priority: false, city: 'الرياض', created_at: iso(-300), tags: [], platform: 'meta', language: 'ar' }, activities: [], notes: [], follow_ups: [], calls: [], appointments: [], next_action: { action: 'call', urgency: 'high', reason: 'متابعة' } }]
  if (path === '/integrations/hub') return [hub]
  if (path.startsWith('/ad-connections/')) return [{ connection: { platform: path.split('/')[2], built: true, state: 'awaiting_credentials', mode: 'live', required: [], optional: [], filled: [], config: {}, capabilities: {}, last_test_ok_at: null, last_sync_ok_at: null, last_error: null, stand_in: false, oauth: { supported: true, available: false }, app_state: 'missing' } }]
  if (path === '/integrations/capabilities') return [capabilities]
  if (path === '/integrations/hub/coverage') return [{ coverage: [{ channel: 'landing_form', received: 40, duplicates: 3, rejected: 3, failed: 0, dead: 0, last_event_at: iso(-3), quiet_minutes: 180, platform_count: null, awaiting_credentials: false }] }]
  if (path === '/integrations/hub/lifecycle') return [{ sources: [] }]
  if (path === '/integrations/hub/dead-letters') return [{ dead: [], total: 0 }]
  if (path === '/integrations/unmapped-forms') return [{ forms: [], total: 0, leads: 0 }]
  if (path === '/integrations/hub/failures') return [{ failures: [{ id: 'log:1', channel: 'landing_form', kind: 'inbound', group: 'data', reason: 'HTTP 422', at: iso(-2), attempts: 1, count: 1, retryable: false }] }]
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
  const pageErrors = []
  page.on('pageerror', (e) => pageErrors.push(e.message.slice(0, 160)))
  if (process.env.GUARD_DEBUG) page.on('console', (m) => m.type() === 'error' && console.log('CONSOLE', m.text().slice(0, 200)))
  const routes = (process.env.ROUTES || '/dashboard,/pipeline').split(',').map((u) => [u.slice(1), u])
  for (const [name, url] of routes) {
    await page.goto(base + url, { waitUntil: 'networkidle' }).catch((e) => console.log('GOTO', e.message.split('\n')[0].slice(0, 140)))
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
    const broken = await page.getByText('تعذّر تحميل البيانات').count()
    // CLICK=<testid>[,<testid>] opens a drawer, wizard or sheet before measuring, so overlays are measured too.
    for (const id of (process.env.CLICK || '').split(',').filter(Boolean)) {
      await page.getByTestId(id).first().click({ timeout: 4000 }).catch((e) => console.log('CLICK', id, e.message.split('\n')[0].slice(0, 100)))
      await page.waitForTimeout(700)
    }
    if (outDir && process.env.CLICK) await page.screenshot({ path: `${outDir}/${prefix}-${name}-${w}x${h}-open.png` })
    const overlay = await page.evaluate(() => { const vw = document.documentElement.clientWidth; return [...document.querySelectorAll('[role="dialog"]')].map((d) => { const r = d.getBoundingClientRect(); return { empty: (d.innerText || '').trim().length === 0, out: r.right > vw + 1 || r.left < -1, over: [...d.querySelectorAll('*')].filter((e) => { const b = e.getBoundingClientRect(); return b.width > 0 && (b.right > vw + 1 || b.left < -1) && !e.closest('[data-scroll-area]') }).length } }) })
    const missing = []
    for (const id of (process.env.EXPECT || '').split(',').filter(Boolean)) if ((await page.getByTestId(id).count()) === 0) missing.push(id)
    if (missing.length) console.log('EXPECT missing', missing.join(','))
    const overlayBad = missing.length > 0 ||  overlay.some((o) => o.empty || o.out || o.over > 0) || (process.env.CLICK && overlay.length === 0)
    if (overlayBad) console.log('OVERLAY', JSON.stringify(overlay))
    // A page that drew nothing, or threw while drawing, is a failure, never a pass.
    const blank = (await page.evaluate(() => (document.querySelector('main')?.innerText ?? '').trim().length)) === 0
    if (blank || pageErrors.length) console.log('PAGE', blank ? 'BLANK' : '', pageErrors.splice(0).join(' | '))
    const bad = overlayBad || blank || m.x > 0 || m.nested.length > 0 || m.outside.length > 0 || broken > 0 || !m.flowDrawn
    if (bad) failures++
    console.log(bad ? 'FAIL' : 'ok  ', prefix, name, w, 'screens', (m.h / h).toFixed(2), 'hscroll', m.x, 'nested', m.nested.join(','), 'outside', m.outside.join(','), broken ? 'LOAD-ERROR' : '', m.flowDrawn ? '' : 'NO-FLOW-CHART', `clipped[${m.rankedClipped}]`, m.blocks.length ? `blocks ${m.blocks.join(' ')}` : '', m.marketing ? 'marketing-block' : '')
  }
  await ctx.close()
}
await b.close()
process.exit(failures ? 1 : 0)
