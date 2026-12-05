<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** 用户、角色管理的保护规则（测试第一批反馈 B-1、B-2、B-3、B-6，以及 Q-A：系统管理员账号和角色的保护） */
class UserAdminRulesTest extends TestCase
{
    /** 建一个只有「用户管理」权限的自定义角色「账号管理员」，以及拥有这个角色的测试用户。 */
    private function accountAdmin(): User
    {
        $role = Role::create(['name' => '账号管理员', 'guard_name' => 'web']);
        $role->syncPermissions(['admin.users']);

        return $this->makeUser(['账号管理员'], null, null, 'qa_useradmin');
    }

    /** 不是系统管理员的人不能编辑、停用系统管理员的账号，也不能重置其密码（403）。 */
    public function test_non_admin_cannot_edit_deactivate_or_reset_an_admin(): void
    {
        $admin = $this->makeUser(['系统管理员'], null, null, 'only_admin');
        $this->actingAs($this->accountAdmin());
        $msg = '只有系统管理员才能修改系统管理员的账号';

        // 编辑弹窗、「停用」按钮、去掉管理员角色、只改姓名，都要被拦
        $this->putJson("/api/admin/users/{$admin->id}", ['name' => 'x', 'roles' => ['系统管理员'], 'is_active' => false])
            ->assertForbidden()->assertJsonPath('message', $msg);
        $this->putJson("/api/admin/users/{$admin->id}", ['is_active' => false])->assertForbidden();
        $this->putJson("/api/admin/users/{$admin->id}", ['roles' => ['只读']])->assertForbidden();
        $this->putJson("/api/admin/users/{$admin->id}", ['name' => '改名'])->assertForbidden();
        $this->postJson("/api/admin/users/{$admin->id}/reset-password")
            ->assertForbidden()->assertJsonPath('message', '只有系统管理员才能重置系统管理员的密码');

        $admin->refresh();
        $this->assertTrue($admin->is_active);
        $this->assertSame('only_admin', $admin->name);
        $this->assertTrue($admin->hasRole('系统管理员'));
    }

    /** 只有系统管理员能分配「系统管理员」角色；非管理员拿到的角色选项里也没有它。 */
    public function test_only_admin_can_assign_the_admin_role(): void
    {
        $ops = $this->makeUser(['只读'], null, null, 'qa_ops2');
        $this->actingAs($this->accountAdmin());
        $msg = '只有系统管理员才能分配「系统管理员」角色';

        $this->postJson('/api/admin/users', ['username' => 'qa_new_admin', 'name' => '新管理员', 'roles' => ['系统管理员']])
            ->assertForbidden()->assertJsonPath('message', $msg);
        $this->assertNull(User::query()->where('username', 'qa_new_admin')->first());
        $this->putJson("/api/admin/users/{$ops->id}", ['roles' => ['只读', '系统管理员']])
            ->assertForbidden()->assertJsonPath('message', $msg);
        $this->assertFalse($ops->fresh()->hasRole('系统管理员'));
        // 非管理员拿到的角色选项里没有「系统管理员」（v1.1 3.12），提交时接口拦截
        $this->assertNotContains('系统管理员', $this->getJson('/api/admin/users/options')->assertOk()->json('roles'));

        // 普通账号照常管理
        $this->putJson("/api/admin/users/{$ops->id}", ['roles' => ['销售运营']])->assertOk();
        $this->postJson("/api/admin/users/{$ops->id}/reset-password")->assertOk();
        $this->postJson('/api/admin/users', ['username' => 'qa_new_ops', 'name' => '新运营', 'roles' => ['销售运营']])->assertCreated();

        // 系统管理员可以分配
        $this->actingAs($this->makeUser(['系统管理员'], null, null, 'qa_admin'));
        $this->assertContains('系统管理员', $this->getJson('/api/admin/users/options')->json('roles'));
        $this->putJson("/api/admin/users/{$ops->id}", ['roles' => ['系统管理员']])->assertOk();
        $this->assertTrue($ops->fresh()->hasRole('系统管理员'));
    }

    /** 任何人都不能改自己的角色、数据授权和分公司，只能改姓名；原样提交不算修改。 */
    public function test_nobody_can_change_own_roles_or_data_scope(): void
    {
        $store = Store::query()->orderBy('id')->first();
        $other = Store::query()->orderBy('id')->skip(1)->first();
        $self = $this->accountAdmin();
        $self->forceFill(['all_stores' => false, 'branch' => '深圳'])->save();
        $self->stores()->sync([$store->id]);
        $this->actingAs($self);
        $msg = '不能修改自己的角色、数据授权和分公司，只能改姓名；请让其他管理员操作';

        $this->putJson("/api/admin/users/{$self->id}", ['branch' => '武汉'])->assertStatus(422)->assertJsonPath('errors.branch.0', $msg);
        $this->putJson("/api/admin/users/{$self->id}", ['branch' => null])->assertStatus(422);
        $this->assertSame('深圳', $self->fresh()->branch);
        $this->putJson("/api/admin/users/{$self->id}", ['roles' => ['账号管理员', '只读']])
            ->assertStatus(422)->assertJsonPath('errors.roles.0', $msg);
        $this->putJson("/api/admin/users/{$self->id}", ['all_stores' => true])->assertStatus(422)->assertJsonPath('errors.all_stores.0', $msg);
        $this->putJson("/api/admin/users/{$self->id}", ['store_ids' => [$store->id, $other->id]])->assertStatus(422);
        $this->putJson("/api/admin/users/{$self->id}", ['all_warehouses' => false])->assertStatus(422);
        $this->putJson("/api/admin/users/{$self->id}", ['warehouse_ids' => [Warehouse::query()->value('id')]])->assertStatus(422);
        $this->assertEqualsCanonicalizing([$store->id], $self->stores()->pluck('stores.id')->all());

        // 只改姓名，或带着原样的分公司、角色和授权一起提交，都可以
        $this->putJson("/api/admin/users/{$self->id}", ['name' => '改过的名字'])->assertOk();
        $this->putJson("/api/admin/users/{$self->id}", ['name' => '再改一次', 'branch' => '深圳', 'roles' => ['账号管理员'], 'all_stores' => false,
            'store_ids' => [$store->id], 'all_warehouses' => true, 'warehouse_ids' => []])->assertOk();
        $this->assertSame('再改一次', $self->fresh()->name);
        // 别人的分公司照常能改
        $ops = $this->makeUser(['只读'], null, null, 'qa_ops3');
        $this->putJson("/api/admin/users/{$ops->id}", ['branch' => '武汉'])->assertOk();
        $this->assertSame('武汉', $ops->fresh()->branch);

        // 系统管理员也不能改自己
        $admin = $this->makeUser(['系统管理员'], null, null, 'qa_admin_self');
        $this->actingAs($admin);
        $this->putJson("/api/admin/users/{$admin->id}", ['roles' => ['只读']])->assertStatus(422)->assertJsonPath('errors.roles.0', $msg);
        $this->putJson("/api/admin/users/{$admin->id}", ['all_warehouses' => false])->assertStatus(422);
        $this->putJson("/api/admin/users/{$admin->id}", ['is_active' => false])
            ->assertStatus(422)->assertJsonPath('errors.is_active.0', '不能停用自己的账号');
        $this->assertTrue($admin->fresh()->hasRole('系统管理员'));
    }

    /** 只剩一个启用的系统管理员时，仍然可以重新启用被停用的管理员。 */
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

    /** 表单校验失败的提示是中文。 */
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

    /** 内置角色不能改名；自定义角色改名后原来的权限不变，操作日志里改名和权限写在一条里。 */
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
