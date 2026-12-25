# سجل الاستئناف الدائم — إعادة بناء مهتم الجذرية

يُحدَّث مع كل شريحة (آخر تحديث: 2026-12-25 01:45 الرياض، من وكيل M10). إذا انتهت الجلسة فهذا الملف + `docs/redesign/MATRIX.md` + `git log origin/develop` هم الحقيقة؛ الذاكرة قد تتأخر. لا شيء هنا يعني اكتمالًا: كل الصفوف في المصفوفة `NO_EVIDENCE` أو `OPEN` حتى يُسجَّل لها قبل/بعد وإثبات حي.

## المسارات والوكلاء (حسب /tmp/radical_spec.md)
| المسار | النطاق | الوكيل | فرع/بادئة |
|---|---|---|---|
| M1 | نظام التصميم، الهيكل، التنقل، الاستجابة | aa00ad3c5daf2e856 | feat/radical2-design-system |
| M2 | لوحة المنصة والمفاتيح والباقات وصحة الخدمة | ae83e6e0ab82ac622 | feat/radical2-admin-* |
| M3 | مركز التكاملات وOAuth وصحة المزامنة والإسناد | aa610a67fd9216758 | feat/radical2-integrations-* |
| M4 | الرئيسية والمشاريع والحملات والمصادر والمحتوى | a3d5262394a487ee7 | feat/radical2-workspace |
| M5 | العملاء، التفاصيل، يومي، المهام، المسار، الزيارات | a7373e53b78ce6ec6 | feat/radical2-sales-* |
| M6 | البريد وواتساب والوارد والإشعارات | a2a7131296bdd32a1 | feat/radical2-messaging |
| M7 | الروابط والنماذج والصفحات والمنشئ | a5295c83047e4f94a | feat/radical2-links-* |
| M8 | التقارير والتحليلات والروابط الحية | aafe879316aee9b98 | feat/radical2-reports-* |
| M9 | الأتمتة والمساعدون والإعدادات والفريق | ab7cb577560f8764a | feat/radical2-automation-* |
| M10 | QA: مصفوفة، حراس، مسح، مراجعة قبول، قائمة التحقق الحي | (هذا الوكيل) | feat/radical2-qa* |

القواعد: مالك واحد لكل مكوّن مشترك (M1 يملك `components/ui`)؛ لا دمج من الوكلاء؛ قاعدة بيانات ومنافذ خاصة لكل وكيل؛ الثقيل بقفل واحد (`docs/redesign/RESOURCES.md`).

## حالة PRs (develop = 3245dd51، main = baee94b9 عند التحديث)
مدموج: #586 تقارير (نظرة عامة) · #587 مكتبة التصميم · #588 لوحة المنصة 1 · #590 الرئيسية 1 · #591 مركز التواصل 1 · #594 مركز الخدمة والحصص · #595 الأتمتة 1 · #596 أدوات QA · #598 توازن مسارات المنصة · #597/#592/#593 إصلاحات احمرار الاختبارات.
مفتوح: #599 admin-3 (خطط، وصول، صحة) · #600 workspace-2 (مشاريع، حملات، إبداعات، شركاء).
لا يوجد أي PR لـ M3 (التكاملات) أو M5 (المبيعات) أو M7 (الروابط) ضمن القائمة أعلاه عند التحديث.

## حالة الإصدار
نشر الإنتاج الأخير: التشغيل 51672814840 على main baee94b9 كان `in_progress` عند التحديث. تشغيل ca047006 نجح. لم يُتحقق حيًا من أي شيء. الإصدار الجذري القادم يجب أن يُقطع من فرع مستقل (`release/radical-*`) بعد أن تتجاوز بوابة CI (Backend وFrontend وEnd-to-end) على رأسه.

## ما ينتظر التحقق الحي (بأدوات Chrome من المنسّق)
كل ما في `docs/redesign/LIVE_CHECKLIST.md`: بوابة sha، المنصة A، الرئيسية B، المشاريع C، العملاء D، الوارد/البريد/واتساب E، التكاملات F، الروابط G، الأتمتة H، التقارير I، الإعدادات J، العامة K. لا صف يصبح `LIVE_VERIFIED` إلا بمرجع خارجي في `matrix-evidence.json`.

## نتائج QA المعروفة
انظر `docs/redesign/qa/` (ملخص المسح) و`MATRIX.md` (اعتماد المكتبة لكل صفحة). فجوات معروفة: لا لقطات قبل/بعد في أغلب PRs؛ المكتبة المشتركة قليلة التبنّي؛ M3/M5/M7 لم تبدأ بعد.

## أوامر المتابعة
```bash
cd frontend
node scripts/route-inventory.mjs --prs 586 && npm run matrix      # تحديث المصفوفة بعد كل دمج
npm run check:parity                                              # جرد المسارات، المصفوفة، سقف KPI
node scripts/review-lane.mjs --pr <n> --pr <n>                    # مراجعة قبول PR
E2E_BASE_URL=... E2E_API_URL=... scripts/qa-batches.sh            # المسح بدفعات (RESOURCES.md)
npm run qa:report                                                 # ملخص الاكتشافات
gh run list --workflow deploy-production.yml --limit 3            # حالة النشر
```

## 2026-12-25 — M10 state at handback

- PRs: #622 (E2E main fixes, 9fb1c705), #652 (qa-4: sweep summary, matrix, checklist for Nasl/Rawaq, spec copy; head cf03473b).
- Sweep: `scripts/qa-batches.sh` (pid 7968) is queued on `/tmp/heavy.lock` for admin/light/ar/320, then 768, 1024, dark, en, the other roles. Results land in `frontend/e2e/.qa-report/chromium.jsonl` in `/home/claude/wt/radical2-qa`; summarise with `npm run qa:report` and update `docs/redesign/qa/SWEEP_SUMMARY.md`.
- Release #649 (release/2026-12-25-a): Backend and Frontend green; End-to-end run 51720558833 was still running; classify its failures like `qa/E2E_MAIN_FAILURES.md`.
- Servers to stop when done (own pids): vite preview 7938 (5613), 15724 (5614); php artisan serve 27971 (8613), 22407 (8614). Databases to drop: `leadflow_qa_m10`, `leadflow_e2e_fix`. Remove `backend/vendor`, `backend/.env`, `frontend/node_modules` symlink in both worktrees (`radical2-qa`, `e2e-fix`).
