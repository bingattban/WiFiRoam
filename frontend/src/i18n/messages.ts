export type Locale = 'ar' | 'en';
export type PortalId = 'website' | 'guest' | 'customer' | 'partner' | 'agent' | 'admin';

export interface Messages {
  brand: string;
  subtitle: string;
  toggleLocale: string;
  portals: Record<PortalId, string>;
  common: {
    skipToContent: string;
    openMenu: string;
    closeMenu: string;
    all: string;
    active: string;
    suspended: string;
    sync: string;
    retry: string;
    loading: string;
    printReport: string;
    networkName: string;
    networkCode: string;
    status: string;
    chartTitle: string;
    chartSubtitle: string;
    activeNetworksLabel: string;
    suspendedNetworksLabel: string;
    onlineRoutersLabel: string;
    offlineRoutersLabel: string;
    unknownRoutersLabel: string;
    logout: string;
  };
  guest: {
    title: string;
    subtitle: string;
    codeLabel: string;
    codePlaceholder: string;
    passwordLabel: string;
    passwordPlaceholder: string;
    checkButton: string;
    checking: string;
    noAccountNotice: string;
    remainingData: string;
    remainingTime: string;
    credentialMode: string;
    status: string;
    expiresAt: string;
    notActivatedYet: string;
    errorGeneric: string;
    optionalBindingTitle: string;
    optionalBindingSubtitle: string;
    bindButton: string;
    bindSuccess: string;
    bindError: string;
    boundVouchersHeading: string;
    noBoundVouchers: string;
  };
  partner: {
    title: string;
    subtitle: string;
    coexistenceNote: string;
    networksHeading: string;
    statementsHeading: string;
    archivesHeading: string;
    activeSessionsLabel: string;
    distinctVouchersLabel: string;
    knownAccountsLabel: string;
    guestCountDisclaimer: string;
    periodLabel: string;
    checksumLabel: string;
    exportCsv: string;
    lifecycle: string;
    paymentStatus: string;
    netPayable: string;
    paid: string;
    outstanding: string;
    syncError: string;
    networkBreakdown: string;
    allocationReview: string;
    unallocatedLegacy: string;
    acceptedUsage: string;
    holds: string;
    emptyState: string;
    emptyArchives: string;
  };
  agent: {
    title: string;
    subtitle: string;
    posHint: string;
    externalRecordTitle: string;
    externalRecordHint: string;
    externalReference: string;
    externalPaymentMethod: string;
    externalChooseMethod: string;
    externalCash: string;
    externalBank: string;
    externalMobileMoney: string;
    externalWallet: string;
    externalPaymentReference: string;
    externalConfirmation: string;
    externalCancel: string;
    externalRecords: string;
    externalEmpty: string;
    externalLegacy: string;
    externalRecordSuccess: string;
    externalRecordError: string;
    modesTitle: string;
    modeCodeOnly: string;
    modeEqual: string;
    modeDistinct: string;
  };
  admin: {
    title: string;
    subtitle: string;
    healthTitle: string;
    currencyLabel: string;
    timezoneLabel: string;
    lifecycleRule: string;
    auditNotice: string;
    refreshOpsButton: string;
    activeSessionsMetric: string;
    distinctVouchersMetric: string;
    partnersMetric: string;
    archivesMetric: string;
    operationsTitle: string;
    createNetworkHeading: string;
    partnerIdLabel: string;
    networkCodeLabel: string;
    networkNameLabel: string;
    createNetworkButton: string;
    networkCreatedSuccess: string;
    createBatchHeading: string;
    packageVersionIdLabel: string;
    quantityLabel: string;
    credentialModeLabel: string;
    createBatchButton: string;
    batchCreatedSuccess: string;
    sessionsHeading: string;
    disconnectButton: string;
    disconnectConfirmTitle: string;
    disconnectConfirmDescription: string;
    disconnectSuccess: string;
    entitlementsHeading: string;
    emptySessions: string;
    emptyEntitlements: string;
    identityTitle: string;
    identitySubtitle: string;
    nameLabel: string;
    emailLabel: string;
    passwordLabel: string;
    roleLabel: string;
    createAccountButton: string;
    loadAccountsButton: string;
    unauthorizedNotice: string;
    accountCreatedSuccess: string;
    accountActionError: string;
    emptyAccounts: string;
    tabOperations: string;
    tabFinance: string;
    tabSupport: string;
    tabMonitor: string;
    tabIdentity: string;
    tabLoginPages: string;
    tabBackups: string;
  };
  services: {
    notificationsTitle: string;
    notificationsSubtitle: string;
    unreadLabel: string;
    loadNotificationsButton: string;
    emptyNotifications: string;
    markReadButton: string;
    readStatus: string;
    exportsTitle: string;
    exportsSubtitle: string;
    reportTypeLabel: string;
    reportTypeUsage: string;
    reportTypeSettlement: string;
    reportTypeSales: string;
    reportTypeAudit: string;
    formatLabel: string;
    exportNowButton: string;
    enqueueAsyncButton: string;
    checkJobStatusButton: string;
    downloadExportButton: string;
    asyncJobLabel: string;
    rowsLabel: string;
    printTitle: string;
    printSubtitle: string;
    batchIdLabel: string;
    templateLabel: string;
    templateA4: string;
    templateThermal: string;
    templateCompact: string;
    generatePrintSheetButton: string;
    invalidBatchId: string;
    anomaliesTitle: string;
    anomaliesSubtitle: string;
    anomalyPolicyNotice: string;
    loadAnomaliesButton: string;
    activeHoldsLabel: string;
    heldAmountLabel: string;
    flaggedSignalsLabel: string;
    emptyAnomalies: string;
    discoveryTitle: string;
    discoverySubtitle: string;
    discoverySearchPlaceholder: string;
    discoverySearchButton: string;
    discoveryEmpty: string;
    colTitle: string;
    colCategory: string;
    colStatus: string;
    colPartner: string;
    colReason: string;
    colHeldAmount: string;
    authRequired: string;
    requestFailed: string;
    agentAllocatedStock: string;
    agentSoldVouchers: string;
    agentGrossSales: string;
    agentCommission: string;
    agentBatchCol: string;
    agentVoucherIdCol: string;
    agentSaleRefCol: string;
    agentGrossCol: string;
    agentEmptyInventory: string;
    agentSellButton: string;
  };
}

