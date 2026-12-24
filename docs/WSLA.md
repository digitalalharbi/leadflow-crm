# تكامل WSLA — واتساب الرسمي

**الحالة: `IMPLEMENTED_NOT_VERIFIED`.** الكود مبني ومختبر على طلبات WSLA الوهمية (`Http::fake`)، ولم يُجرَّب مع WSLA الحقيقي. لا يُكتب `VERIFIED` أو `LIVE_VERIFIED` قبل نتيجة الاختبار الحي أدناه.

المرجع الفني الأصلي للمالك: «تكامل WSLA مع مهتم — المرجع الفني» (3 ديسمبر 2026). هذا الملف يصف ما بُني منه فعلاً.

## ما الذي يحدث

كل مساحة عمل تختار طريق واتساب واحداً: تطبيق Meta الخاص بها، أو WSLA. الباقي لا يتغير: قواعد الأتمتة والقوالب والمتابعات والرسائل اليدوية تمرّ من نفس الباب (`WhatsappSender`)، ويختار `WhatsappManager` المزوّد من إعداد المساحة.

```
ليد جديد ← قاعدة الأتمتة (ترحيب) ← WhatsappSender ← WslaWhatsappProvider
        ← POST /api/oficial/send/template  (200 + messageId = سلّمته WSLA لـ Meta، لا يعني وصلت)
        ← PollWslaMessageStatus: GET /api/oficial/message-status
          بعد 10 ث، دقيقة، 5 د، 30 د، 6 س ← delivered / read / failed + failureReason
```

## ما بُني (مؤكد من توثيق WSLA)

| | |
|---|---|
| إرسال قالب | `send/template` برقم `9665XXXXXXXX` بلا `+`، المتغيرات بالترتيب في `components[body]` |
| إرسال نص | `send/text`، داخل نافذة 24 ساعة فقط، ويُرفض محلياً قبل الاتصال بـ WSLA إن كانت مغلقة |
| إرسال ملف | `send/document` بملف multipart (حقل `media`). اسم حقل العنوان التوضيحي غير موثق، يُرسل `caption` ويُختبر حياً |
| حالة التسليم | `message-status?wamid=` ← `hasStatus` و`deliveryStatus` و`errorCode` و`failureReason`. `hasStatus=false` يعني نسأل لاحقاً، لا فشل |
| فشل التسليم | يُحفظ سبب Meta على الرسالة ويظهر للفريق، وتتولاه `Recovery` (القناة الأخرى ثم موظف) |
| اختبار الاتصال | `GET templates`: لا يراسل أحداً، ويعدّ القوالب المعتمدة |
| 401 / 403 | بلا إعادة محاولة، وحالة التكامل تصبح `error` مع سبب ظاهر في صفحة التكاملات |
| 5xx أو انقطاع | إعادة محاولة (دقيقة ثم 5)، كبقية واتساب |

## الأمان والعزل

- التوكن في `integrations.credentials` مشفّر، لكل مساحة توكنها. لا يخرج من الـ API، ولا يظهر إلا آخر 4 أحرف.
- كل الاستدعاءات من السيرفر فقط.
- رابط الردود: `/api/v1/integrations/wsla/webhook/{integration-uuid}/{secret}`. السر 48 حرفاً عشوائياً، يُقارن بثبات زمني، ويُستبدل من الواجهة («رابط جديد») فيموت القديم فوراً. مفتاح مساحة لا يفتح عنوان مساحة أخرى، ومجهول أو خاطئ يُجاب بنفس الـ 404.
- الحد من الطلبات لكل مساحة (uuid) لا لكل رقم، فلا تُجوِّع مساحةٌ غيرَها.
- **اختبارات العزل** (`WslaWhatsappTest`): سر مساحة على عنوان مساحة أخرى يُرفض ولا يُخزَّن شيء؛ مساحة لا تقرأ التقاطات غيرها؛ توكن مساحة أخرى لا يُستعمل أبداً (`WslaAutomationChainTest`). عُطِّل فحص السر عمداً فسقطت 3 اختبارات، أي أنها تكشف الخلل.

