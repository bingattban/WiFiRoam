# قائمة التحقق الميداني للتشغيل التجريبي والإطلاق — Wi-Fi Roam (تجوال واي فاي)
# Pilot Field Verification & Go-Live Checklist

> **المرجع الحاكم**: `OD-20261221-RELEASE-ACCESS` · `OD-20261221-STOCK-FUNDING` · `ADR-009` · `ADR-013` · `ADR-014` · `ADR-015`

## 1. جاهزية الخادم السحابي وبيئة التشغيل (VPS & Infrastructure)
- [ ] تشغيل `infra/cloud/vps-preflight-check.sh` والتأكد من اجتياز فحص Docker وNginx و`.env` (`0600`) وإعدادات `MAIL_*` دون أخطاء.
- [ ] التحقق من مطابقة `compose.yaml` و`docker-compose.prod.yml` وعمل عاملَي الطوابير (`queue` للأولوية `mail,accounting,default` و`queue-reports` للتقارير).
- [ ] التحقق من ضبط متغيرات الإنتاج الحرجة: `APP_ENV=production`, `APP_DEBUG=false`, `WIFI_ROAM_ENFORCE_PRIVILEGED_MFA=true`, `WIFI_ROAM_REQUIRE_LEDGER_BACKED_FUNDING=true`, `RADIUS_REST_INTERNAL_TOKEN` (ومفتاح التدوير `RADIUS_REST_INTERNAL_TOKEN_PREVIOUS` عند الحاجة).
- [ ] التحقق من عمل شهادة SSL/TLS وحدود حافة Nginx (`429`) على `/api/v1/auth/login` و`/api/v1/public/partner-registrations`.

## 2. الحسابات والبريد الإلكتروني (Identity, OTP & MFA)
- [ ] إرسال بريد تحقق فعلي (SMTP حقيقي) عبر `/register-partner` واستلام رمز OTP خلال أقل من 60 ثانية.
- [ ] التحقق من قفل الرمز بعد 5 محاولات خاطئة (`otp_attempts`) وعدم فقدان العداد عند التراجع.
- [ ] اعتماد طلب شريك تجريبي من لوحة الإدارة مع تدوين `internal_review_notes` والتأكد من وصول بريد الموافقة وإمكانية إعادة إرساله (`resend-notification`).
- [ ] تسجيل الدخول بحساب الإدارة (`super_admin`) وتفعيل المصادقة الثنائية TOTP MFA، والتحقق من عرض وإلغاء الجلسات النشطة (`GET/DELETE /api/v1/auth/sessions`).
- [ ] التحقق من عمل «نسيت كلمة المرور؟» داخل `PortalSignIn.vue` وإلغاء الجلسات السابقة عند إعادة التعيين.
- [ ] التأكد من إعادة توجيه `/agent` إلى `/guest` وحظر مسارات الوكلاء (`OD-20261221-RELEASE-ACCESS`).

## 3. الربط الميداني مع أجهزة MikroTik (RouterOS v6 & v7)
- [ ] اختبار اتصال نفق WireGuard على RouterOS v7 ونفق IKEv2 على RouterOS v6 (مرور حزم RADIUS/CoA فقط عبر النفق، مع بقاء إنترنت المشتركين محلياً عبر WAN الخاص بالشبكة).
- [ ] التحقق من اكتمال قائمة الجاهزية الخماسية (`pre_activation_readiness.ready_for_commercial_activation = true`) وتشغيل مقتطف الفحص للقراءة فقط (`diagnostic_snippet_readonly`).
- [ ] أخذ نسخة احتياطية كاملة لملفات الهوتسبوت الأصلية (`baseline`) قبل أي تعديل، والتحقق من بقاء كروت الشبكة المحلية تعمل باستقلال تام (`ADR-014`).
- [ ] نشر `hotspot/v1/wifi-roam-login.html` (Zero-CDN) واختبار الدخول بـ `http-chap` و`http-pap` والتحقق من ظهور رسائل رفض RADIUS بالعربية عند انتهاء الرصيد أو الصلاحية أو تعارض الجلسة.
- [ ] اختبار قطع الجلسة الفوري (`RFC 5176 CoA/Disconnect-Request`) عند استنفاد الرصيد أو القطع الإداري.

## 4. الكروت الموحدة والتمويل والطباعة (Vouchers & Stock Funding)
- [ ] توليد دفعة كروت تجريبية والتحقق من بقائها في حالة `PENDING_APPROVAL` قبل اعتماد التمويل.
- [ ] اعتماد تمويل الدفعة عبر `VoucherStockPanel` بمرجع تمويل فريد ومبلغ مطابق (`OD-20261221-STOCK-FUNDING`) والتأكد من ترحيل قيد متوازن (`Platform Cash` / `Deferred Voucher Liability`) دون تسجيل إيراد بيع.
- [ ] اختبار طباعة الدفعة بقالب `A4_10_PER_PAGE` و`A4_20_PER_PAGE` والتحقق من فصل الرقم التسلسلي (`SN: WR-XXXXXX`) عن رمز الدخول وبقاء الأسرار مخفية في جدول الجرد العادي.
- [ ] التحقق من فلاتر «قريبة الانتهاء (7 أيام)» و«مفعلة دون استهلاك مؤكد» وتنبيه انخفاض المخزون (`VOUCHER_LOW_APPROVED_STOCK`).

## 5. المحاسبة والتسويات والعمقي (Accounting & Settlements)
- [ ] مطابقة دقة الأرقام (`DECIMAL(18,4)` داخلياً، ومنزلتان عشريتان بالريال اليمني `YER` بأرقام إنجليزية `0-9` في العرض — `ADR-009`).
- [ ] استخراج كشف الصرف الجماعي للعمقي (`GET /api/v1/admin/settlements/alomqi-payout-batch`) والتحقق من استبعاد أي شريك لديه تعليق نشط (`HOLD`) أو يفتقر لرقم حساب العمقي.
- [ ] مراجعة تقرير مقارنة الاستهلاك الشهري (`GET /api/v1/admin/settlements/network-usage-mom`) والتحقق من ظهور أسباب المبالغ المعلّقة (`GET /api/v1/partner/holds`) بوضوح في بوابة الشريك.

## 6. النسخ الاحتياطي والتعافي والمراقبة (Backups, DR & Launch Readiness)
- [ ] تشغيل نسخة احتياطية مشفرة كاملة (`infra/scripts/backup-mariadb.sh`) والتحقق من رفعها إلى Google Drive وبقاء عدد النسخ ضمن الحد الأقصى (`20`).
- [ ] تشغيل سكربت التحقق الأسبوعي (`infra/scripts/verify-backup.sh`) والتأكد من اجتياز `HMAC-SHA256` و`gzip -t` بنجاح (`BACKUP_VERIFY_PASS`).
- [ ] التحقق من ترحيل `binlog` كل 15 دقيقة (`ADR-013` RPO <= 15m).
- [ ] مراجعة بطاقة **جاهزية الإطلاق (5 مؤشرات حرجة)** في بوابة الإدارة والتأكد من تحوّل جميع المؤشرات الخمسة إلى `جاهز (READY)` قبل الإطلاق التجاري الكامل.
