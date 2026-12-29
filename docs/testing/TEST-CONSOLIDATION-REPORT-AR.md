# تقرير فحص الحزمة المرفقة وتحديثها — Wi-Fi Roam Layered v3
التاريخ: 2026-12-29، الأصل: 930a47422b0f6accf57be97d33ea5ba9c90e8bb3 (نسخة محلية، لا رفع أو دمج على GitHub).

## 1. تدقيق سلامة النسخة المدخلة
مقارنة الملفات مع Layered v2 المصححة السابقة: النسخة المرفقة 1231 ملفاً مقابل 1230؛ 1221 متطابقة. أضيف AI-PROJECT-INSTRUCTIONS.md؛ تعديلات governance الأربعة مجتمعة متوافقة في المبدأ. favicon.ico صار صالحاً بدلاً من ملف فارغ سابق. وُجدت خمسة ملفات أُفرغت (صفر بايت)، واستعدنا النسخة الحرفية المثبتة قبل تسجيل baseline:
- backend/routes/api.php (ضروري للـ 239 route).
- backend/database/migrations/2026_12_19_350000_add_phase23_high_volume_reporting_indexes.php (فهارس التقارير).
- docs/stitch-source/screens/admin_user_editor_mobile/code.html
- docs/stitch-source/screens/ui_006_desktop/code.html
- docs/stitch-source/screens/ui_080_page_publish_result_rtl/code.html

بعد الاستعادة: مقارنة SHA/bytes مع Layered v2 أثبتت تطابق 84 ملف backend/tests، و156 ملف backend/app، و28 ملف backend/routes، و63 ملف migrations، وملفي frontend/e2e، و6 ملفات hotspot. لا تغيير في منطق أعمال الخادم أو الاختبارات الخلفية أو lockfiles أثناء الدمج. الملفان اللذان استُعيدا للخادم يعيدان المنطق المفقود فقط، قبل baseline. الصور الرسمية الـ30 بقيت بلا تغيير.

## 2. الهوية والخطوط
Cairo variable (200–1000) للنص العام؛ Tajawal بأوزانه السبعة للعناوين، مع fallback محلي/نظامي، وfont-display: swap. ملفات TTF الأصلية والتراخيص OFL المرفقة تحت public/assets/fonts؛ لا CDN. لم تُكرر 8 نسخ Cairo ثابتة لأنها مغطاة بالمتغير؛ لا تغيير في قالب الراوتر المحلي أو خط PDF الخادم. اعتمدت اختبارات الخطوط ومراجع التصميم والـCSS tokens وTailwind. الناتج 8 ملفات خطوط، نحو 772 KiB للمجلد مع التراخيص والملاحظات. لم يثبت عرض الخطوط بمتصفح حقيقي في البيئة الحالية.

## 3. مراجعة حوكمة وتحديثات الاختبارات
موافقة المستخدم: فحص الملفات المضمنة (لا أرشيف مستقل مطلوب).
- AGENTS.md: ترتيب مرجعية charter كان ملتبساً؛ صُحح ليكون تابعاً لقرارات المالك، مع إحالة لسجلات 28 ديسمبر وSTEP04–06؛ الخطوط منفصلة عن 30 صورة.
- CONTRIBUTING.md: أضيف إثبات الأعداد والتوقيت والعزل، وعدم إجراء عمليات remote بلا تفويض.
- docs/TESTING.md: سياستها سليمة ومتوافقة. صُححت إحالات الملفات المنقولة، وحدود schema dump/rollback، والتفريق بين skip جديد وشرط بيئة قائم، وشروط comparability. لا تعطيل لعزل Vitest.
- docs/governance/AI-PROJECT-INSTRUCTIONS.md: عُدلت ادعاءات أن إعادة التقسيم قائمة على main والخلط بين التفويض المحلي والـRemote، ومرجعية السجلات وValkey/الخطوط. تبقى أحدث قرارات المالك سارية؛ لا تغيير في النطاق.
- docs/TECHNICAL_STACK.md: تسوية أرقام lockfile الفعلية Vue/Vite/Vitest/Pinia/vue-tsc/chart/icons؛ عدم ترقية التبعيات. المصدر المعتمد حالي لا النصوص الأقدم في حزمة 23 ديسمبر. 
- جرد SOURCE-INVENTORY.tsv وإحالات TESTING.md يربطان أسماء اختبارات ما قبل التجميع بالملفات الحالية. الخرائط التاريخية تحفظ الأدلة السابقة ولا تُقرأ كحالة تشغيل جديدة.

