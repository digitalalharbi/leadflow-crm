# مصفوفة التسليم — صفحة / تبويب (M10)

> مولَّدة من `App.tsx` ومن تصريحات التبويبات في الصفحات عبر `npm run matrix` (frontend/scripts/route-inventory.mjs). لا تُحرَّر يدويًا:
> الأدلة (PR, قبل/بعد, اختبار, CI, نشر حي, نواقص) تُضاف في `docs/redesign/matrix-evidence.json` بمفتاح الصفّ، ثم تُعاد التوليد.
> الحالة: `NO_EVIDENCE` لا شيء مسجَّل · `OPEN` أدلة ناقصة · `IMPLEMENTED_NOT_VERIFIED` أدلة محلية كاملة بلا تحقق حي · `LIVE_VERIFIED` يتطلب حقل `live` بدليل خارجي فقط.

الصفوف: 175 (OPEN: 37 · NO_EVIDENCE: 138). اعتماد مكتبة التصميم المشتركة في صفحات التطبيق (37): ADOPTED: 26 · MIXED: 5 · LEGACY: 2 · NONE: 4 — ADOPTED تستعمل المكتبة فقط، MIXED مع بطاقات قديمة، LEGACY قديمة فقط، NONE لا هذا ولا ذاك. صفحات يتيمة (ملف صفحة لا يصل إليه أي مسار): لا شيء.

