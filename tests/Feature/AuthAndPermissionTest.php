<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Permissions;
use Spatie\Permission\Models\Role;
use Tests\Support\XlsxFixture;
use Tests\TestCase;

/** 登录、账号锁定、首次改密、数据范围和功能权限的接口测试（需求说明 3.9～3.12）。 */
class AuthAndPermissionTest extends TestCase
{
    /** 连续输错密码：前几次只提示「账号或密码错误」（账号不存在时一样），到上限时提示已锁定；首次登录必须先改密码才能用其他接口。 */
    public function test_login_lockout_and_must_change_password(): void
    {
        $u = $this->makeUser(['只读'], null, null, 'ro1');
        $u->forceFill(['must_change_password' => true])->save();

        // 前 4 次：不区分账号和密码、不显示剩余次数；账号不存在时提示一样（需求说明 v1.1 3.9）
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/auth/login', ['username' => 'ro1', 'password' => 'wrong'])->assertStatus(422)
                ->assertJsonPath('errors.username.0', '账号或密码错误');
        }
        $this->postJson('/api/auth/login', ['username' => 'nobody', 'password' => 'wrong'])->assertStatus(422)
            ->assertJsonPath('errors.username.0', '账号或密码错误');
        // 第 5 次：直接提示已锁定
        $this->postJson('/api/auth/login', ['username' => 'ro1', 'password' => 'wrong'])->assertStatus(422)
            ->assertJsonPath('errors.username.0', fn ($m) => str_starts_with($m, '密码错误次数过多，账号已锁定到 '));
        $this->postJson('/api/auth/login', ['username' => 'ro1', 'password' => 'Passw0rd!'])
            ->assertStatus(422)->assertJsonPath('errors.username.0', fn ($m) => str_contains($m, '锁定'));

        $u->forceFill(['locked_until' => null])->save();
        $this->postJson('/api/auth/login', ['username' => 'ro1', 'password' => 'Passw0rd!'])->assertOk()->assertJsonPath('must_change_password', true);
        $this->getJson('/api/meta')->assertForbidden()->assertJsonPath('reason', 'must_change_password');
        $this->postJson('/api/auth/password', ['current_password' => 'Passw0rd!', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123'])->assertOk();
        $this->getJson('/api/meta')->assertOk();
    }

    /** 当前用户信息里列出可见的店铺编码和仓库名称（欢迎页用）；授权「全部」时不列。 */
    public function test_profile_lists_visible_stores_and_warehouses_for_welcome_page(): void
    {
        $this->actingAs($this->makeUser([], ['OS-MR'], ['一诺美西'], 'nobody1'));
        $this->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('roles', [])->assertJsonPath('stores', ['OS-MR'])->assertJsonPath('warehouses', ['一诺美西']);

        $this->actingAs($this->makeUser(['只读'], null, null, 'all1'));
        $this->getJson('/api/auth/me')->assertJsonPath('all_stores', true)->assertJsonPath('stores', [])->assertJsonPath('warehouses', []);
    }

    /** 没登录的请求返回 401；账号被停用后，原来的登录也立即失效。 */
    public function test_guest_and_inactive_user_are_rejected(): void
    {
        $this->getJson('/api/meta')->assertUnauthorized();
        $u = $this->makeUser(['只读'], null, null, 'ro2');
        $u->forceFill(['is_active' => false])->save();
        $this->actingAs($u)->getJson('/api/meta')->assertUnauthorized();
    }

    /** 只授权部分店铺的用户只看得到这些店铺的订单；没有客户资料权限时客户名打码，没有金额权限时不返回单价和成本；没有导出、用户管理权限时 403；财务能看金额、不能看看板。 */
    public function test_store_scope_and_masking(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $res = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => XlsxFixture::upload(['12.1' => [XlsxFixture::SHIP_HEADER,
            XlsxFixture::ship(['label' => 'OS-MR', 'order' => 'A-1', 'name' => 'Alice Example', 'price' => 30]),
            XlsxFixture::ship(['label' => 'HD-MR', 'order' => 'B-1', 'name' => 'Bob Example', 'price' => 40]),
        ]])]);
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();