## 4. تنفيذ التجميع الآمن
15 ملفاً من 28 جُمعت في 7 ملفات ذات نطاق متجانس (identity/recovery، design، branding/vouchers، customer/wallet، partner، public/onboarding، authorization/navigation). بقيت بقية النطاقات مستقلة. لا دمج لحالات اختبار داخل دالة واحدة. احتفظنا بالـ describe والـhooks والمساعدات داخل نطاق المجموعة الأصلية، وأضفنا unmount وتنظيف mocks/stubbed globals/ENV/timers/storage وPinia حيث يلزم؛ reset للهوية المرئية في مجموعة branding. لا تعديل للـassertions. 
أثبت فحص بنية TypeScript AST تطابق تعريفات 105 حالات (104 عادية + generator parameterized واحد بـ4 حالات منفصلة = 108 حالات منفذة) دون تغييرات في callbacks أو بياناتها. لم تُحذف حالات أو تضعف. أضيف اختبار مستقل للخطوط (20 expect calls).
أدلة الاختبارات في evidence-2026-12-29/؛ أداة compare-test-evidence.py تقارن نتائج runner بالأسماء وعدد assertions لكل حالة. أداة compare-frontend-case-bodies.cjs تقارن بنية التعريفات بما فيها parameterized tests. عدد expect calls في Vitest ليس عدد PHPUnit assertions، لا نخلط المقياسين.

## 5. نتائج القياس (Node v24.24.0؛ نفس القفل والتبعيات؛ Vitest 4.1.12؛ نفس إعدادات عوامل التنفيذ الافتراضية)
| المقياس | قبل | بعد |
|---|---:|---:|
| ملفات Vitest | 28 | 20 |
| حالات منفذة | 108 | 109 |
| حالات ناجحة | 108 | 109 |
| فشل / skip | 0 / 0 | 0 / 0 |
| expect calls | 659 | 679 |
| زمن 1 (ث) | 5.633 | 5.238 |
| زمن 2 (ث) | 6.032 | 4.793 |
| زمن 3 (ث) | 5.507 | 4.956 |
| الوسيط (ث) | 5.633 | 4.956 |

وفر 0.677 ثانية (12.0% من وسيط الوقت)، مع زيادة حالة واحدة؛ 28.6% ملفات أقل. قياس محلي فقط وليس ضمان تسريع CI أو backend. فحص حالات assertion per-name مطابق في جميع التشغيلات الأصلية؛ كل 20 استدعاءً إضافياً لاختبار الخطوط. الترتيب العشوائي (seed 42) نجح، وبعامل واحد seed 20261229 (109/109)، و4 عوامل seed 91 (109/109). لا تبديل test.isolate إلى false. القياس يحتوي npm startup والـrunner، ليس زمن وحدة الاختبار وحدها. أُعيد استخدام node_modules من تثبيت سابق بنفس lockfile بعد فشل npm ci offline بسبب cache غير مكتمل؛ لم يتغير package-lock.

