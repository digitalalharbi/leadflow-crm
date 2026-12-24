# سجل تقدم Lead-to-Revenue

سجل دائم لاستئناف المهمة مباشرة (المواصفة §14.7). لا أسرار ولا بيانات حساسة فيه.
**المرجع النهائي هو Git و CI**: عند التعارض مع هذا الملف، Git هو الصحيح.

**الحالة العامة:** كل البنود `IMPLEMENTED_NOT_VERIFIED`. لا نشر ولا تحقق حي لهذه الدفعة. ما يخص المنصات يحمل أيضًا
`AWAITING_CREDENTIALS` أو `AWAITING_PROVIDER_APPROVAL`. لا شيء هنا `LIVE_VERIFIED`.

الدليل في كل صف مقروء عبر REST من فحوص الرأس المذكور (أول 8 أحرف من SHA) وقت الكتابة، 2026-12-24. حالة فحص قد تتغير بعد ذلك؛ أعد القراءة بـ`gh api repos/digitalalharbi/leadflow-crm/commits/<sha>/check-runs`. E2E «تخطّاه التصميم» لأن الـPR الفرعي إلى develop لا يشغّله (docs/GITHUB_FLOW.md). MERGED تعني مدموجًا في develop فقط، لا منشورًا. #521 مدموج أيضًا (خارج الجداول). لم تُذكر أسماء اختبارات.

## A: لوحة الأدمن والمساحات

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| A | لوحة الأدمن: حالات المنصات وسجل التدوير | #527 | `b1bf3aec` | IMPLEMENTED_NOT_VERIFIED, AWAITING_CREDENTIALS | Backend: أُلغي، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لم تُسجَّل تطبيقات المنصات ولم تُدخل معرّفاتها؛ لم تجرَّب مع منصة حقيقية |
| A | المساحات بالموافقة فقط | #543 | `c3de6502` | IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لم يُنظر إليه على الإنتاج |
| A | نقل الاتصالات اليدوية (ترحيل `2026_12_25_100000`) | #551 | `8952c48c` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | الترحيل لم يُشغَّل على الإنتاج |
| A | حصة الذكاء (ترحيل `110000`) | #559 | `bc8b2026` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: قيد التشغيل، E2E: تخطّاه التصميم (PR فرعي) | قرار الذكاء والحصة عند المالك؛ الترحيل لم يُشغَّل على الإنتاج |

## B: نموذج البيانات

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| B | مفردات `LifecycleEvent` | #522 | `2186c2d2` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | غير منشور ولا متحقق منه حيًا |
| B | سجل الاستقبال `intake_events` | #528 | `5ff7eeb9` | IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| B | الإسناد كتاريخ `lead_attributions` | #533 | `b7e96fe0` | IMPLEMENTED_NOT_VERIFIED | لا فحوصات مسجلة على هذا الرأس وقت القراءة | لا تحقق حي |
| B | جهة الاتصال والفرصة | #547 | `7bb18537` | IMPLEMENTED_NOT_VERIFIED | لا فحوصات مسجلة على هذا الرأس وقت القراءة | الترحيل يغيّر فهرسًا فريدًا على `leads`؛ يحتاج وقتًا هادئًا |

## C: المنصات والمزامنة والإسناد

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| C | ربط النماذج | #526 | `2ecc6e89` | IMPLEMENTED_NOT_VERIFIED, AWAITING_CREDENTIALS | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا اتصال حقيقي بمنصة |
| C | فجوات الإسناد | #534 | `53b56eb3` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لم يُشغَّل attribution-gaps لسناب على الإنتاج |
| C | حقيقة المزامنة | #540 | `a80bf7e4` | IMPLEMENTED_NOT_VERIFIED, AWAITING_CREDENTIALS | Backend: أُلغي، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا مزامنة حقيقية |
| C | رفض التوقيع ميتا/لينكدن | #548 | `d3d31360` | IMPLEMENTED_NOT_VERIFIED, AWAITING_PROVIDER_APPROVAL | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | موافقة لينكدن عند المالك |
| C | سحب استدراكي بنقاط توقف | #554 | `28c43bed` | IMPLEMENTED_NOT_VERIFIED, AWAITING_CREDENTIALS | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لم يُجرَّب مع حساب إعلاني حقيقي |
| C | قواعد الإنفاق والعملات + `docs/ATTRIBUTION_GAPS_RUNBOOK.md` | #558 | `51f55fd1` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: قيد التشغيل، E2E: تخطّاه التصميم (PR فرعي) | لم يُطبَّق الدليل على الإنتاج |

## D: روابط التتبع وواتساب

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| D | محرك قياس روابط التتبع | #532 | `1642e061` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| D | دفتر واتساب الوارد | #541 | `2442ead9` | IMPLEMENTED_NOT_VERIFIED, AWAITING_PROVIDER_APPROVAL | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | الربط الحي ينتظر مزوّد واتساب وقوالب ميتا |
| D | لوحة واتساب | #546 | `78daa369` | IMPLEMENTED_NOT_VERIFIED, AWAITING_PROVIDER_APPROVAL | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا مزوّد حي |

