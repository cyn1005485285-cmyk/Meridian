<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** 用户、角色管理的保护规则（测试第一批反馈 B-1、B-2、B-3、B-6） */
class UserAdminRulesTest extends TestCase
{
    private function accountAdmin(): User
    {
        $role = Role::create(['name' => '账号管理员', 'guard_name' => 'web']);
        $role->syncPermissions(['admin.users']);

        return $this->makeUser(['账号管理员'], null, null, 'qa_useradmin');
    }

    public function test_cannot_deactivate_the_only_active_admin_via_edit_form(): void
    {
        $admin = $this->makeUser(['系统管理员'], null, null, 'only_admin');
        $this->actingAs($this->accountAdmin());

        // 编辑弹窗：带着角色一起提交，只关掉「启用」
        $this->putJson("/api/admin/users/{$admin->id}", ['name' => 'x', 'roles' => ['系统管理员'], 'is_active' => false])
            ->assertStatus(422)->assertJsonPath('errors.is_active.0', '至少要保留一个启用的系统管理员');
        // 「停用」按钮：只带 is_active
        $this->putJson("/api/admin/users/{$admin->id}", ['is_active' => false])->assertStatus(422);
        // 去掉管理员角色
        $this->putJson("/api/admin/users/{$admin->id}", ['roles' => ['只读']])
            ->assertStatus(422)->assertJsonPath('errors.roles.0', '至少要保留一个启用的系统管理员');
        $this->assertTrue($admin->fresh()->is_active);
    }

    public function test_can_reactivate_a_deactivated_admin_when_only_one_active(): void
    {
        $me = $this->makeUser(['系统管理员'], null, null, 'admin1');
        $other = $this->makeUser(['系统管理员'], null, null, 'admin2');
        $this->actingAs($me);
        $this->putJson("/api/admin/users/{$other->id}", ['is_active' => false])->assertOk();
        // 只剩一个启用的管理员时，「启用」按钮（只带 is_active）也能重新启用
        $this->putJson("/api/admin/users/{$other->id}", ['is_active' => true])->assertOk();
        $this->assertTrue($other->fresh()->is_active);
        // 有两个启用的管理员时，可以停用其中一个、也可以去掉角色
        $this->putJson("/api/admin/users/{$other->id}", ['roles' => ['只读']])->assertOk();
    }

    public function test_validation_messages_are_chinese(): void
    {
        $this->actingAs($this->makeUser());
        $this->makeUser(['只读'], null, null, 'qa_ops1');
        $this->postJson('/api/admin/users', ['username' => 'qa_ops1', 'name' => '重复'])
            ->assertStatus(422)->assertJsonPath('errors.username.0', '账号已存在。');
        $res = $this->postJson('/api/admin/users', ['username' => 'new1', 'name' => '新', 'roles' => ['不存在的角色']])->assertStatus(422);
        $this->assertStringNotContainsString('validation.', json_encode($res->json('errors'), JSON_UNESCAPED_UNICODE));

        $u = $this->makeUser(['只读'], null, null, 'pw1');
        $this->actingAs($u);
        $this->postJson('/api/auth/password', ['current_password' => 'Passw0rd!', 'password' => 'Passw0rd!', 'password_confirmation' => 'Passw0rd!'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', '新密码不能与当前密码相同。');
        $this->postJson('/api/auth/password', ['current_password' => 'Passw0rd!', 'password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', '新密码至少要包含一个数字。');
    }

    public function test_builtin_role_cannot_be_renamed_and_rename_keeps_permissions(): void
    {
        $this->actingAs($this->makeUser());
        $ops = Role::findByName('销售运营');
        $this->putJson("/api/admin/roles/{$ops->id}", ['name' => '运营改名'])
            ->assertStatus(422)->assertJsonPath('errors.name.0', '内置角色不能改名');
        $this->assertSame('销售运营', $ops->fresh()->name);

        $custom = Role::create(['name' => '深圳物流主管', 'guard_name' => 'web']);
        $custom->syncPermissions(['inventory.view', 'import.inventory']);
        $this->putJson("/api/admin/roles/{$custom->id}", ['name' => '深圳物流组长'])->assertOk();
        $custom->refresh();
        $this->assertSame('深圳物流组长', $custom->name);
        $this->assertSame('改名：深圳物流主管 → 深圳物流组长', AuditLog::query()->latest('id')->value('detail'));
        $this->assertEqualsCanonicalizing(['inventory.view', 'import.inventory'], $custom->permissions->pluck('name')->all());
    }
}