        // 只读、只授权 OS-MR：看不到 HD-MR；看不到金额；客户名打码
        $this->actingAs($this->makeUser(['只读'], ['OS-MR'], null, 'ro3'));
        $list = $this->getJson('/api/orders')->assertOk();
        $this->assertSame(['A-1'], array_column($list->json('data'), 'order_no'));
        $this->assertSame('A***', $list->json('data.0.customer_name'));
        $this->assertArrayNotHasKey('unit_price', $list->json('data.0'));
        $this->getJson('/api/orders/export')->assertForbidden();
        $this->getJson('/api/admin/users')->assertForbidden();

        // 财务：能看金额、补录，不能看看板
        $this->actingAs($this->makeUser(['财务'], null, null, 'fin1'));
        $this->assertEquals(30, $this->getJson('/api/orders?q=A-1')->json('data.0.unit_price'));
        $this->getJson('/api/dashboard')->assertForbidden();
    }

    /** 系统管理员新建用户时返回一次性初始密码、要求首次改密；能查看和修改内置角色的权限，内置角色不能删除；用户表单的选项里有全部店铺、仓库和角色。 */
    public function test_admin_manages_users_and_roles(): void
    {
        $this->actingAs($this->makeUser());
        $res = $this->postJson('/api/admin/users', ['username' => 'wh.op', 'name' => '武汉运营', 'branch' => '武汉',
            'roles' => ['销售运营'], 'store_ids' => [1, 2]])->assertCreated();
        $this->assertNotEmpty($res->json('initial_password'));
        $this->assertTrue(User::query()->where('username', 'wh.op')->first()->must_change_password);

        $roles = $this->getJson('/api/admin/roles')->assertOk();
        $this->assertContains('财务', array_column($roles->json('roles'), 'name'));
        $finance = collect($roles->json('roles'))->firstWhere('name', '财务');
        $this->assertEqualsCanonicalizing(Permissions::ROLES['财务'], $finance['permissions']);
        $this->putJson('/api/admin/roles/'.$finance['id'], ['permissions' => ['orders.view']])->assertOk();
        $this->deleteJson('/api/admin/roles/'.$finance['id'])->assertStatus(422);

        $opts = $this->getJson('/api/admin/users/options')->assertOk();
        $this->assertCount(25, $opts->json('stores'));
        $this->assertCount(11, $opts->json('warehouses'));
        $this->assertContains('财务', $opts->json('roles'));
    }

    /** 管理员不能停用自己、不能去掉自己的管理员角色；「系统管理员」角色固定拥有全部权限，不能修改；重置别人的密码后要求对方首次登录改密。 */
    public function test_last_admin_cannot_be_removed_and_admin_role_is_fixed(): void
    {
        $me = $this->makeUser();
        $this->actingAs($me);
        $this->putJson("/api/admin/users/{$me->id}", ['is_active' => false])->assertStatus(422);
        $this->putJson("/api/admin/users/{$me->id}", ['roles' => ['只读']])->assertStatus(422);
        $adminRole = Role::findByName('系统管理员');
        $this->putJson("/api/admin/roles/{$adminRole->id}", ['permissions' => []])->assertStatus(422);

        $other = $this->makeUser(['只读'], null, null, 'ro9');
        $res = $this->postJson("/api/admin/users/{$other->id}/reset-password")->assertOk();
        $this->assertNotEmpty($res->json('initial_password'));
        $this->assertTrue($other->fresh()->must_change_password);
    }

    /** 没有用户管理权限的人调用户和角色接口都返回 403。 */
    public function test_non_admin_cannot_manage_users_or_roles(): void
    {
        $this->actingAs($this->makeUser(['销售运营'], ['OS-MR'], [], 'op9'));
        $this->getJson('/api/admin/users')->assertForbidden();
        $this->getJson('/api/admin/users/options')->assertForbidden();
        $this->getJson('/api/admin/roles')->assertForbidden();
        $this->postJson('/api/admin/roles', ['name' => 'x'])->assertForbidden();
    }
}