## E: النماذج وصفحات الهبوط

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| E | رحلة النموذج | #537 | `37f1a1fa` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| E | الإصدارات والقوالب و`/p/` | #550 | `382739ae` | IMPLEMENTED_NOT_VERIFIED | لا فحوصات مسجلة على هذا الرأس وقت القراءة | لا تحقق حي |
| E | نموذج خارجي بمفاتيح | لا PR | - | غير منجز | لا يوجد | لم يبدأ |
| E | نطاق مخصص (DNS) | لا PR | - | BLOCKED_EXTERNAL | لا يوجد | ينتظر إعداد DNS من المالك |
| E | قبول شامل | لا PR | - | غير منجز | لا يوجد | لم يبدأ |

## F: التوزيع والمتابعة

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| F | ساعة المحاولات وتغطية التواصل | #523 | `9de662bc` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | غير منشور ولا متحقق منه حيًا |
| F | التوزيع والسعة والتصعيد | #535 | `ad4da487` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| F | «يومي» المركزي | #545 | `fc853606` | IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| F | بطاقة العميل | #549 | `0c745575` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |

## G: الأتمتة والتأهيل

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| G | المحرك والمعاينة والموافقة | #531 | `84884555` | IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| G | تسلسل المتابعة | #542 | `bd5191d8` | IMPLEMENTED_NOT_VERIFIED | لا فحوصات مسجلة على هذا الرأس وقت القراءة | لا تحقق حي |
| G | قواعد التأهيل لكل مشروع وحالة «ما رد» | #553 | `7994ddbb` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | قواعد التأهيل لم تُعدّ بعد عند المالك |
| G | السيناريو | #557 | `dee9a29c` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: قيد التشغيل، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |

## H: مهتم للعقار

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| H | قالب العقار والتعارض والحجز | #524 | `aab31aaa` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| H | صفحة الفرصة | #539 | `d0a3aee4` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| H | تقرير العقار | #552 | `176b4017` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| H | حزمة الأتمتة وتقويم الزيارات | #556 | `0ec5258a` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي؛ تقويمات Google/Microsoft تنتظر تطبيقات المالك |

## I: مركز التواصل والإشعارات

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| I | خط زمني موحد (واتساب + بريد + ملاحظات)، سجل مزودي واتساب بأعلام القدرة وحالة `AWAITING_CREDENTIALS`، شريط حالة القنوات، فئتا إشعار `customer_reply` و`approval_needed` برابط للمحادثة نفسها، صف جاهزية `communications` | #567 | `22c4ce24` | IMPLEMENTED_NOT_VERIFIED, AWAITING_CREDENTIALS | محلي: CommunicationCentreTest 17/17 وVitest؛ CI لم يُقرأ | لا تحقق حي؛ لا إرسال حقيقي؛ تنبيه الردّ من webhook الوارد لم يُجرَّب end-to-end محليًا؛ ساعات الهدوء لضغطة المندوب تحذير لا منع |

## J: القرار والتقارير

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| J | مقاييس القرار | #525 | `8a316d94` | IMPLEMENTED_NOT_VERIFIED | Backend: قيد التشغيل، Frontend: قيد التشغيل، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| J | التقرير العام | #536 | `f0cfcb7c` | MERGED، IMPLEMENTED_NOT_VERIFIED | لا فحوصات مسجلة على هذا الرأس وقت القراءة | لا تحقق حي |

## K: التغذية الراجعة وصحة البيانات

| المسار | البند | PR | SHA | الحالة | الدليل (CI على هذا الرأس) | الفجوة |
|---|---|---|---|---|---|---|
| K | سجل التغذية الراجعة | #529 | `bb16aaef` | IMPLEMENTED_NOT_VERIFIED, AWAITING_PROVIDER_APPROVAL | لا فحوصات مسجلة على هذا الرأس وقت القراءة | تيك توك وسناب محجوبان؛ لا إرسال حقيقي |
| K | توصيات التحسين | #530 | `189bd7e2` | IMPLEMENTED_NOT_VERIFIED | Backend: أُلغي، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| K | صحة البيانات | #538 | `4a73022b` | MERGED، IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي |
| K | مسح العزل وفهارس | #544 | `abcd5a8e` | IMPLEMENTED_NOT_VERIFIED | Backend: نجح، Frontend: نجح، E2E: تخطّاه التصميم (PR فرعي) | لا تحقق حي؛ الفهارس لم تُطبَّق على الإنتاج |

## قيد المالك

1. `MAIL_PASSWORD`: تدويره في Hostinger وفي `.env.production`.
2. تسجيل تطبيقات المنصات وإدخال المعرّفات في لوحة الأدمن (بدون نشر أسرار).
3. موافقة لينكدن.
4. تطبيقات Google/Microsoft للبريد.
5. مزوّد واتساب وقوالب ميتا.
6. قرار الذكاء والحصة.
7. تشغيل attribution-gaps لسناب على الإنتاج (حسب `docs/ATTRIBUTION_GAPS_RUNBOOK.md`).
8. إعداد قواعد التأهيل.
9. حذف الفرع `feat/l2r-f-distribution-2` (لا يحذفه أي وكيل).
10. وقت هادئ لترحيل #547 (فهرس `leads`).

## لم يتحقق

- لا تحقق حي على الإنتاج، ولا نشر لهذه الدفعة.
- لا Playwright محليًا.
- الحَكَم هو CI على PHP 8.4.
- لا اتصال حقيقي بأي منصة إعلانية أو مزوّد واتساب أو بريد.
