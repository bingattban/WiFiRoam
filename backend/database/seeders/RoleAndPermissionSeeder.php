<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoleAndPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['slug' => 'super_admin', 'name_en' => 'Super Admin', 'name_ar' => 'المدير الأعلى', 'requires_mfa' => true],
            ['slug' => 'general_manager', 'name_en' => 'General Manager', 'name_ar' => 'المدير العام', 'requires_mfa' => true],
            ['slug' => 'finance_admin', 'name_en' => 'Finance Admin', 'name_ar' => 'مدير المالية', 'requires_mfa' => true],
            ['slug' => 'network_ops', 'name_en' => 'Network Operations', 'name_ar' => 'عمليات الشبكات', 'requires_mfa' => true],
            ['slug' => 'support_agent', 'name_en' => 'Support Agent', 'name_ar' => 'الدعم الفني', 'requires_mfa' => true],
            ['slug' => 'partner_owner', 'name_en' => 'Partner Owner', 'name_ar' => 'مالك الشبكة الشريكة', 'requires_mfa' => true],
            ['slug' => 'partner_operator', 'name_en' => 'Partner Operator', 'name_ar' => 'مشغل الشبكة الشريكة', 'requires_mfa' => false],
            ['slug' => 'sales_agent', 'name_en' => 'Sales Agent', 'name_ar' => 'وكيل المبيعات', 'requires_mfa' => false],
            ['slug' => 'customer_account', 'name_en' => 'Customer Account', 'name_ar' => 'حساب عميل اختياري', 'requires_mfa' => false],
        ];

        $now = now('UTC');
        foreach ($roles as $role) {
            DB::table('roles')->updateOrInsert(
                ['slug' => $role['slug']],
                array_merge($role, ['created_at' => $now, 'updated_at' => $now])
            );
        }

        $settings = [
            'default_currency' => 'YER',
            'accounting_timezone' => 'Asia/Aden',
            'time_only_and_open_plan_enabled' => false,
            'promotional_campaigns_enabled' => false,
        ];

        foreach ($settings as $key => $value) {
            DB::table('system_settings')->insertOrIgnore([
                'key' => $key,
                'value_json' => json_encode($value),
                'updated_at_utc' => $now,
            ]);
        }
    }
}
