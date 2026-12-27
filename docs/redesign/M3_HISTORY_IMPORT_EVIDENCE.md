# الاستيراد التاريخي: الدليل بالكود والاختبار (27 ديسمبر)

الحالة بمفردات CLAUDE.md. لا `LIVE_VERIFIED` هنا، ولا بيانات حقيقية في أي اختبار (أسماء وأرقام اصطناعية فقط).

| المطلوب | الدليل |
|---|---|
| لا استيراد في مساحة خارج القائمة | `HistoryImportLedger::allowed` يقرأ `integrations.history_import.workspaces` (فارغة افتراضيًا). `HistoryImportLedgerTest::test_a_workspace_the_owner_did_not_name_cannot_analyse_approve_or_roll_back_and_cannot_touch_anothers_import` و`test_by_default_no_workspace_is_named`، و`HistoryImportReconcileTest::test_a_workspace_the_owner_did_not_name_gets_a_refusal` للتقرير |
| dry-run أولًا، ولا ملء قبل موافقة | `test_nothing_is_filed_without_the_analysis_and_an_approval_files_quietly_...`: الموافقة بلا تحليل = 409 ولا ليد |
| تقرير مطابقة للقراءة فقط (جديد) | `GET /imports/{id}/history/reconcile`: عدد الملف مقابل المستورد والمكرر والفاشل والمُرجَع، وغير المطابق، وأسباب الرفض برموز قصيرة؛ `null` («—») لما لا يُعرف (لا تحليل ⇒ لا عدد للمصدر، لم يُملأ بعد ⇒ لا ناتج). لا اسم ولا جوال ولا اسم ملف في الناتج (يُفحص نصًا في `HistoryImportReconcileTest`) |
| عزل مساحتين | استيراد في A لا يغيّر عدد ليدات B، وB يحصل على 404 على استيراد A |

## ما لم يُجرَّب

- **الربط بنصل ورواق لم يُجرَّب** ولن يُجرَّب قبل مطابقة وموافقة المالك. لا مساحة منهما في قائمة `history_import.workspaces`، ولم يُقرأ أو يُكتب لهما شيء.
- لا استيراد تاريخي من منصة حقيقية (ميتا، تيك توك، سناب، لينكدن، جوجل): AWAITING_CREDENTIALS. اللوحة والتقرير مثبتان بملف CSV اصطناعي فقط.
- ما بقي للمالك: تسمية مساحة اختبار معزولة في `HISTORY_IMPORT_WORKSPACES` على الخادم، ثم رفع ملف اصطناعي وقراءة التقرير قبل أي مساحة حقيقية.
