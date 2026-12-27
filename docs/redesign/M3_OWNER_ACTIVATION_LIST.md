# قائمة تفعيل المالك لكل مصدر

مكتوبة من الكود لا من وعود المنصات. يحرسها `OwnerActivationListTest`: حالة كل صف وأسماء المفاتيح تُقارن بما يردّه `/integrations/capabilities` ومحدِّد التطبيقات `PlatformAppCatalog`. أسماء مفاتيح فقط، لا قيمة سر في أي ملف.

الحالات: `AWAITING_CREDENTIALS` ينتظر مفاتيح تطبيق المنصة في لوحة المنصة. `IMPLEMENTED_NOT_VERIFIED` مبني ومجرَّب بردود مزيّفة، لم يُجرَّب مع منصة حقيقية. لا شيء هنا `LIVE_VERIFIED`: لا تطبيق منصة سُجِّل ولا ربط حقيقي رُئي في المنتج. واستثناء واحد `VERIFIED` بدليل موثق: صفحة الهبوط ونموذجها (5 نوفمبر، `docs/REQUIREMENTS_MATRIX.md` §32-39).

## 1) ما يدخله المالك مرة واحدة في لوحة المنصة

| المنصة | المفاتيح (أسماء فقط) | ما يُسجَّل عند المنصة |
|---|---|---|
| `meta` | `meta.app_id`، `meta.app_secret`، (`meta.verify_token` للويبهوك) | تطبيق، عنوان العودة، عنوان الويبهوك، مراجعة الصلاحيات |
| `tiktok` | `tiktok.app_id`، `tiktok.app_secret` | تطبيق، عنوان العودة، مراجعة |
| `snapchat` | `snapchat.client_id`، `snapchat.client_secret` | تطبيق، عنوان العودة |
| `linkedin` | `linkedin.client_id`، `linkedin.client_secret` | تطبيق، طلب برنامج Lead Sync، عنوان العودة |
| `google_ads` | `google_ads.client_id`، `google_ads.client_secret`، `google_ads.developer_token` | عميل OAuth، رمز المطور، عنوان العودة |
| `google_sheets` | `google_sheets.client_id`، `google_sheets.client_secret`، (`google_sheets.picker_api_key`، `google_sheets.project_number` للمنتقي) | عميل OAuth، عنوان العودة |
| `x` | `x.consumer_key`، `x.consumer_secret` | تطبيق، عنوان العودة، وصول حساب مطور |
| `gmail` | `mailbox.google_client_id`، `mailbox.google_client_secret` | عميل OAuth، عنوان العودة، تحقق Google |
| `outlook` | `mailbox.microsoft_client_id`، `mailbox.microsoft_client_secret`، (`mailbox.microsoft_tenant`) | تطبيق، عنوان العودة |

## 2) كل مصدر: ما تدخله المساحة، وما أُثبت

العمود الثاني هو الحالة كما يقرأها الكود قبل إدخال أي مفتاح. «مزيّفة» تعني اختبارات بردود المنصة المزيّفة في مساحتين. «حي» تعني ربطًا حقيقيًا رُئي في المنتج، وهو غير موجود لأي مصدر ما عدا النموذج.

| المصدر | الحالة | تدخله المساحة (اعتماد المساحة) | مزيّفة (اختبارات موجودة) | حي |
|---|---|---|---|---|
| `meta` | AWAITING_CREDENTIALS | موافقة الحساب (`access_token`) ثم اختيار الصفحات والنماذج | `MetaLeadgenDeliveryTest`، `ConnectingAMetaAccountTest` | لا |
| `tiktok` | AWAITING_CREDENTIALS | موافقة الحساب (`access_token`) و`advertiser_id` | `PlatformOAuthAppsTest`، `IntegrationAppsAndCapabilitiesTest` | لا |
| `snapchat` | AWAITING_CREDENTIALS | موافقة الحساب و`ad_account_id`؛ العملاء يصلون بويبهوك موقّع لكل نموذج، لا سحب | `SnapchatLeadWebhookTest` | لا |
| `linkedin` | AWAITING_CREDENTIALS | موافقة الحساب (`access_token`) و`account_id` | `LinkedInLeadSyncTest`، `LinkedInLeadNotificationTest` | لا |
| `google_ads` | AWAITING_CREDENTIALS | موافقة الحساب؛ العملاء بويبهوك عام بمفتاح `google_key`؛ سحب العملاء غير مفعّل | `WebhookReadinessTest` | لا |
| `x` | AWAITING_CREDENTIALS | مفتاحا التطبيق `consumer_key` و`consumer_secret` من لوحة المنصة (الجدول 1)، وموافقة الحساب تُنتج زوج الوصول (`access_token`، `access_token_secret`)، و`account_id`؛ العملاء بتصدير غير متزامن | `XLeadExportTest` | لا |
| `whatsapp` | IMPLEMENTED_NOT_VERIFIED | `phone_number_id` ثم إما Meta (`access_token`، `verify_token`، `app_secret`) أو WSLA (`wsla_token`)؛ لكل مساحة رقمها | `WhatsappMessagingTest`، `WhatsappSecurityTest`، `WslaWhatsappTest` | لا |
| `email` | IMPLEMENTED_NOT_VERIFIED | صندوق مساحتك بموافقة Gmail أو Outlook، أو عنوان استقبال المنصة (المنصة تضبط `EMAIL_INBOUND_DOMAIN` و`EMAIL_INBOUND_SECRET` في الخادم) | `InboundEmailFirstResponseTest` | لا |
| `website` | IMPLEMENTED_NOT_VERIFIED | لا شيء: نشر الصفحة. النموذج وحده `VERIFIED` (5 نوفمبر) | `LandingSubmitPipelineTest`، `LandingToRevenueAcceptanceTest` | نعم، النموذج |

