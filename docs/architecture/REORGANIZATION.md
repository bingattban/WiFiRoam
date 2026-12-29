# إعادة تنظيم WiFiRoam — سجل النسخة v1

> هذا سجل تاريخي لنسخة v1. التقرير الحالي للنسخة المصححة هو [AUDIT-2026-12-29-AR.md](AUDIT-2026-12-29-AR.md). الأرقام ونتائج الاختبارات أدناه جاءت من تقرير v1، وليست نتيجة جديدة للنسخة v2.

- المصدر: النسخة النظيفة WiFiRoam-Clean-Project-930a474.zip، من main عند 930a47422b0f6accf57be97d33ea5ba9c90e8bb3.
- النطاق: إعادة تنظيم آمنة مع المحافظة على Modular Monolith وLaravel/Vue وقاعدة البيانات المركزية والوظائف والصلاحيات.
- التسليم: الكود المصدري، لا تبعيات منصبة أو نواتج بناء أو بيانات اختبار مؤقتة. لم يجرِ أي Push أو Merge أو نشر.

## كيفية التنقل بين الطبقات

| الطبقة | المكان | المسؤولية |
|---|---|---|
| Presentation | frontend/src/portals | بوابات admin/customer/partner/public/guest/auth وagent-disabled المحتفظ بها لأغراض التوافق والاختبار، دون تفعيلها. |
| Shared UI & design | frontend/src/components، frontend/src/design، frontend/src/styles، frontend/src/config/brandingAssets.ts | المكونات المشتركة ومرجع الهوية البصرية والأصول الثابتة. |
| Features | frontend/src/features | التسجيل والانضمام والهوية والاستعادة المشترك بين البوابات. |
| Client integration | frontend/src/api وfrontend/src/stores | طلبات HTTP والعقود وحالة الجلسة، دون حسابات مالية أو صلاحيات معتمدة من العميل. |
| Application/API | backend/routes/api.php وbackend/routes/api/{public,authenticated,internal} | نقطة تجميع واحدة، ثم وحدات مسارات وظيفية تحت نفس المجموعات القديمة. |
| Domain/services | backend/app/Modules | 22 وحدة قائمة، مع Controllers وServices وContracts حيث توجد فعلياً. |
| Persistence | backend/database وbackend/config | المخطط والمعاملات وقواعد الإعداد الحالية دون تعديل. |
| Infrastructure | infra وhotspot وملفات Compose | التكامل مع RADIUS وRouterOS، التشغيل والنسخ الاحتياطي والمراقبة. |
| Verification | backend/tests وfrontend/src/__tests__ وfrontend/e2e وinfra/tests | الاختبارات الأصلية، مع اختبارات العقود الجديدة. |

راجع MODULES-AND-BOUNDARIES.md لملكية البيانات المقترحة والاعتماديات المرصودة، api-route-contract.json لعقود المسارات، وSOURCE-INVENTORY.tsv لجرد جميع ملفات النسخة الداخلة ومصيرها.

## المراحل العشر ونتائجها

| المرحلة | الحالة | التنفيذ والدليل |
|---|---|---|
| 01 | VERIFIED | جرد 668 ملفاً في النسخة النظيفة، 22 وحدة خادم، 150 ملف PHP داخل الوحدات، 99 جدولاً منشأً بتصريح Schema::create حرفي. |
| 02 | IMPLEMENTED (توثيق) | تحديد المالك المقترح للجداول وتوثيق استيرادات الوحدات والوصول المتداخل. فرض الملكية برمجياً على جميع العمليات ليس منجزاً. |
| 03 | VERIFIED (مستوى المسار) | حفظ جرد مرتب لـ239 مساراً، إصلاح عدم احتساب 42 عملية عميل في مدقق OpenAPI، و219 مساراً فريداً/239 عملية متطابقة. الـ42 عملية الجديدة موثقة على مستوى المسار والصلاحية ومعاملات المسار، لا جميع مخططات الطلب والاستجابة. |
| 04 | IMPLEMENTED / STATIC TESTED | تقسيم مسارات الخادم إلى ملفات وظيفية (25 ملفاً ضمن backend/routes/api) مع الاحتفاظ بنقطة الدخول. لا إعادة تسمية لخدمات PHP أو تغيير منطق الأعمال أو المخطط؛ تحقق استاتيكي من كل المسارات بنفس الترتيب والحراس والقيود. |
| 05 | TESTED | نقل 34 ملف Vue إلى البوابات والميزات المشتركة؛ تحديث الاستيرادات والمراجع الاختبارية دون تخفيض حالات الاختبار. |
| 06 | TESTED | حذف تعريفات ألوان متكررة من style.css مع نقل اختلافات وضع night إلى tokens.css والحفاظ على قيمها؛ Tailwind يستخدم COLOR_TOKENS لبعض الألوان المشتركة؛ اختبار 33 زوج تباين. |
| 07 | TESTED (محدود) | توحيد ترويسات JSON المتطابقة في api/headers.ts لأربع وحدات API؛ فصل الاستجابات والأخطاء المختلفة كما كانت. التداخل العميق بين وحدات الأعمال موثق ولم يجر تفكيكه بلا اختبارات PHP/MariaDB. |
| 08 | PARTIAL / BLOCKED (live) | تطابق العقود والحراس ومحتوى 389 ملفاً محمياً، منها خدمات الأعمال والمخطط والاختبارات الخلفية وقفل التبعيات والأصول. لا إثبات تشغيل فعلي للتكامل الخلفي؛ بيئة PHP/MariaDB/RouterOS غير متاحة. |
| 09 | PARTIAL / BLOCKED (live) | نجح الاختبار الأمامي وTypecheck/build/format/lint وفحوص العقود والنسخة الاحتياطية الاصطناعية؛ القياس المتاح هو حجم البناء، لا اختبار حمل ميداني. |
| 10 | IMPLEMENTED (local) | مراجعة ذاتية منفصلة، تقرير القيود، تسليم ZIP محلي. دمج GitHub غير منفذ، والمراجعة المستقلة والتأهيل الفعلي قبل الإنتاج باقيان. |