## استقبال الردود — الآلة جاهزة، المحلل غير مكتوب عمداً

الحالة: `IMPLEMENTED_NOT_VERIFIED` وتنتظر `AWAITING_PROVIDER_APPROVAL`. لا شيء هنا جُرّب مع WSLA حقيقية.

شكل الـ JSON الذي يرسله WSLA **غير موثق**، فلا نخمّنه. ما بُني هو كل ما حوله، فإذا وصلت عينة موثّقة يُكتب ملف محلل واحد فقط.

**الالتقاط (آمن)**
- العينة المخزنة هيكلها فقط: أسماء المفاتيح والأنواع والأطوال. لا أرقام ولا نصوص ولا توكنات ولا عناوين. أسماء الترويسات فقط بلا قيمها.
- تُحذف تلقائياً بعد `retention.wsla_capture_hours` (48 ساعة)، والحد الأعلى `wsla_capture_max` لكل ربط. أمر `wsla:purge-captures` كل ساعة.
- تظهر لمالك المنصة فقط: لوحة المنصة، قسم الطوابير، «عينات WSLA». المساحة لا تقرأ حتى عيناتها.
- تدوير السر يُبطل الرابط القديم ويحذف عينات ذلك الربط.
- الرد بلا كاش ولا فهرسة. سجل nginx يكتب `[redacted]` مكان السر ولا يكتب Referer. تبقى مخاطرة باقية: سجل أخطاء nginx قد يحمل سطر الطلب، وعلاجها التدوير. Sentry يُنظَّف قبل الإرسال (`SecretAddressScrubber`) ولم يُتحقق منه بـ DSN حقيقي.

**المحلل والمسار**
- واجهة `WslaEventParser` تُرجع أحداثاً موحّدة: `incoming_message`، `status_event`، `outgoing_echo`، `unknown`. السجل `WslaParserRegistry::PARSERS` فارغ اليوم، وغير المفهوم يُحجَر ولا يُخمَّن.
- `WslaPipeline` يعمل على الحدث الموحّد فقط: عدم التكرار بمعرّف رسالة المزود داخل الربط، الحالات خارج الترتيب بلا تراجع، رد واحد يطلق `LeadReplied` مرة واحدة، تنبيه الموظف بفئاته الحالية، إيقاف تسلسل المتابعة عند الرد أو الإيقاف، والمطابقة بالربط والرقم.
- إن طابق الرقم عدة فرص في مشاريع مختلفة بلا دليل (رد على رسالتنا أو رابط حملة) تذهب الرسالة إلى «تحتاج توزيع» في الوارد، ولا تُختار أول فرصة. المدير يختار الفرصة بنفسه.
- الحالات والصدى ورسائل الاختبار لا تُحسب رداً أبداً. رقم مجهول لا يصنع عميلاً.

**عقد الفحص بعينة حقيقية**
ضع في `backend/tests/Fixtures/wsla/` ملف JSON لكل نوع حدث بالشكل:
`meta` (`authenticated_source: true`، `provided_by`، `captured_at`، `scrubbed: true`)، `payload` (العينة بعد إخفاء كل رقم وبريد ونص)، `expect` (قائمة الأحداث الموحّدة المتوقعة). اختبار `WslaParserContractTest` يتخطى نفسه معلَّماً حتى يوجد ملف، ثم يرفض أي عينة فيها تسريب أو بلا محلل.

**ما نطلبه من دعم WSLA**
1. شكل JSON الكامل لكل نوع: رسالة واردة، حالة تسليم/قراءة، صدى رسالة صادرة، وحدث المحادثة.
2. كيف نتحقق أن الطلب منهم: توقيع أو ترويسة أو سر، وبأي خوارزمية.
3. سياسة إعادة المحاولة والمهلة، وهل يتكرر التسليم.
4. هل تصلنا الحالات والصدى، وهل تصل كل الرسائل أم أحداث المحادثة فقط.
5. صيغة معرّف الرسالة، وأي معرّف يربط الرد برسالتنا الأصلية.
6. علامة تميّز رسائل الاختبار.
7. كيف تُوجَّه المحادثة لقسم أو موظف، وهل ترجع بيانات الإحالة (رابط الحملة).
8. عينة مصدّقة لكل نوع، بعد إخفاء البيانات الشخصية.


