# مصفوفة التسليم — صفحة / تبويب (M10)

> مولَّدة من `App.tsx` ومن تصريحات التبويبات في الصفحات عبر `npm run matrix` (frontend/scripts/route-inventory.mjs). لا تُحرَّر يدويًا:
> الأدلة (PR, قبل/بعد, اختبار, CI, نشر حي, نواقص) تُضاف في `docs/redesign/matrix-evidence.json` بمفتاح الصفّ، ثم تُعاد التوليد.
> الحالة: `NO_EVIDENCE` لا شيء مسجَّل · `OPEN` أدلة ناقصة · `IMPLEMENTED_NOT_VERIFIED` أدلة محلية كاملة بلا تحقق حي · `LIVE_VERIFIED` يتطلب حقل `live` بدليل خارجي فقط.

الصفوف: 172 (NO_EVIDENCE: 172). اعتماد مكتبة التصميم المشتركة في صفحات التطبيق (37): NONE: 25 · MIXED: 3 · LEGACY: 8 · ADOPTED: 1 — ADOPTED تستعمل المكتبة فقط، MIXED مع بطاقات قديمة، LEGACY قديمة فقط، NONE لا هذا ولا ذاك. صفحات يتيمة (ملف صفحة لا يصل إليه أي مسار): لا شيء.

