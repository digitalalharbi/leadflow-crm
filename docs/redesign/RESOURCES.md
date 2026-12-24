# سياسة الموارد — الآلة بمعالجين فقط

هذه الآلة فيها معالجان وذاكرة محدودة، ويعمل عليها عدة وكلاء. الانهيارات التي رأيناها (انهيار صفحة التقارير أثناء المسح، مهلة تحميل صفحة عميل) سببها الحمل لا الكود وحده.

## القاعدة
1. **مهمة ثقيلة واحدة في كل لحظة على الآلة كلها.** الثقيل: Playwright، vitest الكامل أو عدة ملفات كبيرة، `tsc`، PHPUnit الكامل، `npm ci`، `vite build`. الأمر الذي يأخذ أكثر من ثلاثين ثانية من معالج كامل ثقيل.
2. تُسلسَل كلها بقفل واحد: `flock /tmp/heavy.lock <الأمر>`. لا يقتل أحد عملية غيره ولا يتجاوز القفل. الانتظار في الطابور طبيعي.
3. **دفعات صغيرة:** لا يحمل أحد القفل أكثر من بضع دقائق. المسح الكامل يُشغَّل بـ `frontend/scripts/qa-batches.sh` الذي يأخذ القفل لاختبار واحد (دور، حالة، مظهر، لغة، عرض) كل مرة.
4. كل وكيل: قاعدة بيانات خاصة به (`createdb leadflow_<lane>_<unique>`) ومنافذ خاصة (api ≥ 86xx، vite ≥ 56xx)، يوقف ما بدأه فقط بأرقام العمليات، ويسقط قاعدته ويحذف `vendor` و`.env` و`node_modules` الرمزية عند الانتهاء.
5. لا تُنسخ `vendor` برابط رمزي ثم `composer dump-autoload` (يعيد كتابة autoload المشترك): انسخ المجلد (`cp -r`).
6. الاختبارات المركّزة فقط قبل الدفع (ملفات لمستها)، والباقي على CI.

## تشغيل المسح (QA)
```bash
# 1) مكدس خاص: قاعدة، خادم api، vite (بأرقام عمليات تسجّلها)
cd backend && cp -r <worktree-with-vendor>/backend/vendor vendor && cp <worktree>/backend/.env .env
sed -i 's/^DB_DATABASE=.*/DB_DATABASE=leadflow_qa_m10/; s/^QUEUE_CONNECTION=.*/QUEUE_CONNECTION=sync/; s/^CACHE_STORE=.*/CACHE_STORE=array/' .env
createdb leadflow_qa_m10 && php artisan migrate --force && php artisan leadflow:seed-e2e
php artisan serve --host=127.0.0.1 --port=8613 &
cd ../frontend && VITE_PROXY_TARGET=http://127.0.0.1:8613 npx vite --port 5613 --host 127.0.0.1 &
# 2) المسح بدفعات
E2E_BASE_URL=http://127.0.0.1:5613 E2E_API_URL=http://127.0.0.1:8613 nohup scripts/qa-batches.sh &
npm run qa:report
```
المتصفحات المتاحة محليًا: Chromium فقط (تنزيل WebKit وFirefox محجوب بالوكيل). تشغيل WebKit يتم في CI (`playwright.config.ts` يعرّف webkit وmobile-safari).

## العتبات
- مهلة الانتظار على القفل لا حد لها لكن لا تُترك عملية معلقة بعد انتهاء الجلسة: أوقف ما بدأته.
- انهيار صفحة (Page crashed) تحت الحمل يُعاد مرة واحدة بصفحة جديدة؛ تكراره يُسجَّل عيبًا حقيقيًا في الصفحة.
