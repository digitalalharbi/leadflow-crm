# المصادر غير الإعلانية: الدليل بالكود والاختبار (27 ديسمبر)

كل خلية: اختبار أو سطر كود. الواجهة ليست دليلًا. الحالة بمفردات CLAUDE.md؛ لا `LIVE_VERIFIED` هنا.

| المصدر | يستقبل | يطابق بالجوال | يسجّل الخطأ | يظهر صمته بعتبة قابلة للضبط |
|---|---|---|---|---|
| نماذج المواقع وصفحات الهبوط | `LandingSubmitPipelineTest::test_a_submit_becomes_a_lead_that_remembers_where_it_came_from` | `test_one_submit_is_one_event_and_a_retry_is_not_a_second_lead`؛ الصيغ الخمس في `PhoneNormalizerTest` | `intake_events` (مرفوض/فاشل) بسبب مصنّف، يقرؤه `NonAdSourcesTest` | نعم: حالة `quiet` في `NonAdSources` بـ`SilenceThreshold` (افتراضي النوع 48/168 ساعة، ثم معدل الوصول). **ناقص:** لا رقم مالك لكل نموذج، لأن الحالة مجمّعة للنوع كله |
| Google Sheets | `ASheetIsALeadSourceTest::test_a_row_becomes_a_lead` | `test_a_row_for_somebody_we_already_know_does_not_duplicate_them` | `pull_failures` وصفوف فاشلة في `SyncHealthBoard` (`unresolved_rows`) | **ناقص:** مصدر سحب: اللوحة تقيس تأخر القراءة (`late`) لا غياب العملاء. ورقة تُقرأ بنجاح وفارغة لأيام تبدو `ok` |
| الويبهوك العام / CRM خارجي | `WebhookReadinessTest::test_a_well_formed_payload_is_accepted` | `WebhookSigningTest` (قديم وموقّع)، والمطابقة نفسها | `test_a_wrong_secret_is_refused_and_logged`، `test_a_payload_with_no_contact_detail_is_refused`، `test_an_unparseable_phone_is_refused` | نعم: `SyncHealthBoard` لكل مصدر، `silent_after_hours` من المالك أو معدل الوصول (`SyncHealthBoardTest`) |
| استيراد CSV | `CsvImportTest::test_processing_imports_rows_and_reports_the_outcome` | `test_duplicates_inside_the_file_are_counted_not_created_twice`، والمعاينة `ImportPreviewTest` (#992) | `test_unusable_rows_are_reported_without_failing_the_whole_import` | لا ينطبق: رفع يدوي لا يتوقع وصولًا |
| واتساب الوارد | `WhatsappSecurityTest::test_a_delivery_lands_in_the_workspace_that_owns_the_number` | يطابق عميلًا قائمًا بـ`phone_normalized` (`InboundWhatsappProcessor` سطر 121) | رفض التوقيع عدّاد لا صف لكل محاولة (`WhatsappSecurityTest`) | **ناقص:** غير مقيس على لوحة الصمت |
| البريد الوارد | `EmailRepliesComeBackTest` (ردود Postmark وMailgun) | بالعنوان وسلسلة المراجع، وعزل المساحات (`test_another_workspaces_thread_id_never_lands_a_reply_in_this_workspace`) | `test_a_reply_from_a_known_address_to_nothing_we_sent_is_not_guessed_at` | **ناقص:** غير مقيس على لوحة الصمت |

## ما يُبنى وما لا يُبنى

- **مبني الآن (#917):** لكل مصدر دفع على اللوحة: آخر استقبال، آخر خطأ، وعتبته `silent_after_hours` تظهر في كل حالة (ok/never/silent)، والعدد يساوي طول القائمة (العتبة: `SilenceThresholdTest`؛ العدد = القائمة: `DataQualityTest::test_failing_and_silent_counts_equal_the_sync_boards_own_lists`؛ العزل: `SyncHealthBoardTest::test_one_workspace_cannot_see_anothers_sources_or_runs`).
- **قرار منتج لا بناء:** واتساب لا ينشئ عميلًا من رقم مجهول عمدًا (`InboundWhatsappProcessor` سطر 143، رسالة غريبة ليست ليدًا). تغيير ذلك يعني أن كل رقم يراسل يصير عميلًا محسوبًا، ويحتاج قرار المالك.
- **مبني بعد ذلك:** صمت الواتساب والبريد الواردين بعتبة قابلة للضبط (#1035، `InboundChannelSilenceTest`، 3 اختبارات بمساحتين)، وصمت مصدر السحب بمعيار "لا عملاء جدد منذ N ساعة" (#1038، اختبار في `SyncHealthBoardTest`).
- **فجوة باقية، لم تُبنَ:** رقم مالك لكل نموذج موقع (`NonAdSources` على #967 فقط، فيُبنى بعد دمجه).
- **فجوة باقية (قُرئت في `EmailInboundController::receive` سطر 44):** البريد الوارد يُحمى بسرّ في المسار، وتسليم بسرّ خاطئ يُرفض دون أي تسجيل، فلا يظهر على اللوحة (بعكس سناب وميتا ولينكدن اللواتي يُعدّ رفضهن). لم أغيّر سلوكًا؛ البناء المقترح: عدّاد رفض بمفتاح (مساحة، قناة) كما في `SyncHealthBoardTest::test_a_meta_delivery_with_a_bad_signature_is_counted_...`.
- **للتحقق بعد الدمج:** `ImportPreviewTest` و`WebhookSigningTest` على develop وليست على فرع #967 (يُدمج develop فيه قبل أي تشغيل).

## اختبار الاتفاق لرقم مالك كل نموذج موقع (جاهز للكتابة بعد دمج #967)

يُضاف إلى `NonAdSourcePagesTest` حين تُبنى الميزة، ولا يُكتب قبلها حتى لا يوجد اختبار فاشل:
1. مساحتان A وB، لكل واحدة نموذجان؛ كل نموذج له `silent_after_hours` خاص.
2. نموذج A1 تأخر أكثر من عتبته وA2 لم يتأخر: `sources` فيها صف A1 بحالة `silent` وA2 `ok`، ولا يظهر أي نموذج من B في لوحة A.
3. عدد الصامتة في `DataQualityController::sourceChecks` يساوي طول القائمة التي تفتحها البطاقة (القاعدة العامة).
4. رقم المالك يقبل `1..1080` فقط، ومستخدم المبيعات يُرفض بـ403، وقيمة غير صالحة 422.
5. ضبط عتبة A1 لا يغيّر عتبة نموذج في B (عزل).