## 6. فحوص أخرى
- Vue typecheck: PASS؛ Vite build: PASS؛ Prettier format:check PASS؛ ESLint PASS برمز 0 مع 825 تحذيراً موروثاً (0 errors). تحذير حجم chunk ~907 KB قبل gzip لا يثبت انحداراً من الخطوط.
- route-contract-integrity: 239 ترتيب/حارس/متحكم متطابق؛ OpenAPI 219 paths / 239 ops؛ Stitch 446 مراجع و446 ربطاً موجوداً؛ VIS 30 صورة و7 SVG و35/35 أزواج تباين ناجحة؛ traceability-path-integrity 4 اختبارات ناجحة.
- يوجد ضجيج اتصال 127.0.0.1:3000 موروث من خط الأساس؛ لم يُخفَ أو يُعدّل أي اختبار لإسكاته. نجاح هذه الحالات لا يمثل اتصال Laravel حياً.
- E2E browser BLOCKED/NOT PASSED: wrapper /usr/bin/chromium موجود لكن /usr/lib/chromium/chromium غير موجود؛ لم يعمل الاختباران. لم نضع بدائل mock أضعف.
- PHP/Composer/Docker/MariaDB غير متوفرة؛ لم تُشغل PHPUnit ولا PHPStan/Pint ولا اختبارات التزامن الحقيقية، ولم تُجرَ تغييرات تجميع أو schema dumps في backend. يبقى تقسيم serial/parallel الموروث كما هو؛ لا نتائج جديدة مزعومة للخادم.
- الشبكات الحقيقية وRouterOS 6/7 وFreeRADIUS وDrive والإنتاج وCI exact SHA غير مؤهلة هنا، لم يتم Push/Merge/Release.

## 7. إعادة التنفيذ وإكمال البوابات المحجوبة
Frontend من المجلد frontend وتبعيات مثبتة بالأمر npm ci:
```sh
WR_ASSERTION_LOG=/absolute/new-assertions.jsonl npm test -- --reporter=json --outputFile=/absolute/new-run.json
npm test -- --sequence.shuffle --sequence.seed=20261229 --maxWorkers=1
npm test -- --sequence.shuffle --sequence.seed=91 --maxWorkers=4
npm run typecheck
npm run lint
npm run format:check
npm run build
npx playwright-core install chromium
npm run test:e2e:mock
```
ابدأ ملفات assertion جديدة لكل تشغيل. قارن قبل/بعد باستخدام infra/tests/compare-test-evidence.py --vitest-before RUN.json ASSERTIONS.jsonl --vitest-after RUN.json ASSERTIONS.jsonl. قارِن بنية الحالات باستخدام node infra/tests/compare-frontend-case-bodies.cjs /path/to/baseline/frontend /path/to/candidate/frontend. ثبت Composer وMariaDB الحقيقي على بيئة Linux معزولة لا بيانات إنتاج، شغل نفس أوامر Core/Release (php artisan test --parallel --processes=4 --recreate-databases --exclude-group=serial ثم php artisan test --group=serial؛ إضافة --log-junit على بيئة تدعم الخيار وتولد ملفات لكل worker، وإلا استخدم PHPUnit/ParaTest بطريقة موثقة لا تغير توزيع الاختبارات). اجمع كل نتائج workers والـserial لكل baseline/candidate. أداة المقارنة تدعم --junit-before FILE1 FILE2 ... --junit-after FILE1 FILE2 ... وتفشل عند skip/failure/missing counts؛ بيانات قديمة من CI لأصل مختلف ليست baseline للنسخة الحالية. قارن الأسماء/عدد الحالات/assertions والتوقيت وعزل DB/cache والاختبارات الحساسة بالترتيب العشوائي. إذا تبين مكسب من schema dump مؤهل مفتاحه migrations+engine+schema hash، استمر في اختبار clean migration الحقيقي بشكل مستقل. لا تحذف اختباراً ولا تضع اختبارات commit/locks تحت rollback غير مكافئ. 
الحالة: Frontend IMPLEMENTED/TESTED، حوكمة ومصادر IMPLEMENTED/STRUCTURALLY VERIFIED؛ backend optimization/real E2E وfull CI/physical qualification BLOCKED. لا شهادة بأخطاء صفر أو جاهزية إنتاج.
