<?php

namespace Tests\Feature;

use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** 权限点和内置角色初始权限按需求说明 2.1（v1 起；v1.6 新增 products.launch_date） */
class PermissionCatalogV1Test extends TestCase
{
    public function test_catalog_matches_v1(): void
    {
        $this->assertCount(22, Permissions::keys());
        foreach (['orders.delete', 'sales.export', 'products.purchase_price', 'products.launch_date'] as $new) {
            $this->assertContains($new, Permissions::keys());
        }
        $this->assertNotContains('batches.revoke_all', Permissions::keys());
        $this->assertNotContains('admin.roles', Permissions::keys());
        $this->assertStringNotContainsString('姓名', Permissions::ALL['orders.customer'][1]);
    }

    public function test_fresh_install_gets_v1_role_defaults(): void
    {
        foreach (Permissions::ROLES as $name => $perms) {
            if ($name === Permissions::ROLE_ADMIN) {
                continue;
            }
            $this->assertEqualsCanonicalizing($perms, Role::findByName($name)->permissions->pluck('name')->all(), $name);
        }
        $this->assertEqualsCanonicalizing(Permissions::keys(), Role::findByName(Permissions::ROLE_ADMIN)->permissions->pluck('name')->all());
    }

    public function test_upgrade_adds_v1_defaults_and_keeps_admin_adjustments(): void
    {
        // 模拟升级前的库：内置角色是旧的初始权限，管理员还给销售运营多勾了 admin.fx、去掉了 dashboard.view
        $old = [
            '销售运营' => ['import.shipping', 'orders.view', 'sales.view', 'inventory.view', 'products.view', 'admin.fx'],
            '物流' => ['import.inventory', 'inventory.view', 'orders.view', 'sales.view', 'products.view'],
            '财务' => ['orders.view', 'orders.amount', 'orders.fill_amount', 'admin.fx', 'orders.export'],
        ];
        Permission::findOrCreate('batches.revoke_all', 'web');
        foreach ($old as $name => $perms) {
            Role::findByName($name)->syncPermissions($perms);
        }
        Role::findByName('财务')->givePermissionTo('batches.revoke_all');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // 部署时执行 migrate --seed：先跑迁移，再跑 seed
        (require database_path('migrations/2026_12_03_200000_apply_v1_permission_defaults.php'))->up();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $perms = fn (string $n) => Role::findByName($n)->permissions->pluck('name')->all();
        $this->assertEqualsCanonicalizing([...$old['销售运营'], 'orders.customer', 'sales.export'], $perms('销售运营'));
        $this->assertEqualsCanonicalizing([...$old['物流'], 'orders.customer', 'sales.export', 'products.manage'], $perms('物流'));
        $this->assertEqualsCanonicalizing([...$old['财务'], 'orders.customer', 'products.view', 'products.purchase_price'], $perms('财务'));
        $this->assertNull(Permission::query()->where('name', 'batches.revoke_all')->first());
    }

    public function test_launch_date_defaults_v1_6(): void
    {
        $this->assertSame(['商品', '修改上架日期（只能改这一个字段）'], Permissions::ALL['products.launch_date']);
        $has = fn (string $n) => Role::findByName($n)->hasPermissionTo('products.launch_date');
        foreach ([Permissions::ROLE_ADMIN, '销售运营', '物流'] as $n) {
            $this->assertTrue($has($n), $n);
        }
        foreach (['财务', '只读'] as $n) {
            $this->assertFalse($has($n), $n);
        }
    }

    public function test_upgrade_from_v0_6_adds_launch_date_and_keeps_admin_adjustments(): void
    {
        // 模拟 v0.6.0 的库：还没有 products.launch_date；管理员给物流去掉了 sales.export，给财务多勾了 products.manage
        Permission::query()->where('name', 'products.launch_date')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::findByName('物流')->revokePermissionTo('sales.export');
        Role::findByName('财务')->givePermissionTo('products.manage');
        $before = fn (string $n) => Role::findByName($n)->permissions->pluck('name')->all();
        $old = ['销售运营' => $before('销售运营'), '物流' => $before('物流'), '财务' => $before('财务'), '只读' => $before('只读')];

        // 部署时执行 migrate --seed：先跑迁移，再跑 seed
        (require database_path('migrations/2026_12_04_100000_add_launch_date_permission.php'))->up();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $perms = fn (string $n) => Role::findByName($n)->permissions->pluck('name')->all();
        $this->assertEqualsCanonicalizing([...$old['销售运营'], 'products.launch_date'], $perms('销售运营'));
        $this->assertEqualsCanonicalizing([...$old['物流'], 'products.launch_date'], $perms('物流'));
        $this->assertNotContains('sales.export', $perms('物流'));
        $this->assertEqualsCanonicalizing($old['财务'], $perms('财务'));
        $this->assertEqualsCanonicalizing($old['只读'], $perms('只读'));
        $this->assertContains('products.launch_date', $perms(Permissions::ROLE_ADMIN));

        // 再执行一次不重复、不报错
        (require database_path('migrations/2026_12_04_100000_add_launch_date_permission.php'))->up();
        $this->assertCount(1, array_keys($perms('销售运营'), 'products.launch_date'));
    }
}