export const MESSAGES: Record<Locale, Messages> = {
  ar: {
    brand: 'تجوال واي فاي',
    subtitle: 'منصة التجوال الموحد لشبكات الواي فاي المستقلة',
    toggleLocale: 'English',
    portals: {
      website: 'الموقع التعريفي',
      guest: 'فحص الكرت (زائر)',
      customer: 'حسابي والمحفظة',
      partner: 'بوابة الشريك',
      agent: 'بوابة الوكيل',
      admin: 'الإدارة والمالية',
    },
    common: {
      skipToContent: 'تخطي إلى المحتوى الرئيسي',
      openMenu: 'فتح القائمة',
      closeMenu: 'إغلاق القائمة',
      all: 'الكل',
      active: 'نشط',
      suspended: 'معلق',
      sync: 'مزامنة',
      retry: 'إعادة المحاولة',
      loading: 'جارٍ التحميل...',
      printReport: 'طباعة التقرير',
      networkName: 'الشبكة',
      networkCode: 'الرمز',
      status: 'الحالة',
      chartTitle: 'ملخص حالة الشبكات والراوترات',
      chartSubtitle: 'يتحدث الرسم البياني فورياً بناءً على بيانات الخادم وفلاتر العرض.',
      activeNetworksLabel: 'شبكات نشطة',
      suspendedNetworksLabel: 'شبكات معلقة',
      onlineRoutersLabel: 'راوترات متصلة',
      offlineRoutersLabel: 'راوترات غير متصلة',
      unknownRoutersLabel: 'راوترات بحالة غير مؤكدة',
      logout: 'تسجيل الخروج',
    },
    guest: {
      title: 'الاستعلام المباشر عن الكرت الموحد',
      subtitle: 'تحقق من رصيد البيانات والصلاحية مباشرة بدون تسجيل حساب أو بريد إلكتروني.',
      codeLabel: 'رمز الكرت الموحد',
      codePlaceholder: 'مثال: WR849201',
      passwordLabel: 'كلمة المرور (اختياري لنمط اسم مستخدم + كلمة مرور)',
      passwordPlaceholder: 'كلمة مرور الكرت (عند الحاجة)',
      checkButton: 'فحص الرصيد',
      checking: 'جارٍ التحقق...',
      noAccountNotice: 'يعمل الكرت مباشرة على شبكات الشركاء المشاركين دون الحاجة لإنشاء حساب.',
      remainingData: 'البيانات المتبقية (GB عشري)',
      remainingTime: 'الوقت المتصل المتبقي',
      credentialMode: 'نمط الاعتماد',
      status: 'حالة الكرت',
      expiresAt: 'تاريخ الانتهاء',
      notActivatedYet: 'لم يُفعّل بعد (يبدأ العد عند أول اتصال ناجح)',
      errorGeneric: 'تعذر التحقق من الكرت حالياً. تأكد من صحة الرمز أو كلمة المرور.',
      optionalBindingTitle: 'ربط كرت بحساب اختياري (غير إلزامي)',
      optionalBindingSubtitle:
        'يمكن لصاحب الحساب الاختياري ربط كرته طوعياً لمتابعة سجل الكروت المرتبطة بحسابه.',
      bindButton: 'ربط الكرت بالحساب',
      bindSuccess: 'تم ربط الكرت بحسابك الاختياري بنجاح.',
      bindError: 'تعذر ربط الكرت. تحقق من صحة بيانات الكرت أو أنه غير مرتبط بحساب آخر.',
      boundVouchersHeading: 'الكروت المرتبطة طوعياً بحسابك',
      noBoundVouchers: 'لا توجد كروت مرتبطة بهذا الحساب الاختياري حالياً.',
    },
    partner: {
      title: 'بوابة شريك الشبكة والتسويات',
      subtitle:
        'متابعة الشبكات المرتبطة وكشوف الاستحقاقات الشهرية والتعليقات المعللة بعزل كامل للبيانات (للقراءة فقط).',
      coexistenceNote:
        'التعايش الكامل محفوظ: تبقى كروت الشبكة المحلية ونظام MikroTik المحلي دون أي مساس.',
      networksHeading: 'الشبكات المرتبطة',
      statementsHeading: 'الكشوف الشهرية وحالة الدفع المستقلة',
      archivesHeading: 'الأرشيف الشهري غير القابل للتعديل (SHA-256)',
      activeSessionsLabel: 'الجلسات الموحدة النشطة',
      distinctVouchersLabel: 'عدد الكروت الموحدة المميزة',
      knownAccountsLabel: 'الحسابات الاختيارية الموثقة',
      guestCountDisclaimer:
        'تنبيه الخصوصية: عدد الكروت الموحدة المميزة لا يمثل أفراداً معروفين؛ تُعرض الحسابات الاختيارية الموثقة بشكل منفصل.',
      periodLabel: 'الفترة',
      checksumLabel: 'بصمة SHA-256',
      exportCsv: 'تصدير CSV موثق بـ SHA-256',
      lifecycle: 'حالة الكشف',
      paymentStatus: 'حالة الدفع',
      netPayable: 'الصافي المستحق',
      paid: 'المسدّد',
      outstanding: 'المتبقي',
      networkBreakdown: 'تفاصيل الشبكات',
      allocationReview: 'يتطلب مراجعة توزيع المدفوعات',
      unallocatedLegacy: 'مدفوعات سابقة غير موزعة',
      acceptedUsage: 'الاستهلاك المؤكد',
      syncError:
        'تعذرت مزامنة بعض البيانات. البيانات التي لم يتم التحقق منها غير معروضة؛ أعد المحاولة.',
      holds: 'المبالغ المعلقة',
      emptyState: 'قم بتسجيل الدخول بحساب الشريك لعرض الشبكات والكشوف الحية.',
      emptyArchives: 'لا توجد نسخ أرشيف مقفلة معروضة حالياً.',
    },
    agent: {
      title: 'بوابة الوكيل والمخزون',
      subtitle: 'إدارة الكروت المخصصة وتوثيق المبيعات الخارجية ومتابعة العمولات.',
      posHint: 'الشراء والدفع داخل المنصة غير متاحين؛ توثيق المبيعات الخارجية الفعلية فقط.',
      externalRecordTitle: 'توثيق بيع خارجي',
      externalRecordHint:
        'أدخل معلومات عملية بيع تمت وسُددت خارج المنصة. لا تُجرى أي عملية شراء أو دفع هنا.',
      externalReference: 'مرجع عملية البيع الخارجية',
      externalPaymentMethod: 'طريقة الدفع الخارجية',
      externalChooseMethod: 'اختر طريقة الدفع',
      externalCash: 'نقداً',
      externalBank: 'تحويل بنكي',
      externalMobileMoney: 'أموال عبر الجوال',
      externalWallet: 'محفظة إلكترونية',
      externalPaymentReference: 'مرجع الدفع (إلزامي لغير النقدي)',
      externalConfirmation: 'أؤكد أن عملية البيع والدفع تمت فعلياً خارج المنصة وأن المرجع حقيقي.',
      externalCancel: 'إلغاء',
      externalRecords: 'سجلات المبيعات الخارجية',
      externalEmpty: 'لا توجد سجلات بيع خارجي بعد',
      externalLegacy: 'مرجع قديم غير موثق',
      externalRecordSuccess: 'تم تسجيل البيع الخارجي',
      externalRecordError: 'تعذر تسجيل البيع الخارجي؛ تحقق من المرجع والصلاحيات وعدم التكرار.',
      modesTitle: 'أنماط اعتماد الكروت المدعومة',
      modeCodeOnly: 'رمز كرت فقط (CODE_ONLY)',
      modeEqual: 'اسم مستخدم مطابق لكلمة المرور (EQUAL_CREDENTIALS)',
      modeDistinct: 'اسم مستخدم وكلمة مرور مستقلان (DISTINCT_CREDENTIALS)',
    },
    admin: {
      title: 'لوحة الإدارة والعمليات المالية',
      subtitle: 'مراقبة صحة الخدمة، إدارة الشبكات والكروت والجلسات، والحسابات والأدوار، والمالية.',
      healthTitle: 'حالة النواة والقاعدة',
      currencyLabel: 'العملة الافتراضية',
      timezoneLabel: 'المنطقة الزمنية للمحاسبة',
      lifecycleRule:
        'دورة الكشف يدوية بالكامل: OPEN -> UNDER_REVIEW -> RECONCILED -> ARCHIVED (بصمة SHA-256).',
      auditNotice: 'جميع العمليات الحساسة مسجلة في سجل تدقيق غير قابل للتعديل مع تنقيح الأسرار.',
      refreshOpsButton: 'تحديث بيانات الإدارة الحية',
      activeSessionsMetric: 'الجلسات النشطة',
      distinctVouchersMetric: 'الكروت المميزة',
      partnersMetric: 'الشركاء المسجلون',
      archivesMetric: 'الأرشيفات الموثقة',
      operationsTitle: 'العمليات المركزية (الشبكات، دفعات الكروت، والجلسات)',
      createNetworkHeading: 'إنشاء شبكة جديدة لشريك',
      partnerIdLabel: 'معرّف الشريك',
      networkCodeLabel: 'رمز الشبكة',
      networkNameLabel: 'اسم الشبكة',
      createNetworkButton: 'إنشاء الشبكة',
      networkCreatedSuccess: 'تم إنشاء الشبكة بنجاح عبر الخدمة المصرح بها.',
      createBatchHeading: 'إصدار دفعة كروت موحدة',
      packageVersionIdLabel: 'معرّف نسخة الباقة',
      quantityLabel: 'الكمية',
      credentialModeLabel: 'نمط الاعتماد',
      createBatchButton: 'إصدار الدفعة',
      batchCreatedSuccess: 'تم إصدار دفعة الكروت بنجاح.',
      sessionsHeading: 'الجلسات الموحدة (مع الفصل المصرح به)',
      disconnectButton: 'فصل الجلسة',
      disconnectConfirmTitle: 'تأكيد فصل الجلسة المصرح به',
      disconnectConfirmDescription:
        'سيتم إرسال أمر فصل رسمي وتسجيل الإجراء في سجل التدقيق الإداري.',
      disconnectSuccess: 'تم تسجيل وإرسال أمر فصل الجلسة بنجاح.',
      entitlementsHeading: 'استحقاقات الشركاء الموثقة',
      emptySessions: 'لا توجد جلسات محملة حالياً.',
      emptyEntitlements: 'لا توجد استحقاقات محملة حالياً.',
      identityTitle: 'إدارة الحسابات والأدوار (المدير الأعلى)',
      identitySubtitle:
        'إنشاء الحسابات وتعيين الأدوار مع فرض التحقق الصارم من الصلاحيات على الخادم.',
      nameLabel: 'الاسم الكامل',
      emailLabel: 'البريد الإلكتروني',
      passwordLabel: 'كلمة المرور (10 أحرف على الأقل)',
      roleLabel: 'الدور الوظيفي',
      createAccountButton: 'إنشاء حساب جديد',
      loadAccountsButton: 'تحديث قائمة الحسابات',
      unauthorizedNotice: 'يتطلب عرض أو تعديل الحسابات والأدوار جلسة مدير أعلى مصرح بها.',
      accountCreatedSuccess: 'تم إنشاء الحساب وتعيين الدور بنجاح وتوثيقه في سجل التدقيق.',
      accountActionError: 'تعذر تنفيذ العملية. تحقق من الصلاحيات وصحة البيانات المدخلة.',
      emptyAccounts: 'لا توجد حسابات محملة بعد. اضغط تحديث بعد تسجيل الدخول كمدير أعلى.',
      tabOperations: 'العمليات',
      tabFinance: 'المالية',
      tabSupport: 'الدعم الفني',
      tabMonitor: 'المراقبة',
      tabIdentity: 'الحسابات',
      tabLoginPages: 'إدارة صفحات الدخول',
      tabBackups: 'النسخ الاحتياطي',
    },
    services: {
      notificationsTitle: 'مركز الإشعارات والتنبيهات',
      notificationsSubtitle: 'إشعارات النظام الموثقة ضمن نطاق المستخدم مع تتبع حالة القراءة.',
      unreadLabel: 'غير مقروء',
      loadNotificationsButton: 'تحديث الإشعارات',
      emptyNotifications: 'لا توجد إشعارات حالياً.',
      markReadButton: 'تحديد كمقروء',
      readStatus: 'مقروء',
      exportsTitle: 'تصدير التقارير والمهام الخلفية',
      exportsSubtitle: 'تصدير تقارير PDF وXLSX بروابط موقعة ومؤقتة أو جدولتها في الخلفية.',
      reportTypeLabel: 'نوع التقرير',
      reportTypeUsage: 'تقرير الاستهلاك',
      reportTypeSettlement: 'تقرير التسويات',
      reportTypeSales: 'تقرير المبيعات',
      reportTypeAudit: 'سجل التدقيق',
      formatLabel: 'الصيغة',
      exportNowButton: 'تصدير فوري',
      enqueueAsyncButton: 'جدولة بالخلفية',
      checkJobStatusButton: 'فحص حالة المهمة',
      downloadExportButton: 'تنزيل الملف الموقع',
      asyncJobLabel: 'مهمة التصدير الخلفية',
      rowsLabel: 'عدد الصفوف',
      printTitle: 'طباعة بطاقات الكروت ورموز QR',
      printSubtitle:
        'توليد قوالب طباعة A4 أو حراري 80mm مع رموز QR وبصمة SHA-256 دون تسجيل أسرار في السجلات.',
      batchIdLabel: 'رقم الدفعة (Batch ID)',
      templateLabel: 'قالب الطباعة',
      templateA4: 'شبكة A4 قياسية',
      templateThermal: 'طباعة حرارية 80mm',
      templateCompact: 'بطاقة مدمجة',
      generatePrintSheetButton: 'توليد ملف الطباعة',
      invalidBatchId: 'يرجى إدخال رقم دفعة صحيح أكبر من صفر.',
      anomaliesTitle: 'رؤية الشذوذ والحجوزات المالية المعلقة',
      anomaliesSubtitle:
        'عرض محايد للحجوزات المالية المعلقة للمراجعة اليدوية؛ لا يتم تحرير أي مستحقات تلقائياً.',
      anomalyPolicyNotice: 'العلم التشغيلي للمراجعة فقط ولا يثبت احتيالاً تلقائياً.',
      loadAnomaliesButton: 'تحميل الحجوزات المعلقة',
      activeHoldsLabel: 'الحجوزات النشطة',
      heldAmountLabel: 'إجمالي المبالغ المعلقة',
      flaggedSignalsLabel: 'إشارات المحاسبة المرصودة',
      emptyAnomalies: 'لا توجد حجوزات شذوذ معلقة ضمن نطاقك.',
      discoveryTitle: 'دليل الشبكات الشريكة المفعّلة',
      discoverySubtitle:
        'استعرض الشبكات المشاركة النشطة المتاحة للتجوال الموحد دون كشف بيانات خاصة.',
      discoverySearchPlaceholder: 'ابحث باسم الشبكة أو الموقع...',
      discoverySearchButton: 'بحث الشبكات',
      discoveryEmpty: 'اضغط "بحث الشبكات" لعرض الشبكات الشريكة المفعّلة.',
      colTitle: 'العنوان',
      colCategory: 'التصنيف',
      colStatus: 'الحالة',
      colPartner: 'الشريك',
      colReason: 'سبب التعليق',
      colHeldAmount: 'المبلغ المعلق',
      authRequired: 'يرجى تسجيل الدخول أولاً لتنفيذ هذا الإجراء.',
      requestFailed: 'تعذر إكمال الطلب من الخادم.',
      agentAllocatedStock: 'المخزون المخصص',
      agentSoldVouchers: 'الكروت المباعة',
      agentGrossSales: 'إجمالي المبيعات',
      agentCommission: 'عمولة الوكيل',
      agentBatchCol: 'الدفعة / التخصيص',
      agentVoucherIdCol: 'رقم الكرت',
      agentSaleRefCol: 'مرجع البيع',
      agentGrossCol: 'الإجمالي',
      agentEmptyInventory: 'لا توجد كروت مخصصة حالياً',
      agentSellButton: 'توثيق بيع خارجي',
    },
  },
  en: {
    brand: 'Wi-Fi Roam',
    subtitle: 'Unified Multi-Tenant Wi-Fi Roaming Platform',
    toggleLocale: 'العربية',
    portals: {
      website: 'Public Website',
      guest: 'Guest Voucher Check',
      customer: 'Customer Account',
      partner: 'Partner Portal',
      agent: 'Agent POS',
      admin: 'Admin & Finance',
    },
    common: {
      skipToContent: 'Skip to main content',
      openMenu: 'Open Menu',
      closeMenu: 'Close Menu',
      all: 'All',
      active: 'Active',
      suspended: 'Suspended',
      sync: 'Sync',
      retry: 'Retry',
      loading: 'Loading...',
      printReport: 'Print Report',
      networkName: 'Network',
      networkCode: 'Code',
      status: 'Status',
      chartTitle: 'Networks & Routers Status Breakdown',
      chartSubtitle: 'Chart updates dynamically from live API data and active filters.',
      activeNetworksLabel: 'Active Networks',
      suspendedNetworksLabel: 'Suspended Networks',
      onlineRoutersLabel: 'Online Routers',
      offlineRoutersLabel: 'Offline Routers',
      unknownRoutersLabel: 'Routers with unverified status',
      logout: 'Sign Out',
    },
    guest: {
      title: 'Direct Guest Voucher Lookup',
      subtitle:
        'Check remaining data and validity directly with zero account registration required.',
      codeLabel: 'Unified Voucher Code',
      codePlaceholder: 'e.g. WR849201',
      passwordLabel: 'Voucher Password (optional for distinct-credentials mode)',
      passwordPlaceholder: 'Voucher password (if required)',
      checkButton: 'Check Balance',
      checking: 'Checking...',
      noAccountNotice:
        'Vouchers authenticate directly on participating partner hotspots without a mandatory customer account.',
      remainingData: 'Remaining Data (Decimal GB)',
      remainingTime: 'Remaining Connected Time',
      credentialMode: 'Credential Mode',
      status: 'Voucher Status',
      expiresAt: 'Expires At (UTC)',
      notActivatedYet: 'Not activated yet (starts on first verified login)',
      errorGeneric: 'Unable to verify voucher code right now. Please check the code or password.',
      optionalBindingTitle: 'Voluntary Optional Account Association',
      optionalBindingSubtitle:
        'Signed-in optional account holders may voluntarily link a voucher to view bound voucher history.',
      bindButton: 'Bind Voucher to Account',
      bindSuccess: 'Voucher voluntarily linked to your optional account.',
      bindError: 'Unable to link voucher. Verify credentials or ensure it is not linked elsewhere.',
      boundVouchersHeading: 'Voluntarily Linked Vouchers',
      noBoundVouchers: 'No vouchers are currently linked to this optional account.',
    },
    partner: {
      title: 'Partner Network & Settlement Portal',
      subtitle:
        'Tenant-isolated read-only view of connected networks, sessions, monthly statements, holds, and archives.',
      coexistenceNote:
        'Full local coexistence preserved: local Hotspot Users, User Manager, and local free credits remain untouched.',
      networksHeading: 'Connected Networks',
      statementsHeading: 'Monthly Statements & Independent Payment Status',
      archivesHeading: 'Immutable Monthly Archives (SHA-256)',
      activeSessionsLabel: 'Active Unified Sessions',
      distinctVouchersLabel: 'Distinct Unified Vouchers',
      knownAccountsLabel: 'Verified Optional Accounts',
      guestCountDisclaimer:
        'Privacy rule: distinct guest voucher counts are never treated as identified individuals; verified optional accounts are counted separately.',
      periodLabel: 'Period',
      checksumLabel: 'SHA-256 Checksum',
      exportCsv: 'Export SHA-256 Verified CSV',
      lifecycle: 'Statement Lifecycle',
      paymentStatus: 'Payment Status',
      netPayable: 'Net Payable',
      paid: 'Paid',
      outstanding: 'Outstanding',
      networkBreakdown: 'Network breakdown',
      allocationReview: 'Payment allocation requires review',
      unallocatedLegacy: 'Unallocated legacy payments',
      acceptedUsage: 'Accepted usage',
      syncError:
        'Some data could not be synchronized. Unverified data is not displayed; retry the request.',
      holds: 'Held Amount',
      emptyState: 'Sign in with a partner account to view live networks and monthly statements.',
      emptyArchives: 'No archived statement snapshots loaded yet.',
    },
    agent: {
      title: 'Agent Inventory Portal',
      subtitle: 'Manage assigned vouchers, record external sales and track commissions.',
      posHint:
        'In-platform purchase and payment are unavailable; record completed external sales only.',
      externalRecordTitle: 'Record external sale',
      externalRecordHint:
        'Enter details of a completed sale paid outside the platform. No purchase or payment is performed here.',
      externalReference: 'External sale reference',
      externalPaymentMethod: 'External payment method',
      externalChooseMethod: 'Select payment method',
      externalCash: 'Cash',
      externalBank: 'Bank transfer',
      externalMobileMoney: 'Mobile money',
      externalWallet: 'Wallet',
      externalPaymentReference: 'Payment reference (required for non-cash)',
      externalConfirmation:
        'I confirm that the sale and payment occurred outside the platform and this reference is genuine.',
      externalCancel: 'Cancel',
      externalRecords: 'External sale records',
      externalEmpty: 'No external sale records yet',
      externalLegacy: 'Legacy unverified reference',
      externalRecordSuccess: 'External sale recorded',
      externalRecordError:
        'Could not record the external sale; check the reference, authorization and duplicates.',
      modesTitle: 'Supported Voucher Credential Modes',
      modeCodeOnly: 'Code-Only Voucher (CODE_ONLY)',
      modeEqual: 'Matching Username & Password (EQUAL_CREDENTIALS)',
      modeDistinct: 'Separate Username & Password (DISTINCT_CREDENTIALS)',
    },
    admin: {
      title: 'Platform Admin & Finance Operations',
      subtitle:
        'Live service health, network/voucher/session operations, identity administration, and finance governance.',
      healthTitle: 'Core & Database Health',
      currencyLabel: 'Default Currency',
      timezoneLabel: 'Accounting Timezone',
      lifecycleRule:
        'Strict manual statement lifecycle: OPEN -> UNDER_REVIEW -> RECONCILED -> ARCHIVED (SHA-256 immutable snapshot).',
      auditNotice: 'All privileged actions are recorded in append-only redacted audit logs.',
      refreshOpsButton: 'Refresh Live Admin Operations',
      activeSessionsMetric: 'Active Sessions',
      distinctVouchersMetric: 'Distinct Vouchers',
      partnersMetric: 'Registered Partners',
      archivesMetric: 'Verified Archives',
      operationsTitle: 'Central Operations (Networks, Voucher Batches & Sessions)',
      createNetworkHeading: 'Create Partner Network',
      partnerIdLabel: 'Partner ID',
      networkCodeLabel: 'Network Code',
      networkNameLabel: 'Network Name',
      createNetworkButton: 'Create Network',
      networkCreatedSuccess: 'Network created through authorized backend service.',
      createBatchHeading: 'Issue Unified Voucher Batch',
      packageVersionIdLabel: 'Package Version ID',
      quantityLabel: 'Quantity',
      credentialModeLabel: 'Credential Mode',
      createBatchButton: 'Issue Batch',
      batchCreatedSuccess: 'Voucher batch issued successfully.',
      sessionsHeading: 'Unified Sessions (Authorized Disconnect)',
      disconnectButton: 'Disconnect',
      disconnectConfirmTitle: 'Confirm Authorized Session Disconnect',
      disconnectConfirmDescription:
        'This issues an authorized disconnect command and logs an auditable record.',
      disconnectSuccess: 'Authorized disconnect dispatched and audited.',
      entitlementsHeading: 'Authoritative Partner Entitlements',
      emptySessions: 'No unified sessions loaded yet.',
      emptyEntitlements: 'No partner entitlements loaded yet.',
      identityTitle: 'Account & Role Management (Super Admin)',
      identitySubtitle:
        'Create accounts and assign roles with independent server-side RBAC enforcement.',
      nameLabel: 'Full Name',
      emailLabel: 'Email Address',
      passwordLabel: 'Password (min 10 chars)',
      roleLabel: 'Assigned Role',
      createAccountButton: 'Create Account',
      loadAccountsButton: 'Refresh Accounts',
      unauthorizedNotice: 'Viewing or modifying accounts and roles requires a Super Admin session.',
      accountCreatedSuccess: 'Account created and role assigned with redacted audit trail.',
      accountActionError: 'Operation failed. Verify Super Admin authorization and input fields.',
      emptyAccounts: 'No accounts loaded yet. Sign in as Super Admin and refresh.',
      tabOperations: 'Operations',
      tabFinance: 'Finance',
      tabSupport: 'Support',
      tabMonitor: 'Monitor',
      tabIdentity: 'Identity',
      tabLoginPages: 'Login Pages',
      tabBackups: 'Backups',
    },
    services: {
      notificationsTitle: 'Notifications & Alerts Center',
      notificationsSubtitle: 'User-scoped platform notifications with read-state tracking.',
      unreadLabel: 'Unread',
      loadNotificationsButton: 'Refresh Notifications',
      emptyNotifications: 'No notifications available.',
      markReadButton: 'Mark Read',
      readStatus: 'Read',
      exportsTitle: 'Scoped Reports & Background Exports',
      exportsSubtitle:
        'Generate signed expiring PDF/XLSX exports immediately or enqueue background jobs.',
      reportTypeLabel: 'Report Type',
      reportTypeUsage: 'Usage Report',
      reportTypeSettlement: 'Settlement Report',
      reportTypeSales: 'Sales Report',
      reportTypeAudit: 'Audit Trail',
      formatLabel: 'Format',
      exportNowButton: 'Export Now',
      enqueueAsyncButton: 'Queue Async Job',
      checkJobStatusButton: 'Check Job Status',
      downloadExportButton: 'Download Signed File',
      asyncJobLabel: 'Background Export Job',
      rowsLabel: 'Rows',
      printTitle: 'Voucher Card Printing & QR',
      printSubtitle:
        'Render A4 grid or 80mm thermal voucher sheets with QR codes and SHA-256 verification.',
      batchIdLabel: 'Batch ID',
      templateLabel: 'Print Template',
      templateA4: 'Standard Grid A4',
      templateThermal: 'Thermal 80mm',
      templateCompact: 'Compact Card',
      generatePrintSheetButton: 'Generate Print Sheet',
      invalidBatchId: 'Please enter a valid positive Batch ID.',
      anomaliesTitle: 'Operations Anomaly & Hold Visibility',
      anomaliesSubtitle:
        'Neutral visibility into held entitlements pending manual finance review; automatic payout release is disabled.',
      anomalyPolicyNotice:
        'An operational flag is neutral evidence for review, not proof of fraud.',
      loadAnomaliesButton: 'Load Anomaly Holds',
      activeHoldsLabel: 'Active Holds',
      heldAmountLabel: 'Held Partner Amount',
      flaggedSignalsLabel: 'Flagged Accounting Signals',
      emptyAnomalies: 'No anomaly holds found within your scope.',
      discoveryTitle: 'Active Participating Partner Networks',
      discoverySubtitle:
        'Search approved active partner networks available for unified roaming without exposing private records.',
      discoverySearchPlaceholder: 'Search by network name or location...',
      discoverySearchButton: 'Search Networks',
      discoveryEmpty: 'Click "Search Networks" to load active participating networks.',
      colTitle: 'Title',
      colCategory: 'Category',
      colStatus: 'Status',
      colPartner: 'Partner',
      colReason: 'Reason Code',
      colHeldAmount: 'Held Amount',
      authRequired: 'Please sign in first to perform this action.',
      requestFailed: 'Unable to complete server request.',
      agentAllocatedStock: 'Allocated Stock',
      agentSoldVouchers: 'Sold Vouchers',
      agentGrossSales: 'Gross Sales',
      agentCommission: 'Agent Commission',
      agentBatchCol: 'Batch / Allocation',
      agentVoucherIdCol: 'Voucher ID',
      agentSaleRefCol: 'Sale Ref',
      agentGrossCol: 'Gross',
      agentEmptyInventory: 'No assigned vouchers',
      agentSellButton: 'Record external sale',
    },
  },
};
