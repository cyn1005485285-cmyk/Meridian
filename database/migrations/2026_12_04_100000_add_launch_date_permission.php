<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 需求说明 v1.6 2.1 新增权限点 products.launch_date「修改上架日期」，默认给系统管理员、销售运营、物流（知识库 03 #47）。
 * 新库由 PermissionSeeder 按初始权限创建角色；已经在用的库在这里给销售运营、物流补上。
 * 只加不减；系统管理员由 PermissionSeeder 每次同步为全部权限。
 */
return new class extends Migration
{
    private const ROLES = ['销售运营', '物流'];

    /** 给已在用的库里的销售运营、物流补上「修改上架日期」（角色不存在就跳过）。 */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::ROLES as $roleName) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
            if (! $role) {
                continue; // 新库：角色由 PermissionSeeder 创建
            }
            $role->givePermissionTo(Permission::findOrCreate('products.launch_date', 'web'));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** 不回退：这是数据调整，回退会去掉管理员之后可能确认过的勾选。 */
    public function down(): void
    {
        // 数据调整，不回退：回退会去掉管理员之后可能确认过的勾选
    }
};
