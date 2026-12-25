# سجل تقدم Lead-to-Revenue

سجل دائم لاستئناف المهمة مباشرة (المواصفة §14.7 وأمر التنفيذ النهائي §9). لا أسرار ولا بيانات حساسة فيه، ولا سجل موازٍ له.
**المرجع النهائي هو Git و CI**: عند التعارض مع هذا الملف، Git هو الصحيح.

آخر مراجعة: 2026-12-24 20:30 UTC تقريبًا، من REST (`gh api repos/digitalalharbi/leadflow-crm/...`) ومن كود develop عند `112b1c32`، لا من الذاكرة.

## 1. الخلاصة (اقرأها أولًا)

- **develop** = `112b1c32` (بعد #569). كل الطلبات #521 إلى #571 (عدا #564) مدموجة، وكلها أسلاف لهذا الرأس (فُحص بـ`git merge-base --is-ancestor`)، بما فيها الأربعة المكدّسة (#536 و#555 و#560 و#562): قاعدتها فرع لا develop، لكن أصولها وصلت develop عبر الأب.
- **main** = `fba3571d` (#519)، وهو آخر نشر إنتاج ناجح (تشغيل 51554351831). **لا شيء من #521-#571 منشور على الإنتاج.** #564 (develop إلى main) مفتوح وحالته `unstable` وقت القراءة. لذلك لا بند هنا `DEPLOYED` ولا `LIVE_VERIFIED`.
- **CI على رأس develop `112b1c32`** وقت القراءة: Frontend نجح، Backend وPlaywright قيد التشغيل. لا يُكتب CI_PASSED للإصدار قبل نجاح الثلاثة على هذا الرأس نفسه.
- **staging: `STAGING_NOT_CONFIGURED`.** تشغيل Deploy staging 51659091213 «نجح» لكن مهمة `Deploy to staging VPS` كانت `skipped`. **skipped ليس نشرًا.** لا يُعتمد على staging دليلًا لأي بند.
- **لا PR ولا فرع مرفوع** لمسار L (التصميم والجوال) ولا لمسارات الجولة الثالثة لـWSLA (الإرسال والاستقبال) ولا Journey/Attribution/QA. انظر §5 و§6.
- لا شيء هنا `LIVE_VERIFIED`: لا تجربة حية ولا متصفح على الإنتاج.

## 2. مفردات الحالة

| الحالة | المعنى هنا |
|---|---|
| MERGED | مدموج في develop (أو في فرع مكدّس ثم develop، ويُذكر) |
| CI_PASSED | Backend وFrontend نجحا **معًا على رأس الـPR نفسه** (E2E لا يعمل على PR فرعي إلى develop، docs/GITHUB_FLOW.md). غيابها يعني فشل أو إلغاء أو لا فحوصات على ذلك الرأس، لا أن الكود سليم |
| DEPLOYED | نشر فعلي على الإنتاج، لا skipped. **لا بند الآن** |
| LIVE_VERIFIED | تجربة وظيفية حقيقية على الإنتاج بدليل. **لا بند الآن** |
| IMPLEMENTED_NOT_VERIFIED | كود مكتوب ومُختبر محليًا أو بـCI، غير مثبت في البيئة الحية |
| AWAITING_CREDENTIALS / AWAITING_PROVIDER_APPROVAL | مكتمل داخليًا، ينتظر مفتاحًا أو تطبيقًا أو موافقة مزوّد عند المالك |
| BLOCKED_EXTERNAL | مانع خارجي مثبت (DNS/TLS، staging غير مهيأ) |

سبب غياب CI_PASSED عن كثير من الصفوف: رأس الـPR كان `failure` أو `cancelled` (إلغاء تلقائي عند توالي الدمج، وتنسيق Pint واستيراد `apiPost` أُصلحا لاحقًا في #568 و#570 و#571). الحكم على الكود الحالي هو CI على رأس develop لا على رؤوس الـPR القديمة.

## 3. الطلبات المدموجة #521 إلى #571، حسب المسار

عمود «دمج develop» هو `merge_commit_sha` (أول 8 أحرف). كل صف: MERGED، ومعه ما يلزم من الحالات الأخرى.

### A: لوحة الأدمن والمساحات والمفاتيح

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #521 | إصلاح 500 في لوحة مركز التكاملات عند فشل رسالة لعميل | `91f79f83` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | IntegrationHubTest | لم يُفتح مركز التكاملات على الإنتاج بعد النشر |
| #527 | لوحة الأدمن: حالة التطبيقات وسجل التدوير وبريد النظام | `6a3c6380` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | Backend: نجح، Frontend: نجح | PlatformOAuthAppsTest، PlatformApps.test.tsx | لم تُسجَّل تطبيقات المنصات ولم تُدخل معرّفاتها؛ لا ربط حقيقي |
| #543 | المساحة تتصل بالموافقة فقط (لا مفاتيح تطبيق عند المساحة) | `0dfaa96c` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | Backend: نجح، Frontend: نجح | AdConnectionsTest، IntegrationSecretsIsolationTest، WorkspaceCannotReachAnotherWorkspacesConnectionTest (عزل A/B)، MailGoesThroughOneDoorTest | لم يُنظر إليه على الإنتاج |
| #551 | نقل الاتصالات اليدوية للاعتماد بعد فحص عدم الفقد (ترحيل 2026_12_25_100000) | `febb3e5f` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | ManualConnectionMigrationTest | الترحيل لم يُشغَّل على الإنتاج؛ لم يُنقل اتصال عامل حقيقي |
| #559 | حصة الذكاء لكل باقة، مغلقة افتراضيًا (ترحيل 2026_12_25_110000_create_ai_usage) | `7399b100` | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | Backend: أُلغي، Frontend: نجح | PlatformAiQuotaTest | قرار الذكاء والحصة عند المالك؛ لا تسقيف تكلفة موثق (حد عدد مكالمات فقط) |
| #566 | X في لوحة الأدمن، اعتمادات مشتقة من الربط المعتمد، الذكاء مغلق حتى يفتحه المالك | `68abc677` | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_PROVIDER_APPROVAL | Backend: فشل، Frontend: فشل | AdminGapsTest، PlatformOAuthAppsTest، Readiness.providers.test.tsx | اعتماد X Ads API الرسمي غير مثبت؛ لا تحقق حي |
| #571 | إصلاح develop: استيراد apiPost وتحديث اختبار ProjectLeadSources وحذف مفتاح i18n مكرر | `08b67218` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | ProjectLeadSources.test.tsx | عالج الأعراض؛ لا اختبار مانع جديد لفقد الاستيراد |

### B: نموذج البيانات والهوية والإسناد

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #522 | مفردات LifecycleEvent الموحدة | `5e897174` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | LifecycleEventTest | غير منشور ولا متحقق منه حيًا |
| #528 | سجل الاستقبال intake_events (منع تكرار، دليل، غير المعيّن، احتفاظ). PR بلا فروق ملفات: محتواه وصل عبر #533 | `21cc66b1` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | IntakeLedgerTest (في #533) | لا تحقق حي |
| #533 | الإسناد كتاريخ (verified/inferred/unattributed) ونسبة التغطية في LeadCounters (ترحيلات 110000/111000) | `41b974d6` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: فشل | IntakeLedgerTest، LeadAttributionTest | لا تحقق حي؛ أمرا leadflow:attribution-evaluate وleadflow:prune-payloads لم يُشغَّلا على الإنتاج |
| #547 | جهة اتصال واحدة وفرصة لكل مشروع + معاينة الدمج (ترحيل 112000) | `53365ccf` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | ContactsOpportunitiesTest، IsolationRound4Test | الترحيل يغيّر فهرسًا فريدًا على leads؛ لم يُختبر بحجم بيانات واقعي ولا نافذة هادئة؛ أمر leadflow:contacts-link لم يُشغَّل |

### C: مصادر الحملات والمزامنة

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #526 | اختيار نموذج المنصة ومعاينته وربطه بمشروع + قائمة النماذج غير المعيّنة | `a5766e66` | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | Backend: فشل، Frontend: فشل | FormConnectionCentreTest، UnmappedFormsBoard.test.tsx | لا اتصال حقيقي بمنصة |
| #534 | لماذا لا حملة للعملاء المدفوعين + استنتاج الحملة من معرّف الإعلان | `8c197e50` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | AttributionGapsTest، AttributionGapsBoard.test.tsx | إصلاح سناب لم يُطبَّق على الإنتاج |
| #540 | حقيقة المزامنة: فصل الربط عن وصول العملاء وعدّ التوقيعات المرفوضة | `8b58efcd` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | Backend: نجح، Frontend: نجح | SyncHealthBoardTest | لا مزامنة حقيقية |
| #548 | عدّ التوقيعات المرفوضة لميتا ولينكدن | `d3d31360` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED، AWAITING_PROVIDER_APPROVAL | Backend: نجح، Frontend: نجح | SyncHealthBoardTest | موافقة لينكدن Lead Sync عند المالك |
| #554 | سحب استدراكي من تاريخ محدد (نقطة توقف، استئناف، قبل/بعد) (ترحيل 120000) | `490ade26` | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | Backend: فشل، Frontend: نجح | SourceCatchUpTest، CatchUpPanel.test.tsx | لم يُجرَّب مع حساب إعلاني حقيقي |
| #558 | الإنفاق بعملتين لا يُجمع، والصفر المُبلَّغ ليس غياب تكلفة + docs/ATTRIBUTION_GAPS_RUNBOOK.md | `6b38be39` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | CampaignMetricsSpendRulesTest | الدليل لم يُطبَّق على الإنتاج |

### D: روابط التتبع وواتساب

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #532 | محرك قياس روابط التتبع: أنواع وجهات، أمان، سجل تعديل (ترحيل 130000) | `b8ff3955` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | TrackingEngineTest، TrackingLinksMeasurementTest، LinkCentre.test.tsx، LinkWizard.test.tsx | لا تحقق حي؛ E2E tracking-health لم يُقرأ حكمه على develop |
| #541 | عقد مقاييس واتساب: دفتر وارد منفصل، محاكاة اختبار (ترحيل 131000) | `988c0e80` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED، AWAITING_PROVIDER_APPROVAL | Backend: نجح، Frontend: نجح | TrackingWhatsappMetricsTest | لا استقبال حقيقي؛ النقر ليس رسالة |
| #546 | لوحة واتساب في مركز الروابط | `eba34a88` | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_PROVIDER_APPROVAL | Backend: أُلغي، Frontend: نجح | WhatsappMetricsPanel.test.tsx، TrackingWhatsappMetricsTest | لا مزوّد حي |

### E: صفحات الهبوط والنماذج

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #537 | رحلة صفحة الهبوط يكتبها الخادم + تقرير الجلسات | `da70121e` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | LandingJourneyTest، LandingJourneyReportTest، JourneyBoard.test.tsx | لا تحقق حي من جوال |
| #550 | دورة حياة الصفحة: إصدارات واستعادة و/p/ وقوالب عامة (ترحيلات 140000/141000) | `2f5b65cc` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: فشل، Frontend: نجح | LandingLifecycleTest، FormVersioningApiTest، LeadSourcesAndLandingPagesTest، VersionsPanel.test.tsx | لا نشر ولا فتح على الإنتاج |
| #555 | نموذج خارجي: مفاتيح عامة محددة النطاق، سياسة origins، webhook موقّع، SDK خفيف. مدموج في فرع #550 المكدّس ثم وصل develop | `c70cbbaa` (قاعدته feat/l2r-e-lifecycle) | MERGED، IMPLEMENTED_NOT_VERIFIED | لا فحوصات على الرأس (PR مكدّس على فرع، لا develop) | ExternalFormKeysTest، ExternalKeysPanel.test.tsx | لا موقع خارجي حقيقي جُرّب |
| #560 | النطاق المخصص: إثبات ملكية DNS TXT (الحالة والتحقق). مدموج في فرع مكدّس | `783b5c4f` (قاعدته feat/l2r-e2-external-form) | MERGED، IMPLEMENTED_NOT_VERIFIED، BLOCKED_EXTERNAL | لا فحوصات على الرأس (PR مكدّس على فرع، لا develop) | LandingDomainTest، DomainPanel.test.tsx | الخدمة وTLS خارجية؛ لا يُعلَن جاهزًا بمجرد TXT |
| #562 | اختبار قبول صفحة→حملة→إرسال→إعادة→عميل/مهمة/أتمتة/تقرير. مدموج في فرع مكدّس | `475002a4` (قاعدته feat/l2r-e2-external-form) | MERGED، IMPLEMENTED_NOT_VERIFIED | لا فحوصات على الرأس (PR مكدّس على فرع، لا develop) | LandingToRevenueAcceptanceTest | اختبار محلي بـPHPUnit؛ لا جوال حقيقي ولا إنتاج |

### F: التوزيع والمتابعة و«يومي»

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #523 | ساعة المحاولات وتغطية التواصل (ترحيل 150000) | `e45185b4` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | ContactCoverageTest، ContactCoverageBoard.test.tsx | لا تحقق حي |
| #535 | التوزيع بعضوية المشروع والسعة والساعات + طابور غير المعيّن (ترحيل 150100) | `865887c2` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | DistributionGuardsTest | لا تحقق حي؛ توحيد تعريف SLA بين لوحة الفريق و«يومي» لا يثبته اختبار مسمّى |
| #545 | «يومي»: طابور مركزي، استلام، توزيع، تأجيل بسبب | `27b7412b` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: فشل، Frontend: نجح | MyDayQueueTest، MyDayTest، MyDay.test.tsx | لا تحقق حي |
| #549 | بطاقة العميل: كتلة الاتصال، المحاولات البشرية منفصلة عن الآلية | `94400f30` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | CustomerCardContactTest، ContactCard.test.tsx | لا تحقق حي |

### G: الأتمتة والتأهيل

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #531 | المحرك: مفردات المشغلات، معاينة dry-run، اعتماد المسؤول قبل التشغيل (ترحيل 160000) | `84884555` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | AutomationVocabularyAndApprovalTest، DraftTryPanel.test.tsx | لا تحقق حي |
| #542 | تسلسل المتابعة: محاولات، فواصل، ساعات عمل، قواعد توقف، تصعيد، إعادة آمنة (ترحيل 161000) | `9420528e` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: فشل | ContactSequenceTest، ContactSequencePanel.test.tsx | لا تحقق حي؛ لا إرسال خارجي |
| #553 | قواعد تأهيل لكل مشروع، إصدار القاعدة والثقة، «ما رد» (ترحيل 162000) | `02ecdc55` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | QualificationProjectAndUnreachableTest، QualificationMark.test.tsx | قواعد التأهيل لم تُعدّ بعد عند المالك |
| #557 | سيناريو: تواصل ثم مؤهل يكمل التسلسل | `e927b321` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | ContactToQualifiedScenarioTest | لا تحقق حي |
| #565 | فواصل مخصصة، صياغة الانسحاب لواتساب، مهلة أول تواصل لكل عميل + تصعيد المدير (ترحيل 220000) | `37fa90f4` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: فشل، Frontend: فشل | ContactSequenceDeadlineTest | قالب مختلف لكل خطوة بمعاينة: لم يثبت حيًا |

### H: مهتم للعقار

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #524 | قالب العقار: تعارض الزيارات، حجز واحد للوحدة، توفر موثّق (ترحيل 170000) | `aab31aaa` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | RealEstateIntegrityTest، VisitConflictNotice.test.tsx | لا تحقق حي |
| #539 | صفحة الفرصة، أولوية بقاعدة معلنة، تبديل القالب | `d07ce524` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | RealEstateOpportunityTest، OpportunityCard.test.tsx | لا تحقق حي |
| #552 | تقرير مبيعات العقار (تحليلات + مباشر + محفوظ) | `974f36d0` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: فشل، Frontend: فشل | RealEstateAcceptanceTest، RealEstateSection.test.tsx | لا تحقق حي |
| #556 | حزمة أتمتة العقار + تقويم الزيارات وإسنادها | `7a6432b0` | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | Backend: فشل، Frontend: فشل | RealEstateAutomationPackTest، RealEstateVisitCalendarTest، VisitsCalendar.test.tsx | تقويمات Google/Microsoft تنتظر تطبيقات المالك |
| #569 | خطوات الإغلاق، حجز بمهلة، تكلفة/إيراد مؤكدان، تقويم يوم/أسبوع/شهر (ترحيل 230000) | `112b1c32` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: نجح | RealEstateClosingTest، DealClosingPanel.test.tsx، VisitsCalendar.test.tsx | لا اختبار شبكة الشهر على 320px؛ لا تذكير داخلي قبل انتهاء الحجز يثبته اختبار |

### I: مركز التواصل والإشعارات

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #567 | مركز التواصل: خط زمني موحد، سجل مزودي واتساب بأعلام القدرة، فئتا إشعار customer_reply وapproval_needed، شريط حالة القنوات | `79cffa60` | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | Backend: فشل، Frontend: فشل | CommunicationCentreTest، ProductionReadinessTest، ContactTimeline.test.tsx، Inbox.test.tsx | لا تحويل لحدث WSLA الوارد إلى رسالة فعلية؛ ReplyReceived من webhook لم يُجرَّب end-to-end |

### J: القرار والتقارير

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #525 | مقاييس القرار مرة واحدة وست واجهات قرار | `eedf7712` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | DecisionMetricsTest، SharedReportPeriodTest، DecisionBoards.test.tsx | لا تحقق حي |
| #536 | تبويبات التقرير العام، فترة القارئ، تحديث، شعار. مدموج في فرع #525 المكدّس | `8a316d94` (قاعدته feat/l2r-j-metrics) | MERGED، IMPLEMENTED_NOT_VERIFIED | لا فحوصات على الرأس (PR مكدّس على فرع، لا develop) | SharedReportPeriodTest، SharedReportSlides.test.tsx | لا تحقق حي؛ لا فحوصات على رأسه |

### K: التغذية الراجعة وصحة البيانات والعزل

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #529 | سجل تغذية نتائج المبيعات: معرّف ثابت، بوابة إيقاف، موافقة، سجل ردود (ترحيل 200000) | `6c5f7750` | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_PROVIDER_APPROVAL | Backend: أُلغي، Frontend: نجح | ConversionLedgerTest، ConversionExportTest، ConversionDestinationsTest | مغلق افتراضيًا؛ لا إرسال حقيقي؛ أسماء أحداث تيك توك وسناب غير مؤكدة (OutcomeCapabilities: UNVERIFIED) |
| #530 | تلميحات تحسين تشغيلية (حجم مقابل جودة، تأخر أول تواصل، عملاء بلا محاولة) | `c765aef1` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | OptimisationHintsTest | لا تحقق حي؛ لا تغيير إنفاق تلقائي |
| #538 | لوحة صحة البيانات (فشل المزامنة، مصادر ساكتة، عملاء بلا مشروع، فجوة الإسناد) | `86dbf818` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | DataQualityTest، ListQueryCountTest، DataQuality.test.tsx | لا تحقق حي |
| #544 | مسح عزل Lead-to-Revenue وفهارس المسارات الساخنة (ترحيل 201000) | `97667225` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | LeadToRevenueIsolationTest، HotPathIndexGuardTest | الفهارس لم تُطبَّق على الإنتاج؛ لم يُقَس الأداء بحجم واقعي |

### L: التصميم والتنقل والجوال

| المسار | البند | PR | SHA | الحالة | الدليل | الفجوة |
|---|---|---|---|---|---|---|
| L | مسح الشاشات 320/390/768 (موظف + عام + المنصة) ومنع القوائم الأصلية | PR هذا الفرع | انظر الـPR | IMPLEMENTED_NOT_VERIFIED | `mobile-sweep.spec.ts` محليًا على Chromium (Pixel 7): 96 + 32 نجحت، Vitest 876 نجح، lint/typecheck/build نظيفة | لا WebKit ولا تحقق حي؛ `integrations` ما زالت تحت «الإدارة» لا «مصادر التسويق»؛ نصوص التسويق/القانون فيها «ماذا/لماذا» خارج فحص المعجم |

### إصلاحات تكامل وتنسيق

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #563 | إصلاح اختبار DataQuality: محاكاة نقطة attribution-gaps | `c45c57a7` | MERGED، CI_PASSED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح | DataQuality.test.tsx | - |
| #568 | Pint على routes/api.php | `0e95334b` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: فشل، Frontend: فشل | Pint | - |
| #570 | Pint على ملفي مركز التواصل (متابعة #567) | `44c4beba` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: فشل، Frontend: فشل | Pint | - |

### توثيق

| PR | البند | دمج develop | الحالة | CI على رأس الـPR | ما يثبته | ما لم يثبت |
|---|---|---|---|---|---|---|
| #561 | سجل التقدم (هذا الملف، النسخة الأولى) | `55df7b70` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح | - | - |
## 4. تغطية متطلبات المواصفات الثلاث

المواصفات: (1) `MOHTAM_LEAD_GENERATION_EXECUTION.md` (Lead-to-Revenue)، (2) `MOHTAM_FINAL_EXECUTION.md`، (3) مرجع WSLA الفني كما يلخصه (2) §4 و`docs/WSLA.md`. أمر `MOHTAM_MASTER_EXECUTION.md` ليس بين الملفات التي قُرئت لهذا السجل؛ حالته في `docs/REQUIREMENTS_MATRIX.md`.
الأعمدة: المتطلب، الحالة، الدليل (PR/اختبار)، ما لم يثبت.

### 4.1 Lead-to-Revenue (المواصفة 1)

| § | المتطلب | الحالة | الدليل | ما لم يثبت |
|---|---|---|---|---|
| 2.1-2.3 | الأدمن مرجع الأسرار، المساحة بلا مفاتيح عامة، هجرة الربط اليدوي دون فقد | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | #527 #543 #551 #566؛ PlatformOAuthAppsTest، IntegrationSecretsIsolationTest، WorkspaceCannotReachAnotherWorkspacesConnectionTest، ManualConnectionMigrationTest | لا تطبيق منصة مسجّل؛ الهجرة لم تُشغَّل على الإنتاج؛ لا إعادة ربط رسمية حقيقية |
| 2.4 | واتساب بمزود وadapter دون تفعيل جديد | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | #567 (سجل المزودين وأعلام القدرة)؛ WSLA من #298 قبل هذه الدفعة | لا إرسال أو استقبال حقيقي |
| 2.5 | الذكاء خدمة منصة بحصص، مغلق افتراضيًا، التأهيل بالقواعد | MERGED، IMPLEMENTED_NOT_VERIFIED | #559 #566؛ PlatformAiQuotaTest، AdminGapsTest؛ التأهيل بالقواعد #553 | قرار المالك والحصة؛ الحد عدد مكالمات لا سقف إنفاق مالي |
| 2.6 | عرض محفوظ ورابط حي ولقطة مجمدة منفصلة | MERGED، IMPLEMENTED_NOT_VERIFIED | #525 #536؛ SharedReportPeriodTest، LiveReportShareTest (#569) | لا رابط حي ولا لقطة على الإنتاج |
| 2.7 | إشعارات داخلية تعمل، البريد وواتساب لاحقًا | MERGED، IMPLEMENTED_NOT_VERIFIED | #567 (customer_reply، approval_needed) | بريد المنصة ما زال يفشل في المصادقة (PROJECT_STATE)؛ لا إشعار ردّ من webhook حقيقي |
| 3, 3.1 | دورة واحدة وبيانات موحدة: حدث، جهة اتصال، فرصة، إسناد، لا فقد ولا تكرار | MERGED، IMPLEMENTED_NOT_VERIFIED | #522 #528 #533 #547 | ترحيل #547 يغيّر فهرسًا فريدًا: لم يُجرَّب بحجم واقعي ولا نافذة هادئة |
| 4 | مركز المصادر: اختيار نموذج، حدث غير معيّن، توقيع، سحب استدراكي، صحة المزامنة | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | #526 #540 #548 #554 | لا حساب إعلاني حقيقي؛ لينكدن Lead Sync وX بلا موافقة |
| 4 | إصلاح إسناد سناب القديم بمعاينة، المجهول يبقى مجهولًا | MERGED، IMPLEMENTED_NOT_VERIFIED | #534 #558؛ AttributionGapsTest؛ `leadflow:backfill-attribution` (تجربة افتراضية بلا كتابة) | لم يُشغَّل على الإنتاج؛ عدد المطابق والمتعذر والمكرر غير مسجّل |
| 4 | الإنفاق بعملتين لا يُجمع، الصفر المُبلَّغ ليس غياب | MERGED، IMPLEMENTED_NOT_VERIFIED | #558 CampaignMetricsSpendRulesTest | لا تحقق حي |
| 5 | روابط تتبع: محرك قياس، وجهات مصرّح بها، سجل تعديل، QR/اختبار آمن | MERGED، IMPLEMENTED_NOT_VERIFIED | #532 TrackingEngineTest، TrackingLinksMeasurementTest | لا فتح حي؛ لا مطابقة محادثة بإسناد حقيقي |
| 5 | مقاييس واتساب منفصلة: 10 نقرات ليست 10 رسائل، غير المتاح «—» | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_PROVIDER_APPROVAL | #541 #546 TrackingWhatsappMetricsTest (محاكاة اختبار موسومة) | لا رسائل واردة حقيقية |
| 6 | صفحات هبوط ونماذج: إصدارات، استعادة، `/p/`، رحلة الجلسة | MERGED، IMPLEMENTED_NOT_VERIFIED | #537 #550 | لا نشر ولا فتح من جوال حقيقي |
| 6 | نموذج خارجي بمفاتيح وorigins وwebhook موقّع | MERGED، IMPLEMENTED_NOT_VERIFIED | #555 ExternalFormKeysTest | لا موقع خارجي حقيقي |
| 6 | نطاق مخصص | MERGED (إثبات DNS TXT فقط)، BLOCKED_EXTERNAL | #560 LandingDomainTest | التوجيه وTLS غير موجودين؛ لا يُعلَن جاهزًا بمجرد TXT |
| 7 | محرك أتمتة بمعاينة واعتماد، تسلسل متابعة بقواعد توقف وتصعيد | MERGED، IMPLEMENTED_NOT_VERIFIED | #531 #542 #565 | لا إرسال خارجي؛ لا تشغيل على إنتاج |
| 7 | قواعد تأهيل لكل مشروع، «غير مقيّم» الافتراضي، تجاوز بشري | MERGED، IMPLEMENTED_NOT_VERIFIED | #553 #557 | قواعد المالك لم تُعدّ |
| 7 | توزيع بعضوية وسعة وساعات، طابور غير معيّن، «يومي»، بطاقة العميل، تغطية المحاولات (30% تغطية، لا 100%) | MERGED، IMPLEMENTED_NOT_VERIFIED | #523 #535 #545 #549؛ ContactCoverageTest، MyDayQueueTest | لا تحقق حي |
| 8 | مهتم للعقار: قالب، فرصة، تعارض الزيارات، حجز بمهلة، إيراد عند التأكيد، تقويم، تقرير | MERGED، IMPLEMENTED_NOT_VERIFIED | #524 #539 #552 #556 #569؛ RealEstateClosingTest | لا تحقق حي؛ تذكير داخلي قبل انتهاء الحجز وشبكة الشهر على 320px بلا اختبار مسمّى |
| 9 | إسناد verified/inferred/unattributed، تغطية الإسناد | MERGED، IMPLEMENTED_NOT_VERIFIED | #533 LeadAttributionTest | لا تحقق حي |
| 9 | سجل تغذية النتائج للمنصات مغلق افتراضيًا، توصيات تحسين بلا تغيير إنفاق | MERGED، IMPLEMENTED_NOT_VERIFIED، AWAITING_PROVIDER_APPROVAL | #529 #530 | أسماء أحداث تيك توك وسناب `UNVERIFIED` في `OutcomeCapabilities`؛ لا إرسال |
| 10 | مقاييس القرار بمصدر حساب واحد، تقرير عام بتبويبات، صحة بيانات | MERGED، IMPLEMENTED_NOT_VERIFIED | #525 #536 #538 | لا تحقق حي |
| 11 | التصميم والتنقل والجوال لكل الشاشات (مسار L) | غير منجز على GitHub | لا PR ولا فرع | انظر §6 |
| 11 | عزل وأداء: فهارس، N+1، عزل المستأجر | MERGED، IMPLEMENTED_NOT_VERIFIED | #544 LeadToRevenueIsolationTest، HotPathIndexGuardTest؛ ListQueryCountTest في #529 #538 | الفهارس لم تُطبَّق على الإنتاج |
| 13 | قبول end-to-end حي | غير منجز | LandingToRevenueAcceptanceTest (#562) محلي فقط | كل سيناريوهات §13 على الإنتاج: لم تُنفَّذ |
| 14 | سجل تقدم دائم | هذا الملف | #561 ثم هذا التحديث | - |

### 4.2 الإغلاق والنشر (المواصفة 2)

| § | المتطلب | الحالة | الدليل | ما لم يثبت |
|---|---|---|---|---|
| 3.1-3.2 | رأس إصدار ثابت وCI لكل job على رأسه | غير منجز (CI قيد التشغيل) | #564 مفتوح عند `112b1c32`؛ Backend وE2E قيد التشغيل | لم يُدمج؛ لا CI_PASSED للإصدار |
| 3.3-3.4 | علاج أسباب Pint/typecheck/i18n والاستيراد والتكرار | MERGED | #568 #570 #571 (مفتاح i18n مكرر واستيراد `apiPost` وتنسيق Pint) | يبقى الحكم لـCI على الرأس النهائي |
| 3.6-3.7 | نشر فعلي حتى النهاية؛ staging غير مهيأ يُسمّى | NOT DEPLOYED؛ staging `STAGING_NOT_CONFIGURED` | آخر نشر `fba3571d` | لا نشر لـ#521-#571 |
| 3.8 | نسخة احتياطية وتجربة ترحيل #547 بحجم واقعي | غير منجز | - | لا اختبار بحجم واقعي معزول |
| 3.9-3.10 | فتح mohtam.pro حيًا بحساب اختبار وتسجيل SHA/run/smoke | غير منجز | - | لم يُفتح الإنتاج من جلسة الوكلاء |
| 5 | مصفوفة A-K (اختبارات إغلاق) | MERGED، IMPLEMENTED_NOT_VERIFIED | §3 أعلاه | لا واحد منها على الإنتاج |
| 5 | توحيد تعريف SLA والمتأخر بين لوحة الفريق و«يومي» | غير مثبت | #535 #545 #549 يلمسون `SweepSlaBreaches`؛ لا اختبار مسمّى للتوحيد | يلزم اختبار يثبت أن العدد واحد للنطاق نفسه |
| 5 | قالب مختلف لكل خطوة تسلسل بمعاينة وقواعد توقف | IMPLEMENTED_NOT_VERIFIED | #565 (`message` في contact_sequences) | المعاينة لكل خطوة لم تُثبت |
| 5 | تذكير داخلي بقرب انتهاء الحجز + تمديد/إفراج | جزئي | #569 يثبت الحجز بمهلة والتمديد | التذكير الداخلي بلا اختبار مسمّى |
| 5 | تقويم الشهر على 320/390 بلا overflow | غير مثبت | VisitsCalendar.test.tsx لا يفحص العرض | يلزم فحص Playwright (CI فقط) |
| 5 | AI بلا ادعاء سقف مالي، ولا حذف ربط عامل | IMPLEMENTED_NOT_VERIFIED | #559 #566 | الحد عدد مكالمات؛ لا سقف تكلفة |
| 5 | إكمال حالتي البريد وواتساب دون فقد أو ازدواج | IMPLEMENTED_NOT_VERIFIED، AWAITING_CREDENTIALS | #567 | بريد المنصة يفشل في المصادقة؛ `MAIL_PASSWORD` عند المالك |
| 5 | إصلاح إسناد سناب بمعاينة وإحصاء المطابق والمتعذر والمكرر | IMPLEMENTED_NOT_VERIFIED | #534 #558 والـrunbook | لم يُشغَّل؛ لا أرقام أثر |
| 6 | مسح كل الشاشات: Chromium وWebKit، 320 إلى 1440، RTL/LTR، فاتح/داكن | غير منجز | - | لا مسح حيّ ولا PR |
| 7 | مصفوفة القبول الحي (12 سيناريو) | غير منجز | - | تتطلب إنتاجًا منشورًا وحساب اختبار |
| 9 | هذا السجل يشمل كل المتطلبات بما فيها I وL وWSLA | هذا الملف | - | - |

## 5. WSLA (المواصفة 3) وتحويله إلى منتج

الحالة العامة: `IMPLEMENTED_NOT_VERIFIED`، `AWAITING_CREDENTIALS`، `AWAITING_PROVIDER_APPROVAL`. مصدر كل صف هو كود develop `112b1c32` و`docs/WSLA.md`.

| المتطلب (أمر النهاية §4) | في develop | ما لم يثبت |
|---|---|---|
| 4.1 adapter: نص وقالب ومستند، جلب القوالب، `message-status` | موجود (`WslaWhatsappProvider`، `PollWslaMessageStatus`) من #298، مُختبر على `Http::fake` | لم يُجرَّب مع WSLA الحقيقي |
| 4.1 سجل قدرات Meta/WSLA/Mock، Mock محصور بالاختبار | موجود (`WhatsappProviderRegistry`)، وأعلام القدرة في #567؛ خارج local/testing تُعرض `awaiting_credentials` لا sandbox | العقد الرسمي للنسخة المستخدمة لم يُفحص |
| 4.2 رمز لكل مساحة، لا سر مشترك، حالات القناة الستة | سجل المزودين وشريط الحالة في #567 | الحالات «اتصال مختبر/استقبال مختبر» تتطلب اختبارًا حيًا |
| 4.3 `validate-template` و`check-window` وإرسال صور/فيديو/صوت و`upload-media` و`media-limits` | **غير موجودة في الكود** (لا أثر لها في `backend/app`) | تحتاج توثيق WSLA أو اختبار؛ يُمنع الرد الحر عند تعذر إثبات النافذة |
| 4.3 حدث + outbox بمعرّف ثابت، بلا إرسال inline، فصل الرفض عن المجهول | جزئي: إرسال بالطابور، والمتابعة بـ`PollWslaMessageStatus` | مصالحة حالة المهلة المجهولة وعدم إعادة الإرسال: لم تُثبت باختبار مسمّى هنا |
| 4.4 الاستقبال: parser حقيقي لـincoming/status/echo/unknown | **غير موجود.** `WslaWebhookController` يلتقط الـpayload فقط (`TYPE_WSLA_CAPTURE`، outcome `captured`) ولا يحوّله إلى رسالة | ممنوع اختراع JSON؛ يحتاج عيّنات مصادَق عليها من الدعم أو اختبارًا حيًا. `AWAITING_PROVIDER_APPROVAL` |
| 4.4 ربط الحدث بالمؤسسة والمشروع، dedupe بمعرّف المزود، ReplyReceived مرة واحدة، إيقاف التسلسل | الأساس في #541 (دفتر واتساب الوارد) و#567 (الخط الزمني والإشعار) | لم يُربط بحدث WSLA حقيقي |
| 4.5 قياس حملات واتساب: النقر ليس رسالة، غير المتاح «—» | #541 #546 | لا رسائل حقيقية |

الجولة الثالثة (WSLA-out، WSLA-in، journey، attribution، QA) لها بادئات ترحيل محجوزة `2026_12_26_10` إلى `14`، **ولا ترحيل ولا PR ولا فرع** بها على GitHub وقت القراءة.

## 6. مسار L: التصميم والجوال

لا PR ولا فرع مرفوع باسم المسار في #521-#571. الموجود قبل هذه الدفعة (مسح الجوال في `mobile.spec.ts`، مكونات اللوحات) لم يُعد فحصه هنا. الحالة: **غير منجز**. المطلوب كما في أمر النهاية §6: مسح كل مسارات المالك والمساحة والمشروع بـPlaywright (Chromium وWebKit، 320/360/390/430/768/1366/1440، عربي وإنجليزي، فاتح وداكن)، وربطه باختبار وظيفي. لا يُسجَّل أي بند منه منجزًا قبل أن يظهر PR وCI.

## 7. الإصدار والنشر

| البند | الحالة |
|---|---|
| #564 (develop إلى main) | مفتوح، رأسه `112b1c32`، `mergeable_state: unstable` وقت القراءة، CI عليه قيد التشغيل |
| الإنتاج المخدوم | `fba3571d` (#519)، نشر ناجح بتشغيل 51554351831، لا تحقق بالعين |
| staging | **`STAGING_NOT_CONFIGURED`**: **skipped ليس نشرًا.** تشغيل 51659091213 عدّ `Staging configured?` ناجحًا و`Deploy to staging VPS` تخطّاه |
| قاعدة قطار الإصدار | لا PR إصدار إلى main أثناء نشر قائم؛ لا دفع مباشر إلى main (docs/GITHUB_FLOW.md) |

بعد دمج الإصدار يكتب من يتابعه هنا: SHA المخدوم، رقم تشغيل النشر، SMOKE وFIRST_CLIENT_SMOKE وRESTORE CHECK، وأي ترحيل. قبل ذلك تبقى الحالات `MERGED` فقط.

## 8. قائمة المالك الوحيدة (لا يملكها الوكلاء)

كل بند: ما يلزم، وما هو جاهز داخليًا. لا قيمة سرية تُكتب هنا ولا في الدردشة.

| # | البند | الحالة | الجاهز داخليًا |
|---|---|---|---|
| 1 | تدوير `MAIL_PASSWORD` في Hostinger وفي `.env.production` (السطر 131) | AWAITING_CREDENTIALS | بريد المنصة ما زال يفشل في المصادقة؛ الإشعارات الداخلية تعمل بدونه |
| 2 | تسجيل تطبيقات منصات الإعلان وإدخال المعرّف والسر في لوحة الأدمن | AWAITING_CREDENTIALS | #527 #543 #566: التدفق كله بلا بيانات منصة |
| 3 | موافقة لينكدن Lead Sync (نطاق `r_marketing_leadgen_automation` يُطلب فقط بعدها) | AWAITING_PROVIDER_APPROVAL | #548 وكود `AdOAuth` |
| 4 | اعتماد X Ads API الرسمي | AWAITING_PROVIDER_APPROVAL | X في لوحة الأدمن (#566)؛ القدرة لم تُثبت |
| 5 | تطبيقات Google وMicrosoft OAuth للبريد والتقويم | AWAITING_CREDENTIALS | تقويم الزيارات #556؛ البريد من عمل سابق |
| 6 | تشغيل `mohtam:demo-access` على الخادم | أمر خادم عند المالك | الأمر موجود |
| 7 | أسعار الباقات في لوحة المنصة | قرار المالك | `/api/v1/public/plans` |
| 8 | مزود واتساب (WSLA أو Meta) + اعتماد قوالب ميتا + عيّنات webhook من دعم WSLA | AWAITING_CREDENTIALS، AWAITING_PROVIDER_APPROVAL | adapter، دفتر وارد، سجل مزودين؛ parser الوارد غير موجود قبل العيّنات |
| 9 | قرار الذكاء وحصة كل باقة | قرار المالك | #559 #566 مغلق افتراضيًا |
| 10 | أوامر باكفيل سناب: التجربة الافتراضية `leadflow:backfill-attribution --platform=snapchat` ثم التصحيح من مركز التصحيح، حسب `docs/ATTRIBUTION_GAPS_RUNBOOK.md` | قرار وتشغيل المالك | #534 #558 |
| 11 | إعداد قواعد التأهيل لكل مشروع | قرار المالك | #553 |
| 12 | نافذة هادئة لترحيل #547 (فهرس فريد على `leads`) ونسخة احتياطية قبله | قرار المالك | الترحيل مدموج في develop؛ لا يعمل على الإنتاج قبل الإصدار |
| 13 | أسماء أحداث تيك توك وسناب للتغذية الراجعة (تأكيد من وثائق المنصتين) | AWAITING_PROVIDER_APPROVAL | #529 مغلق افتراضيًا؛ `UNVERIFIED` في `OutcomeCapabilities` |
| 14 | النطاق المخصص: توجيه DNS وTLS | BLOCKED_EXTERNAL | إثبات ملكية TXT فقط (#560) |
| 15 | staging: تهيئة `STAGING_DOMAIN` والمتغيرات | BLOCKED_EXTERNAL، `STAGING_NOT_CONFIGURED` | skipped ليس نشرًا |
| 16 | تفعيل سياسة CSP للسكربت: تغيير `report` إلى `enforce` في `docker/nginx/spa.conf` بعد مراقبة الانتهاكات | قرار المالك | الوضع الحالي report-only (docs/POST_LAUNCH_SECURITY.md) |
| 17 | نقل جلسة الدخول إلى كوكيز HttpOnly | قرار المالك، عمل منفصل | غير منجز؛ التوكن في `localStorage` (docs/POST_LAUNCH_SECURITY.md) |
| 18 | حذف الفرع الخاطئ `feat/l2r-f-distribution-2` من GitHub | المالك فقط (لا يحذفه وكيل) | الفرع موجود على الأصل ولا PR له |
| 19 | وجهة نسخ احتياطي خارج الخادم | قرار المالك | docs/OWNER_ACTIONS.md |

## 9. ما لم يتحقق

- لا نشر ولا تحقق حي لأي من #521-#571؛ الإنتاج على `fba3571d`.
- لا Playwright محليًا؛ الحكم CI على PHP 8.4 ورأس develop الذي لم يكتمل بعد.
- لا اتصال حقيقي بمنصة إعلانية أو مزود واتساب أو بريد.
- لا فحص بحجم بيانات واقعي لترحيل #547 ولا للفهارس.
- المسارات: L وWSLA (الإرسال المتقدم والاستقبال) وJourney وAttribution وQA لم تبدأ على GitHub.

## M3 integrations delivery matrix (radical2, 2026-12-25)

| Route | Rebuilt | Proof | Status |
| --- | --- | --- | --- |
| `/integrations` | command header, channel cards, connect wizard, failures/sync-log drawers, attribution board | `Integrations.test.tsx`, `ChannelBoard.test.tsx`, `integrationCommand.test.ts`, `IntegrationHubTest` | IMPLEMENTED_NOT_VERIFIED |
| `/data-quality` | summary strip, check cards, integration state cards | `DataQuality.test.tsx` | IMPLEMENTED_NOT_VERIFIED |

### L: التصميم والتنقل والجوال

| المسار | البند | PR | SHA | الحالة | الدليل | الفجوة |
|---|---|---|---|---|---|---|
| L | مسح الشاشات 320/390/768 (موظف + عام + المنصة) ومنع القوائم الأصلية | PR هذا الفرع | انظر الـPR | IMPLEMENTED_NOT_VERIFIED | `mobile-sweep.spec.ts` محليًا على Chromium (Pixel 7): 96 + 32 نجحت، Vitest 876 نجح، lint/typecheck/build نظيفة | لا WebKit ولا تحقق حي؛ `integrations` ما زالت تحت «الإدارة» لا «مصادر التسويق»؛ نصوص التسويق/القانون فيها «ماذا/لماذا» خارج فحص المعجم |


### M7: الروابط والنماذج وصفحات الهبوط (radical-links-forms)

| المسار | البند | PR | SHA | الحالة | الدليل | الفجوة |
|---|---|---|---|---|---|---|
| M7 | مركز الروابط: لوحة واحدة (قمع من النقرة للنتيجة + مقارنة بالفترة السابقة + حلقة مرتبة + بطاقة حالة لكل رابط + «غير معروف» منفصل + إنشاء سريع + إيقاف بتأكيد مرتين) و`GET /tracking/centre` | انظر الـPR | انظر الـPR | IMPLEMENTED_NOT_VERIFIED | `LinkCentreTest` (عزل المستأجر + المقارنة + المجهول)، `LinksBoard.test.tsx`، `linkCentre.test.ts` | لقطات قبل/بعد لم تُلتقط محليًا؛ درج المصدر بخط زمني لكل مصدر لم يُبنَ |
| M7 | لوحة الصفحات: بطاقات حالة (منشورة/تعديلات/مسودة) مع صورة هاتف مرسومة من تصميمها، وشريط جاهزية النشر في المحرر | انظر الـPR | انظر الـPR | IMPLEMENTED_NOT_VERIFIED | `formReadiness.test.ts`، `FormsPanel.test.tsx` | اختبار إكمال فعلي بتسليم تجريبي، ومعاينة الصفحة العامة، لم تُنفذ |
