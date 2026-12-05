<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 需求说明「已确认 v1」2.1 调整了内置角色的初始权限。
 * 新库由 PermissionSeeder 按新的初始权限创建角色；已经在用的库（只在角色第一次创建时写过初始权限）
 * 在这里补上 v1 新增给内置角色的权限。只加不减：管理员在页面上做过的调整保留。
 * 清单里去掉的权限点（batches.revoke_all 等）由 PermissionSeeder 删除。
 */
return new class extends Migration
{
    /** @var array<string, array<int, string>> v1 相对原来的初始权限新增的部分 */
    private const ADDED = [
        '销售运营' => ['orders.customer', 'sales.export'],
        '物流' => ['orders.customer', 'sales.export', 'products.manage'],
        '财务' => ['orders.customer', 'products.view', 'products.purchase_price'],
    ];

    /** 给已在用的库里的内置角色补上 v1 新增的默认权限（角色不存在就跳过）。 */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::ADDED as $roleName => $perms) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
            if (! $role) {
                continue; // 新库：角色由 PermissionSeeder 按 v1 初始权限创建
            }
            foreach ($perms as $perm) {
                $role->givePermissionTo(Permission::findOrCreate($perm, 'web'));
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** 不回退：这是数据调整，回退会去掉管理员之后可能确认过的勾选。 */
    public function down(): void
    {
        // 数据调整，不回退：回退会去掉管理员之后可能确认过的勾选
    }
};