| الصفحة/المسار | الدور | PR + SHA | رابط قبل/بعد | مكونات مشتركة | اعتماد مكتبة التصميم | تجربة تفاعل | مقاس/لغة/وضع | حالة CI | دليل نشر حي | نواقص | الحالة |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `/login` (LoginPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/invite/:token` (InvitationPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/i/:token` (InvitationPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/set-password/:token` (SetPasswordPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/forgot-password` (ForgotPasswordPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/verify-email` (VerifyEmailPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reset-password` (ResetPasswordRedirect) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/accept-invite` (AcceptInviteRedirect) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/login` (PlatformLoginPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/` (LandingPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/welcome` (→ /) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/features` (FeaturesPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/journey` (JourneyPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/vision` (VisionPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/privacy` (PrivacyPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/terms` (TermsPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/data-deletion` (DataDeletionPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/security` (SecurityPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/insights` (InsightsPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/insights/:slug` (InsightPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/pricing` (PricingPage) | عام | — | — | FilterChips, OptionChips | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/signup` (SignupPage) | عام | — | — | FilterChips, OptionChips | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/contact` (ContactPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/about` (AboutPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/p/:token` (LeadPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/l/:token` (LeadPage) | عام | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports/share/:token` (SharedReportPage) | عام | #586@d1134e3 merged | — | AreaTrend, ComparisonCard, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | LEGACY · قديم: KpiCard×11 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/r/:token` (SharedReportPage) | عام | #586@d1134e3 merged | — | AreaTrend, ComparisonCard, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | LEGACY · قديم: KpiCard×11 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/dashboard` (DashboardPage) | أي مستخدم مسجّل | #590@9dc0a95 merged | — | AreaTrend, ComparisonCard, DateRangeBar, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/dashboard` ▸ تبويب `today` | أي مستخدم مسجّل | #590@9dc0a95 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/dashboard` ▸ تبويب `performance` | أي مستخدم مسجّل | #590@9dc0a95 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/dashboard` ▸ تبويب `health` | أي مستخدم مسجّل | #590@9dc0a95 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/my-day` (MyDayPage) | leads.execute | — | — | EmptyState, FilterChips, OptionChips | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/work` (MobileWork + WorkPage) | leads.execute | — | — | AreaTrend, ChoiceSelect, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/work` ▸ تبويب `timeline` | leads.execute | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/work` ▸ تبويب `whatsapp` | leads.execute | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/work` ▸ تبويب `email` | leads.execute | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/data-quality` (DataQualityPage) | leads.view | — | — | FilterChips, MetricCard, OptionChips | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` (AutomationPage) | automation.view | #587@62171c0 merged, #595@226f86c merged | — | AreaTrend, BoardCard, BoardGrid, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, OptionPicker, PipelineFunnel, Tabs | MIXED BoardCard×1 BoardGrid×1 · قديم: ChartCard×1 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` ▸ تبويب `rules` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` ▸ تبويب `history` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` ▸ تبويب `routines` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` ▸ تبويب `agents` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` ▸ تبويب `sequence` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/leads` (LeadsPage) | leads.view | — | — | AreaTrend, ChoiceSelect, ComparisonCard, DateRangeBar, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | LEGACY · قديم: KpiCard×6 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/leads/:id` (MobileLeadScreen + LeadDetailPage) | leads.view | — | — | AreaTrend, ChoiceSelect, ComparisonCard, Drawer, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, StatusMark, Tabs | MIXED StatusMark×1 · قديم: ChartCard×1 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/leads/:id` ▸ تبويب `timeline` | leads.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/leads/:id` ▸ تبويب `automation` | leads.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/leads/:id` ▸ تبويب `whatsapp` | leads.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/leads/:id` ▸ تبويب `email` | leads.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/pipeline` (PipelinePage) | leads.view | — | — | AreaTrend, ComparisonCard, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | LEGACY · قديم: KpiCard×5 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns` (CampaignsPage) | campaigns.view | #600@d8f725b open | — | AreaTrend, ChoiceSelect, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, Tabs | LEGACY · قديم: KpiCard×11 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns` ▸ تبويب `overview` | campaigns.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` (TrackingPage) | tracking.view | — | — | AreaTrend, ChoiceSelect, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, Tabs | LEGACY · قديم: KpiCard×7 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `links` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `forms` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `qr` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `health` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `attribution` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `destinations` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` (FormBuilderPage) | tracking.view | — | — | ChoiceSelect, Drawer, EmptyState, FilterChips, OptionChips, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `basics` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `design` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `thanks` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `tracking` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `intent` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `page` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/connect/authorize` (ConnectAssistantPage) | أي مستخدم مسجّل | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/audit` (AuditPage) | audit.view | — | — | EmptyState, FilterChips, OptionChips | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/partners` (PartnersPage) | partners.view | #600@d8f725b open | — | AreaTrend, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/visits` (VisitsPage) | visits.view \| reservations.view | — | — | EmptyState, FilterChips, OptionChips, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/agents` (AgentsPage) | campaigns.view | — | — | AreaTrend, ComparisonCard, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/agents` ▸ تبويب `chat` | campaigns.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/agents` ▸ تبويب `mine` | campaigns.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/creatives` (CreativesPage) | campaigns.view | #600@d8f725b open | — | AreaTrend, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns/:id` (CampaignDetailPage) | campaigns.view | #600@d8f725b open | — | AreaTrend, ComparisonCard, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/inbox` (InboxPage) | leads.view | #591@bfa37b6 merged | — | EmptyState, FilterChips, OptionChips, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tasks` (TasksBoardPage) | leads.execute | — | — | BoardCard, FilterChips, OptionChips | ADOPTED BoardCard×1 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/follow-ups` (FollowUpsPage) | leads.view | — | — | EmptyState, FilterChips, OptionChips | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/companies` (CompaniesPage) | companies.view | — | — | Drawer, EmptyState | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects` (ProjectsPage) | projects.view | #600@d8f725b open | — | AreaTrend, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel | LEGACY · قديم: KpiCard×4 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` (ProjectDetailPage) | projects.view | #600@d8f725b open | — | AreaTrend, ChoiceSelect, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel, StatCard, Tabs | LEGACY · قديم: StatCard×5 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `overview` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `leads` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `sources` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `units` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `files` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `questions` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `campaigns` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `acquisition` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `automations` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `activities` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `reports` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `integrations` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/projects/:id` ▸ تبويب `development` | projects.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` (ReportsPage) | analytics.view | #586@d1134e3 merged | — | AreaTrend, ChoiceSelect, ComparisonCard, DateRangeBar, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, Tabs | LEGACY · قديم: KpiCard×18 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `overview` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `decision` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `real_estate` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `intel` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `marketing` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `quality` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `campaigns` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `platforms` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `team` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `lost` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `drivers` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `weekly` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `share` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/emails` (EmailsPage) | automation.view | #591@bfa37b6 merged | — | EmptyState, FilterChips, OptionChips, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` (IntegrationsPage) | integrations.view | — | — | ChoiceSelect, Drawer, EmptyState, FilterChips, MetricCard, OptionChips, ProviderMark, Sheet, Tabs | MIXED Sheet×2 · قديم: ChartCard×1 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `sources` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `sheets` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `ads` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `channels` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `api` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `webhooks` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `whatsapp` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `email` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `mailbox` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `calls` | integrations.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/readiness` (ReadinessPage) | أي مستخدم مسجّل | — | — | AreaTrend, ComparisonCard, KpiCard, MetricCard, PipelineFunnel, ProviderMark, Sheet | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/access` (AccessPage) | users.edit | — | — | ChoiceSelect, FilterChips, OptionChips, OptionPicker, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/access` ▸ تبويب `roles` | users.edit | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/access` ▸ تبويب `interface` | users.edit | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/access` ▸ تبويب `overrides` | users.edit | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/access` ▸ تبويب `preview` | users.edit | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/users` (UsersPage) | users.view | — | — | ChoiceSelect, Drawer, EmptyState, FilterChips, OptionChips | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` (SettingsPage) | settings.view | — | — | AreaTrend, ChoiceSelect, ComparisonCard, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `general` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `branding` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `leads` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `scoring` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `qualify` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `alerts` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `approvals` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `delivery` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `privacy` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings` ▸ تبويب `subscription` | settings.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/settings/profile` (ProfilePage) | أي مستخدم مسجّل | — | — | لا مكوّن مشترك | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/notifications` (NotificationsPage) | أي مستخدم مسجّل | — | — | EmptyState, FilterChips, OptionChips | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/dev/design-system` (DesignSystemPage) | أي مستخدم مسجّل | — | — | AreaTrend, ChoiceSelect, ComparisonCard, KpiCard, PipelineFunnel | LEGACY · قديم: KpiCard×1 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` (PlatformPage) | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ChoiceSelect, EmptyState, FilterChips, OptionChips, ProviderMark, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `companies` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `business` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `plans` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `apps` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `settings` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `support` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `audit` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `security` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `queues` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` (PlatformPage) | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ChoiceSelect, EmptyState, FilterChips, OptionChips, ProviderMark, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `companies` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `business` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `plans` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `apps` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `settings` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `support` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `audit` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `security` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `queues` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` (PlatformPage) | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ChoiceSelect, EmptyState, FilterChips, OptionChips, ProviderMark, Tabs | NONE | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `companies` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `business` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `plans` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `apps` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `settings` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `support` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `audit` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `security` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `queues` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