| الصفحة/المسار | الدور | PR + SHA | رابط قبل/بعد | مكونات مشتركة | اعتماد مكتبة التصميم | تجربة تفاعل | مقاس/لغة/وضع | حالة CI | دليل نشر حي | نواقص | الحالة |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `/login` (LoginPage) | عام | #641 open | لا لقطات لهذه الشريحة | لا مكوّن مشترك | NONE | Login.test.tsx (اختيار مساحة العمل بشارة الدور) | لم يُمسح | — | — | الصفحة على AuthShell المشترك؛ خطوة اختيار المساحة فقط أُعيد بناؤها · ينقص: ci | OPEN |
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
| `/l/:token` (LeadPage) | عام | — | — | لا مكوّن مشترك | NONE | LeadPage.test.tsx | — | — | — | مستقلة عن المكتبة عمدًا: صفحة هبوط بعلامة المستأجر وتصميمه (designVars)، لا تُوحَّد بصريًا مع التطبيق · ينقص: ci | OPEN |
| `/reports/share/:token` (SharedReportPage) | عام | #586@d1134e3 merged | — | AreaTrend, ComparisonCard, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | LEGACY · قديم: KpiCard×11 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/r/:token` (SharedReportPage) | عام | #586@d1134e3 merged | — | AreaTrend, ComparisonCard, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | LEGACY · قديم: KpiCard×11 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/dashboard` (DashboardPage) | أي مستخدم مسجّل | #623, #632, #633 merged | docs/redesign/workspace/after-home-*.png, docs/redesign/workspace/dark-home-*.png (320/390/768/1440 dark LTR) | AreaTrend, BoardCard, BoardGrid, ComparisonCard, DateRangeBar, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, Tabs | ADOPTED BoardCard×4 BoardGrid×3 | InsightCards.test, RecommendationCards.test, NowBoard.test | 320/390/768/1440، فيض أفقي 0 (بعد إصلاح شريط خطوات الإعداد) | — | — | فحص 320 بعد دمج #641 معلّق على دمجه؛ IMPLEMENTED_NOT_VERIFIED · ينقص: ci | OPEN |
| `/dashboard` ▸ تبويب `today` | أي مستخدم مسجّل | #590@9dc0a95 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/dashboard` ▸ تبويب `performance` | أي مستخدم مسجّل | #590@9dc0a95 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/dashboard` ▸ تبويب `health` | أي مستخدم مسجّل | #590@9dc0a95 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/my-day` (MyDayPage) | leads.execute | — | docs/redesign/sales/after-my_day-* | AreaTrend, BoardCard, ComparisonCard, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel | ADOPTED BoardCard×1 | MyDay.test.tsx | 320 و390 و768 و1440، فاتح عربي وداكن LTR، فيض أفقي 0 | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: ci | OPEN |
| `/work` (MobileWork + WorkPage) | leads.execute | — | docs/redesign/sales/before-work-* / after-work-* | AreaTrend, BoardCard, BoardGrid, ChoiceSelect, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricPill, OptionChips, PipelineFunnel, StatusMark | ADOPTED BoardCard×2 BoardGrid×2 MetricPill×2 StatusMark×2 | Work.test.tsx (بطاقة القرار وبطاقات الصف) | 320 و390 و768 و1440، فاتح عربي وداكن LTR، فيض أفقي 0 | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: ci | OPEN |
| `/data-quality` (DataQualityPage) | leads.view | — | — | BoardCard, FilterChips, MetricCard, OptionChips, ProviderMark | ADOPTED BoardCard×1 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/automation` (AutomationPage) | automation.view | #595 merged | docs/redesign/automation-settings/before-automation-*.png / after-automation-*.png (390, 1440) | AreaTrend, BoardCard, BoardGrid, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, MetricPill, OptionChips, OptionPicker, PipelineFunnel, Sheet, Tabs | ADOPTED BoardCard×3 BoardGrid×2 MetricPill×1 Sheet×1 | AutomationBoard.test.tsx (drill, change pills, chart chips, period) | 390 و1440، فيض أفقي 0 | — | — | محرر القاعدة بخطوات (#615)؛ لم تُشغَّل e2e محليًا · ينقص: ci | OPEN |
| `/automation` ▸ تبويب `rules` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` ▸ تبويب `history` | automation.view | #611 open | docs/redesign/automation-settings/before-history-*.png / after-history-*.png (390, 1440) | ↑ صفحة المسار | ↑ | ActionHistory.test.tsx (runStages، البطاقات، أزرار القرار) | 390 و1440، فيض أفقي 0 | — | — | بيانات اللقطات صفوف محلية للتجربة فقط · ينقص: ci | OPEN |
| `/automation` ▸ تبويب `routines` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` ▸ تبويب `agents` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/automation` ▸ تبويب `sequence` | automation.view | #587@62171c0 merged, #595@226f86c merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/leads` (LeadsPage) | leads.view | — | docs/redesign/sales/after-leads-* | AreaTrend, ChoiceSelect, ComparisonCard, DateRangeBar, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, MetricPill, OptionChips, PipelineFunnel, PlatformChips | ADOPTED PlatformChips×1 MetricPill×6 | LeadsBoard | 320 و390 و768 و1440، فاتح عربي وداكن LTR، فيض أفقي 0 | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: ci | OPEN |
| `/leads/:id` (MobileLeadScreen + LeadDetailPage) | leads.view | — | docs/redesign/sales/before-lead-detail-* / after-lead-detail-*, after-lead-tall-1440-rtl.png | AreaTrend, BoardCard, BoardGrid, ChoiceSelect, ComparisonCard, Drawer, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, StatusMark, Tabs | MIXED BoardCard×4 BoardGrid×3 StatusMark×2 · قديم: ChartCard×1 | LeadWorkBoard.test.tsx, LeadNotesBoard.test.tsx | 320 و390 و768 و1440، فاتح عربي وداكن LTR، فيض أفقي 0 | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: ci | OPEN |
| `/leads/:id` ▸ تبويب `timeline` | leads.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/leads/:id` ▸ تبويب `automation` | leads.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/pipeline` (PipelinePage) | leads.view | — | docs/redesign/sales/after-pipeline-* | AreaTrend, ComparisonCard, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel | LEGACY · قديم: KpiCard×5 | — | 320 و390 و768 و1440، فاتح عربي وداكن LTR، فيض أفقي 0 | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: ci | OPEN |
| `/campaigns` (CampaignsPage) | campaigns.view | #625, #633, #610 (reports lane) | docs/redesign/workspace/after-ops-*, final-ops-*, final-revenue-* (390/1440) | AreaTrend, BoardCard, BoardGrid, ChoiceSelect, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, Tabs | MIXED BoardCard×3 BoardGrid×2 · قديم: KpiCard×5 | CampaignPanels.test, RevenuePanel chips on OptionChips | 390/1440 (+320/768 داكن للعمليات) | — | — | لقطة «قبل» للعمليات غير ممكنة: الجدول القديم يُعطّل كروم الآلي · ينقص: ci | OPEN |
| `/campaigns` ▸ تبويب `overview` | campaigns.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns` ▸ تبويب `attention` | campaigns.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns` ▸ تبويب `campaigns.decide.attention` | campaigns.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns` ▸ تبويب `proposals` | campaigns.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns` ▸ تبويب `campaigns.decide.proposals` | campaigns.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns` ▸ تبويب `agents` | campaigns.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/campaigns` ▸ تبويب `campaigns.decide.agents` | campaigns.view | #600@d8f725b open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` (TrackingPage) | tracking.view | — | — | AreaTrend, BoardCard, BoardGrid, ChoiceSelect, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, MetricPill, OptionChips, PipelineFunnel, Tabs | MIXED BoardCard×2 BoardGrid×3 MetricPill×12 · قديم: KpiCard×2 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/tracking` ▸ تبويب `links` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `forms` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `qr` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `health` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `attribution` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking` ▸ تبويب `destinations` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` (FormBuilderPage) | tracking.view | — | — | BoardCard, BoardGrid, ChoiceSelect, Drawer, EmptyState, FilterChips, MetricPill, OptionChips, StatusMark, Tabs | ADOPTED BoardCard×1 BoardGrid×1 MetricPill×5 StatusMark×2 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/tracking/forms/:id` ▸ تبويب `basics` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `design` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `thanks` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `tracking` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `intent` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/tracking/forms/:id` ▸ تبويب `page` | tracking.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/connect/authorize` (ConnectAssistantPage) | أي مستخدم مسجّل | #613 open | — | BoardCard, FilterChips, OptionChips | ADOPTED BoardCard×1 | ConnectAssistant.test.tsx | — | — | — | لا لقطات قبل/بعد: تحتاج عميل OAuth حقيقيًا · ينقص: beforeAfter, viewports, ci | OPEN |
| `/audit` (AuditPage) | audit.view | — | — | EmptyState, FilterChips, MetricPill, OptionChips | ADOPTED MetricPill×1 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/partners` (PartnersPage) | partners.view | #625 merged, slice f (seed) | docs/redesign/workspace/f-partners-390/1440.png (داكن LTR، بيانات تجريبية مُعلَّمة) | AreaTrend, BoardCard, BoardGrid, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel | ADOPTED BoardCard×1 BoardGrid×1 | Partners.test, E2EWorkspaceSeederTest | 390/1440، فيض أفقي 0 | — | — | IMPLEMENTED_NOT_VERIFIED · ينقص: ci | OPEN |
| `/visits` (VisitsPage) | visits.view \| reservations.view | — | docs/redesign/sales/after-visits-* | EmptyState, FilterChips, OptionChips | NONE | VisitsBoard | 320 و390 و768 و1440، فاتح عربي وداكن LTR، فيض أفقي 0 | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: ci | OPEN |
| `/agents` (AgentsPage) | campaigns.view | #616 open | — | AreaTrend, BoardCard, ComparisonCard, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel, StatusMark, Tabs | ADOPTED BoardCard×1 StatusMark×1 | agents.spec.ts معرّفاتها محفوظة (لم تُشغَّل محليًا) | — | — | — | لا لقطات قبل/بعد بعد · ينقص: beforeAfter, viewports, ci | OPEN |
| `/agents` ▸ تبويب `chat` | campaigns.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/agents` ▸ تبويب `mine` | campaigns.view | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/creatives` (CreativesPage) | campaigns.view | #625 merged | docs/redesign/workspace/dark-creatives-320/390/768/1440.png | AreaTrend, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, PlatformChips | ADOPTED PlatformChips×1 | Creatives.test | 320/390/768/1440، فيض أفقي 0 | — | — | IMPLEMENTED_NOT_VERIFIED · ينقص: ci | OPEN |
| `/campaigns/:id` (CampaignDetailPage) | campaigns.view | #610, #633 | docs/redesign/workspace/t-campaign-detail-320/390/768/1440.png (داكن LTR، حملة تجريبية مُعلَّمة من seed-e2e --with-workspace) | AreaTrend, BoardCard, BoardGrid, ComparisonCard, FilterChips, KpiCard, MetricCard, MetricPill, OptionChips, PipelineFunnel | ADOPTED BoardCard×2 BoardGrid×1 MetricPill×4 | CampaignFeedback.test (AdCard verdict) | 320/390/768/1440، فيض أفقي 0 | — | — | فيض أفقي عند 320/390 من شريط الإجراءات أُصلح (flex-wrap)؛ IMPLEMENTED_NOT_VERIFIED · ينقص: ci | OPEN |
| `/inbox` (InboxPage) | leads.view | — | — | BoardCard, BoardGrid, EmptyState, FilterChips, OptionChips, Tabs | ADOPTED BoardCard×6 BoardGrid×1 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/tasks` (TasksBoardPage) | leads.execute | — | docs/redesign/sales/after-tasks-* | BoardCard, FilterChips, OptionChips | ADOPTED BoardCard×1 | TasksBoard.test.tsx | 320 و390 و768 و1440، فاتح عربي وداكن LTR، فيض أفقي 0 | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: ci | OPEN |
| `/follow-ups` (FollowUpsPage) | leads.view | — | docs/redesign/sales/after-follow_ups-* | EmptyState, FilterChips, OptionChips | NONE | — | 320 و390 و768 و1440، فاتح عربي وداكن LTR، فيض أفقي 0 | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: ci | OPEN |
| `/companies` (CompaniesPage) | companies.view | #623 merged | docs/redesign/workspace/after-companies-*.png | BoardCard, BoardGrid, Drawer, EmptyState, FilterChips, MetricPill, OptionChips | ADOPTED BoardCard×1 BoardGrid×1 MetricPill×4 | Companies.test | 390/1440 | — | — | لا مسار /companies/:id لمساحة العمل؛ /platform/companies/:id تابع لـM1/M2 · ينقص: ci | OPEN |
| `/projects` (ProjectsPage) | projects.view | #623, #625 merged | docs/redesign/workspace/before-/after-projects-*.png | AreaTrend, BoardCard, BoardGrid, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, OptionChips, PipelineFunnel | ADOPTED BoardCard×1 BoardGrid×1 | Projects.test | 390/1440 | — | — | IMPLEMENTED_NOT_VERIFIED · ينقص: ci | OPEN |
| `/projects/:id` (ProjectDetailPage) | projects.view | #625, #633, #641-free slice f | docs/redesign/workspace/t-tab-<overview\|leads\|sources\|units\|files\|questions\|campaigns\|acquisition\|automations\|activities\|reports\|integrations>-320/390/768/1440.png, f-pj-dev-* (داكن LTR) | AreaTrend, BoardCard, BoardGrid, ChoiceSelect, ComparisonCard, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, MetricPill, OptionChips, PipelineFunnel, Tabs | ADOPTED BoardCard×13 BoardGrid×13 MetricPill×8 | ProjectWorkspace.test, ProjectDevelopment.test, ProjectLeadSources.test | 320/390/768/1440 للتطوير، فيض أفقي 0 | — | — | كل التبويبات الـ13 على بطاقات مشتركة ولقطاتها 320/390/768/1440؛ لا لقطات «قبل» مقترنة؛ IMPLEMENTED_NOT_VERIFIED · ينقص: ci | OPEN |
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
| `/reports` (ReportsPage) | analytics.view | — | — | AreaTrend, ChoiceSelect, ComparisonCard, DateRangeBar, Drawer, EmptyState, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, Tabs | LEGACY · قديم: KpiCard×10 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/reports` ▸ تبويب `overview` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `decision` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `real_estate` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `intel` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `marketing` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `quality` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `campaigns` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `platforms` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `content` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `site` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `salesfunnel` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `team` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `lost` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `drivers` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `weekly` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/reports` ▸ تبويب `share` | analytics.view | #586@d1134e3 merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/emails` (EmailsPage) | automation.view | — | — | BoardCard, BoardGrid, EmptyState, FilterChips, OptionChips, Tabs | ADOPTED BoardCard×6 BoardGrid×1 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/integrations` (IntegrationsPage) | integrations.view | — | — | BoardCard, ChoiceSelect, Drawer, EmptyState, FilterChips, MetricCard, MetricPill, OptionChips, PlatformChips, ProviderMark, Sheet, Tabs | MIXED PlatformChips×1 MetricPill×5 Sheet×2 · قديم: ChartCard×1 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/integrations` ▸ تبويب `channels` | integrations.view | #588@61ee778 merged, #594@f75d17a merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `attribution` | integrations.view | #588@61ee778 merged, #594@f75d17a merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/integrations` ▸ تبويب `feedback` | integrations.view | #588@61ee778 merged, #594@f75d17a merged | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/readiness` (ReadinessPage) | أي مستخدم مسجّل | #623 merged | docs/redesign/workspace/dark-readiness-320/390/768/1440.png | AreaTrend, ComparisonCard, FilterChips, KpiCard, MetricCard, OptionChips, PipelineFunnel, ProviderMark, Sheet | NONE | filter chips (Readiness) | 320/390/768/1440، فيض أفقي 0 | — | — | لا لقطة قبل/بعد مقترنة؛ IMPLEMENTED_NOT_VERIFIED · ينقص: ci | OPEN |
| `/access` (AccessPage) | users.edit | — | — | ChoiceSelect, FilterChips, OptionChips, OptionPicker, Tabs | NONE | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/access` ▸ تبويب `roles` | users.edit | #618 open | — | ↑ صفحة المسار | ↑ | RoleCard.test.tsx | — | — | — | لا لقطات قبل/بعد بعد · ينقص: beforeAfter, viewports, ci | OPEN |
| `/access` ▸ تبويب `interface` | users.edit | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/access` ▸ تبويب `overrides` | users.edit | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/access` ▸ تبويب `preview` | users.edit | — | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/users` (UsersPage) | users.view | #608 open | docs/redesign/automation-settings/before-users-*.png / after-users-*.png (390, 1440) | ChoiceSelect, Drawer, EmptyState, FilterChips, OptionChips, Sheet | ADOPTED Sheet×1 | TeamBoard.test.tsx (الدعوات) | 390 و1440، فيض أفقي 0 | — | — | لا لقطة لنموذج المستخدم (Sheet) نفسه · ينقص: ci | OPEN |
| `/settings` (SettingsPage) | settings.view | — | — | AreaTrend, BoardCard, BoardGrid, ChoiceSelect, ComparisonCard, EmptyState, FilterChips, KpiCard, MetricPill, OptionChips, PipelineFunnel | ADOPTED BoardCard×4 BoardGrid×4 MetricPill×1 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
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
| `/settings/profile` (ProfilePage) | أي مستخدم مسجّل | #612 open | docs/redesign/automation-settings/before-profile-*.png / after-profile-*.png (390, 1440) | FilterChips, OptionChips, StatusMark | ADOPTED StatusMark×2 | ProfileHero.test.tsx | 390 و1440، فيض أفقي 0 | — | — | بطاقات التنبيهات والأمان لم تُعد بناءها · ينقص: ci | OPEN |
| `/notifications` (NotificationsPage) | أي مستخدم مسجّل | — | — | BoardCard, BoardGrid, EmptyState, FilterChips, MetricPill, OptionChips | ADOPTED BoardCard×1 BoardGrid×1 MetricPill×3 | — | — | — | — | لا أدلة من M4؛ على صاحب المسار تعبئة هذا الصف بقبل/بعد وPR وSHA · ينقص: beforeAfter, interaction, viewports, ci | OPEN |
| `/dev/design-system` (DesignSystemPage) | أي مستخدم مسجّل | — | — | AreaTrend, BoardCard, BoardGrid, ChoiceSelect, ComparisonCard, EmptyState, FilterChips, KpiCard, MetricPill, OptionChips, PipelineFunnel, PlatformChips, Sheet, StatusMark | MIXED BoardCard×3 BoardGrid×1 PlatformChips×1 MetricPill×2 StatusMark×2 Sheet×1 · قديم: KpiCard×1 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` (PlatformPage) | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | BoardCard, BoardGrid, ChoiceSelect, Drawer, EmptyState, FilterChips, MetricPill, OptionChips, ProviderMark, Sheet, Tabs | ADOPTED BoardCard×6 BoardGrid×6 MetricPill×20 Sheet×5 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `companies` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `services` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `usage` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `business` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `plans` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `apps` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `settings` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `support` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `audit` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `security` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform` ▸ تبويب `queues` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` (PlatformPage) | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | BoardCard, BoardGrid, ChoiceSelect, Drawer, EmptyState, FilterChips, MetricPill, OptionChips, ProviderMark, Sheet, Tabs | ADOPTED BoardCard×6 BoardGrid×6 MetricPill×20 Sheet×5 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `companies` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `services` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `usage` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `business` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `plans` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `apps` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `settings` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `support` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `audit` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `security` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/:section` ▸ تبويب `queues` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` (PlatformPage) | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | BoardCard, BoardGrid, ChoiceSelect, Drawer, EmptyState, FilterChips, MetricPill, OptionChips, ProviderMark, Sheet, Tabs | ADOPTED BoardCard×6 BoardGrid×6 MetricPill×20 Sheet×5 | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `companies` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `services` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `usage` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `business` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `plans` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `apps` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `settings` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `support` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `audit` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `security` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
| `/platform/companies/:id` ▸ تبويب `queues` | مالك المنصة | #588@61ee778 merged, #594@f75d17a merged, #599@8d91bc0 open | — | ↑ صفحة المسار | ↑ | — | — | — | — | لا دليل مسجَّل | NO_EVIDENCE |