## الإعداد (مرة واحدة لكل مساحة)

1. في WSLA: الاتصالات ← اتصال جديد ← **WhatsApp API** ← ربط رقم رسمي. اعتماد قالب ترحيب عربي من Meta فيه متغير واحد لاسم العميل.
2. في مهتم: الإعدادات ← التكاملات ← واتساب ← **عبر WSLA**. الصق توكن الاتصال (WSLA ← الاتصالات ← تعديل الاتصال) واحفظ، ثم «اختبار» لترى عدد القوالب المعتمدة.
3. في «قوالب الرسائل»: اربط رسالة الترحيب باسم قالب Meta ولغته ومتغيّراتها (`meta_template_name`, `meta_language`, `meta_parameters`).
4. «رابط جديد» ← انسخه إلى WSLA ← التكاملات ← إضافة تكامل Webhook ← الوضع «دائماً» (للاختبار) ← اربطه بالرقم من شاشة الاتصال.
5. لا تلصق التوكن في أي محادثة.

## الاختبار الحي (يقفل الفجوات)

يحتاج: رقماً رسمياً مربوطاً، قالباً معتمداً، ورقم جوال تجربة لم يراسل الرقم الرسمي.

| # | الخطوة | الفجوة التي تقفلها | النتيجة |
|---|---|---|---|
| 1 | «اختبار» في الإعدادات | شكل رد `templates` (يُقرأ تسامحاً: قائمة في الجذر أو `templates` أو `data`) | |
| 2 | ليد تجريبي ← الترحيب التلقائي | جسم رد `send/template` الكامل، ووجود `messageId` | |
| 3 | انتظار `PollWslaMessageStatus` | قيم `deliveryStatus` الفعلية ومدة ظهور `hasStatus` | |
| 4 | من الهاتف: رد نصي | شكل JSON للـ Webhook ؛ هل يصل كل رد | |
| 5 | ضغط زر رد سريع (إن وُجد في القالب) | شكل الـ payload | |
| 6 | رد حر من الفريق داخل النافذة | هل تعود رسائلنا الصادرة وحالاتها للـ Webhook | |
| 7 | توكن مغلوط عمداً | كود خطأ WSLA الفعلي للتوكن | |
| 8 | جعل الـ endpoint يرد 500 مرة | سياسة إعادة المحاولة والمهلة | |

بعدها: تحديث هذا الملف بالنتائج، وبناء الاستقبال، ثم تحويل الحالة إلى `VERIFIED` بدليل مسمّى.

أسئلة لدعم WSLA تختصر الاختبار: شكل الـ payload وهل من توقيع؟ هل نحدد القسم للمحادثة من `send/template`؟ هل Hybrid يستخدم `/api/oficial/*`؟ سياسة إعادة المحاولة والمهلة؟

## الإرسال الصادر المكتمل (2026-12-26) — `IMPLEMENTED_NOT_VERIFIED`

مبني ومختبر بـ`Http::fake` فقط (`WslaOutboundTest`)، ولم يُجرَّب مع WSLA الحقيقي. حقول ردود `validate-template` و`check-window` و`media-limits` غير موثقة، فتُقرأ بتحفظ: ما لم يقل الرد نعم/لا في حقل نعرفه فهو «غير مثبت» ولا يفتح أي بوابة.