مصادر خارج مصفوفة القدرات (لا مفتاح منصة لها، فلا اختبار حالة آلي):

| المصدر | تدخله المساحة | مزيّفة | حي |
|---|---|---|---|
| ويبهوك عام / CRM خارجي | الرابط والسر يُعرضان مرة واحدة عند الإنشاء؛ التوقيع بالطابع الزمني اختياري (`docs/redesign/M3_WEBHOOK_SIGNING.md`) | `WebhookReadinessTest`، `WebhookSigningTest`، `ExternalCrmInboundTest` | لا |
| Google Sheets | موافقة الحساب (`access_token`) ثم اختيار الملف والعمود؛ مفاتيح المالك في الجدول 1 | `ASheetIsALeadSourceTest`، `AnyLeadSheetMapsItselfTest`، `ASheetRowBecomesRevenueTest` | لا |
| CSV | رفع الملف: لا شيء يدخله المالك | `CsvImportTest` | لا |
| GitHub | سر الويبهوك لكل مستودع، يخص المساحة | `GitHubTellsUsWhatHappenedTest` | لا |

## 3) ما لا يفعله أحد غير المالك

- إدخال المفاتيح في الجدول 1 وتسجيل عناوين العودة في كل منصة (الأرقام والعناوين تظهر في لوحة المنصة، لا هنا).
- كلمة سر بريد المنصة (`MAIL_PASSWORD`) على الخادم.
- أي أمر على الخادم، ووجهة النسخ الاحتياطي خارجه.

## 4) ما يتغير حين تُدخل المفاتيح

كل منصة في الجدول 2 بحالة `AWAITING_CREDENTIALS` تنتقل إلى `IMPLEMENTED_NOT_VERIFIED` عند اكتمال مفاتيحها (`/integrations/capabilities` يقرأ ذلك مباشرة). لا تصير `LIVE_VERIFIED` قبل ربط حقيقي ونتيجة مرئية في المنتج.

## 5) جرد كل مصدر: ربط، استقبال، مزامنة، استيراد، مطابقة، أخطاء

من مصفوفة القدرات في الكود (`IntegrationCapabilities`). «لا» تعني أن المنصة لا تتيحه أو أنه غير مبني، وسببه يظهر في المصفوفة. المطابقة واحدة لكل المصادر: رقم الجوال بصيغه الخمس يُطبَّع لمفتاح واحد (`LeadIngestionService`)، وتكرار نفس العميل يعيد التفاعل ولا يخلق صفًا ثانيًا.

| المصدر | ربط | استقبال | مزامنة | استيراد تاريخي | أخطاء |
|---|---|---|---|---|---|
| Meta | موافقة OAuth | ويبهوك leadgen موقّع | سحب دوري | نعم | حالة «أعد الربط»، تراجع، سجل السحب |
| TikTok | موافقة OAuth | لا (المنصة لا تدفع) | سحب دوري | نعم | كما فوق |
| Snapchat | موافقة OAuth | ويبهوك موقّع لكل نموذج | لا سحب | لا | عدّاد رفض التوقيع، عتبة التوقف |
| Google Ads | موافقة OAuth | ويبهوك عام بمفتاح | لا سحب (اختياري ينتظر #1062) | لا | سجل الويبهوك، عتبة التوقف |
| LinkedIn | موافقة OAuth | لا (يُسحب) | سحب دوري | نعم | حالة «أعد الربط»، سجل السحب |
| X | موافقة OAuth 1.0a | لا | سحب بتصدير غير متزامن | لا | سجل السحب |
| واتساب | رمز لكل مساحة | ويبهوك موقّع | لا | لا | عدّاد الرفض، عتبة التوقف |
| بريد الردود | عنوان أو صندوق | ويبهوك الاستقبال | لا | لا | عدّاد الرفض على مستوى المنصة |
| النموذج / الويبهوك العام | رابط وسر | استقبال مباشر | لا | CSV | عدّاد الرفض، عتبة التوقف |

عتبة توقف المصدر: لكل مصدر مدفوع (يصله دفعًا) رقمه من المالك بضغطة (تلقائي، 6، 12 ساعة، يوم، 3، 7، 14 يوم) على بطاقته؛ التلقائي يقيس معدل وصوله ثم افتراض نوعه. المصدر المسحوب يتأخر بجدول سحبه ولا عتبة صمت له. الحفظ يلمس هذا المفتاح فقط من إعداد المصدر (`PATCH /integrations/{id}/silence`)، واختباره `SourceSilenceSettingTest` بمساحتين.
