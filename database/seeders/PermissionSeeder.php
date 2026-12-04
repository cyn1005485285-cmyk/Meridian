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
 * 清单里已经去掉的权限点（如 admin.roles）从库里删除，各角色上的勾选一并去掉。
 */
class PermissionSeeder extends Seeder
{
    /**
     * 同步权限点：清单里有的建好，清单里去掉的从库里删掉（各角色上的勾选一并去掉）；
     * 内置角色不存在时按初始权限创建，已存在的不动（以管理员在页面上的调整为准）；系统管理员每次都同步为全部权限点。
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (Permissions::keys() as $name) {
            Permission::findOrCreate($name, 'web');
        }
        Permission::query()->where('guard_name', 'web')->whereNotIn('name', Permissions::keys())->get()
            ->each(fn (Permission $p) => $p->delete());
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
