<?php

namespace Tests\Feature;

use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** 角色与权限只有系统管理员能查看和修改（用户 2026-12-03 确认），admin.roles 不再是可分配的权限点 */
class RolesAdminOnlyTest extends TestCase
{
    /** 就算给自定义角色勾上全部权限点，不是系统管理员也打不开「角色与权限」（接口 403）。 */
    public function test_non_admin_with_every_permission_still_cannot_open_roles(): void
    {
        $role = Role::create(['name' => '全能运营', 'guard_name' => 'web']);
        $role->syncPermissions(Permissions::keys());
        $this->actingAs($this->makeUser(['全能运营'], null, null, 'qa_allperm'));
        $ops = Role::findByName('销售运营');
        $msg = '只有系统管理员才能查看和修改角色与权限';

        $this->getJson('/api/admin/roles')->assertForbidden()->assertJsonPath('message', $msg);
        $this->postJson('/api/admin/roles', ['name' => '新角色'])->assertForbidden();
        $this->putJson("/api/admin/roles/{$ops->id}", ['permissions' => ['orders.view']])->assertForbidden();
        $this->putJson("/api/admin/roles/{$role->id}", ['permissions' => ['admin.users']])->assertForbidden();
        $this->deleteJson("/api/admin/roles/{$role->id}")->assertForbidden();
        $this->assertNull(Role::query()->where('name', '新角色')->first());
        // 用户管理里分配角色用的名单（users/options）照常能取；roles/options 已去掉
        $this->getJson('/api/admin/users/options')->assertOk();
        $this->getJson('/api/admin/roles/options')->assertMethodNotAllowed();

        $this->actingAs($this->makeUser(['系统管理员'], null, null, 'qa_admin'));
        $this->getJson('/api/admin/roles')->assertOk();
    }

    /** 「角色与权限」(admin.roles) 不再是权限点：不能分配给角色，提交时给出中文提示。 */
    public function test_admin_roles_is_no_longer_a_permission_point(): void
    {
        $this->assertNotContains('admin.roles', Permissions::keys());
        $this->actingAs($this->makeUser());
        $ops = Role::findByName('销售运营');
        $errors = $this->putJson("/api/admin/roles/{$ops->id}", ['permissions' => ['orders.view', 'admin.roles']])
            ->assertStatus(422)->json('errors');
        $this->assertSame('「admin.roles」不是可以分配给角色的权限点（「角色与权限」只有系统管理员能用，不能分配）', $errors['permissions.1'][0]);
        $groups = collect($this->getJson('/api/admin/roles')->assertOk()->json());
        $this->assertStringNotContainsString('admin.roles', json_encode($groups->all()));

        // 旧库里已经勾上的 admin.roles：重新 seed 后从库里和各角色上去掉
        Permission::findOrCreate('admin.roles', 'web');
        $ops->givePermissionTo('admin.roles');
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertNull(Permission::query()->where('name', 'admin.roles')->first());
        $this->assertNotContains('admin.roles', $ops->fresh()->permissions->pluck('name')->all());
    }
}