## دليل التحقق المحلي

- الأصل: 27 ملفات اختبار Vue، 105 اختبارات ناجحة، Build ناجح.
- النسخة المعاد تنظيمها: 28 ملف اختبار Vue، 107 اختبارات ناجحة. لم يحذف أي اختبار من الأصل؛ أضيف اختباران للترويسات. بعض الاختبارات تطبع تحذير اتصال محلي مرفوض (127.0.0.1:3000) موجود أيضاً في اختبارات الأصل؛ لا يمثل اتصالاً فعلياً بخادم الإنتاج.
- npm run typecheck وnpm run build وnpm run format:check ناجحة؛ npm run lint خرج برمز 0 مع 825 تحذير تنسيق Vue (بدون أخطاء).
- npm audit --omit=dev: صفر ثغرات معلنة في تبعيات الإنتاج وفق الاستجابة المستلمة، وليس شهادة أمنية كاملة؛ لم تغير التبعيات أو ملفات القفل.
- مقارنة إصدار Vite: JavaScript 907.52 kB إلى 907.27 kB، CSS 51.89 kB إلى 51.41 kB؛ ما زال تحذير chunk > 500 kB قائماً. زمن بناء وحيد ليس معيار تحميل أو اختبار حمل.
- python3 infra/tests/route-contract-integrity.py: 4 اختبارات ناجحة؛ python3 infra/scripts/verify-openapi-sync.py: 239 عقد مسار مطابق بالترتيب والمتحكم والقيود والحراس.
- تحليل صياغة PHP لمسارات API بـphp-parser 3.2.5 خارج تبعيات المشروع: 28 ملف routes PHP ناجحاً. ليس php -l ولا تشغيل Laravel.
- python3 infra/scripts/verify-vis-gates.py: 30 أصلاً افتراضياً، 7 SVG، 5 Hotspot، 33/33 زوج تباين ناجحاً.
- python3 infra/tests/radius-rest-json-contract.py: اختبار واحد ناجح؛ python3 infra/tests/release-artifact-integrity.py: 9 اختبارات ناجحة.
- bash -n للمقاطع shell؛ verify-templates.sh وproduction-env-integrity.sh: نجحت الفحوص المتاحة؛ فحص nft/nginx الأصلي لم ينفذ لغياب الأدوات.
- backup-mirror-integrity.sh: نجاح اختبار dump اصطناعي؛ backup-restic-integrity.sh وbinlog-shipping-integrity.sh: نجاح مع محاكيات، لا Google Drive أو Restic حقيقي.
- غير منفذ: PHP/PHPUnit/Pint/PHPStan، اختبارات Laravel/MariaDB الواقعية، E2E المتصل بخادم، اختبارات ضغط وتزامن حقيقية، FreeRADIUS/MikroTik ميدانياً، CI/CD عن بعد، المراجعة المستقلة.
- التوصية: عند الدمج المستقبلي، تشغيل Core وRelease على SHA المرشح في بيئة Linux مع PHP/MariaDB. لا تفعيل أي ميزة أو تغيير مالي أو دمج أو نشر بسبب هذا التسليم وحده.