| | السلوك |
|---|---|
| القوالب | `GET templates` يعرض الاسم واللغة والحالة (إن أرسلتها WSLA). `POST /message-templates/{uuid}/validate` يسأل WSLA، ولا يُسمح بـ«معتمد» على مساحة WSLA قبل تحقق ناجح لنفس الاسم واللغة. تغيير الاسم أو اللغة يلغي التحقق |
| نافذة الـ24 ساعة | الرد الحر والملفات يلزمهما نافذة مثبتة: سجلنا الوارد، أو `check-window` يقول مفتوحة بحقل منطقي واضح. غير ذلك: قالب معتمد فقط |
| الوسائط | `send/image|video|audio|document` بملف multipart (`media`). حدود Meta تُفحص محليًا قبل الرفع بسبب مفهوم (`MediaLimits`). الصوت بلا caption. رد `media-limits` يُعرض فقط ولا يدخل في القرار |
| الرقم | `WhatsappNumber`: مُطبِّع واحد (E.164) لكل مسارات الإرسال، ويرفض الخطوط الأرضية والأرقام غير الصالحة قبل أي اتصال |
| الصادر | `LeadMessage` هو الـoutbox: صف pending بمفتاح idempotency ومرجع ثابت (`WAM-…`) و`integration_id` للاتصال الذي أرسله، ثم `TransmitWhatsappMessage`. حفظ العميل لا يرسل. الحجز ذري قبل الاتصال، فإعادة تشغيل الوظيفة لا ترسل مرتين |
| المجهول | انقطاع/مهلة بعد الإرسال، أو 504، أو 200 بلا messageId: لا إعادة محاولة ولا قناة بديلة. تبقى pending بعلامة `unknown_outcome_at` وصف في `whatsapp_manual_reviews` يحسمه المسؤول («أُرسلت» / «لم تُرسل»). لا مصالحة بالمرجع: WSLA لا تسمح (`reconcile_by_reference = no`). `leadflow:sweep-whatsapp-outbox` يعيد وظيفة ضائعة ويحوّل حجزًا لم يكتمل إلى مراجعة |
| الأخطاء | 401/403: توقف وإشعار للمسؤولين وحالة التكامل `error`. 429: backoff بحسب Retry-After بسقف 15 دقيقة. 500/502/503: حتى 3 محاولات. انقطاع قبل الاتصال (DNS/رفض): آمن للإعادة. `hasStatus=false`: ليست فشلًا ولا تسليمًا |
| حالة القناة | `ChannelState`: غير مهيأة / تنتظر اعتماد (توكن بلا اختبار) / اتصال مختبر / جاهزة للإرسال (اتصال + قالب معتمد ومتحقق منه) / استقبال مختبر (`receive_tested_at`، يكتبه مسار الاستقبال) / تعطلت. تغيير التوكن يصفّرها |
| التوكن | لكل مساحة، مشفر، write-only، يظهر آخر 4 فقط. Mock فقط في local/testing |

غير مبني: أزرار/ترويسة القالب (`template_header_button_components = no`)، واجهة المراجعات والقوالب في الـSPA (الـAPI جاهز: `GET /integrations/whatsapp/templates|reviews`، `POST /integrations/whatsapp/reviews/{uuid}/resolve`).

## الاختبارات

```bash
cd backend && php artisan test --filter='WslaWhatsappTest|WslaAutomationChainTest|WslaOutboundTest'
```

## Platform console ownership (2026-12-24)

The shared side of WSLA is managed from the platform console (settings group "WSLA", owner only, 404 to any workspace):
`wsla.base_url` (https only), `wsla.timeout`, `wsla.messages_per_lead_per_minute`, `wsla.review_status`
(`submitted` / `approved`, recorded by the owner) and `wsla.token_policy` (`admin` / `locked`). A value saved there wins;
clearing it hands the setting back to `config/services.php`, so nothing breaks while the console is empty. Each change
writes `platform.wsla.updated` (keys only, never values). Each workspace keeps its own number and its own write-only
token (last four characters only); `locked` pauses entering or replacing a token and never touches a saved one.
Readiness shows WSLA as `AWAITING_CREDENTIALS` (no review recorded), `AWAITING_PROVIDER_APPROVAL` (submitted) or
`READY_TO_CONNECT` (approved); none of them claims a message travelled. Status: `IMPLEMENTED_NOT_VERIFIED`.
