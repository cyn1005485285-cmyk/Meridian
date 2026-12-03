<?php

namespace Database\Seeders;

use App\Support\Permissions;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 同步权限点；内置角色只在第一次创建时写入初始权限，之后以管理员在页面上的调整为准。
 * 系统管理员每次都同步为全部权限。
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (Permissions::keys() as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (array_keys(Permissions::ROLES) as $roleName) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
            if (! $role) {
                $role = Role::create(['name' => $roleName, 'guard_name' => 'web']);
                $role->syncPermissions(Permissions::forRole($roleName));
            } elseif ($roleName === Permissions::ROLE_ADMIN) {
                $role->syncPermissions(Permissions::keys());
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
