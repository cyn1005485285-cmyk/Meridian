<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Support\XlsxFixture;
use Tests\TestCase;

/**
 * 名册建号（需求说明 v1.4 3.12「武汉员工名册建号」）和账号允许「@」。
 * 名册在测试里现场生成，姓名、邮箱、密码全部是虚构的。
 */
class RosterUsersTest extends TestCase
{
    private const HEADER = ['序号', '职位', '姓名', '部门', '企业邮箱'];

    private const TEST_PASSWORD = 'Fixture2026pw';

    /**
     * 用给定的行生成一份虚构的员工名册（表头和真实名册一样）。
     *
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function roster(array $rows): string
    {
        return XlsxFixture::upload(['Sheet1' => [self::HEADER, ...$rows]], 'roster.xlsx')->getRealPath();
    }

    /** 在临时目录生成一个统一初始密码文件（MERIDIAN_INITIAL_PASSWORD=…）。 */
    private function passwordFile(string $password = self::TEST_PASSWORD): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pw');
        file_put_contents($path, "# 测试用\nMERIDIAN_INITIAL_PASSWORD={$password}\n");

        return $path;
    }

    /**
     * 一份虚构名册：覆盖各职位（含不建账号的职位）、邮箱带首尾空格、部门和职位不一致等情况。
     *
     * @return array<int, array<int, mixed>>
     */
    private function sampleRows(): array
    {
        return [
            [1, '运营', '测试运营甲', '运营部', 'op.a@example.com'],
            [2, '运营助理', '测试运营乙', '运营部', ' op.b@example.com '],
            [3, '物流', '测试物流', '财务部', 'wl.a@example.com'], // 部门写财务部也按职位算物流
            [4, '财务', '测试财务', '财务部', 'cw.a@example.com'],
            [5, '财务助理', '测试财务助理', '财务部', 'cw.b@example.com'],
            [6, '程序员', '测试管理员', '技术部', 'dev.a@example.com'],
            [7, '美工', '测试美工', '设计部', 'mg.a@example.com'],
            [8, '人事', '测试人事', '人事部', 'hr.a@example.com'],
            [9, '人事主管', '测试人事主管', '人事部', 'hr.b@example.com'],
            [10, '技术', '测试技术', '技术部', 'js.a@example.com'],
        ];
    }

    /** 按职位定角色建账号：账号是企业邮箱、分公司武汉、首次登录必须改密码；只有系统管理员给全部店铺和仓库；每个账号记一条操作日志；能用邮箱登录。 */
    public function test_creates_accounts_by_position_with_rules(): void
    {
        $before = User::query()->count();
        $this->artisan('meridian:create-roster-users', ['file' => $this->roster($this->sampleRows()), '--password-file' => $this->passwordFile()])
            ->expectsOutputToContain('已新建 6 个账号')
            ->assertSuccessful();

        $this->assertSame($before + 6, User::query()->count());
        $created = User::query()->with('roles')->where('branch', '武汉')->get()->keyBy('username');
        $this->assertSame(['销售运营'], $created['op.a@example.com']->getRoleNames()->all());
        $this->assertSame(['销售运营'], $created['op.b@example.com']->getRoleNames()->all()); // 邮箱首尾空格已去掉
        $this->assertSame(['物流'], $created['wl.a@example.com']->getRoleNames()->all());
        $this->assertSame(['财务'], $created['cw.b@example.com']->getRoleNames()->all());
        $this->assertSame(['系统管理员'], $created['dev.a@example.com']->getRoleNames()->all());
        foreach (['mg.a@example.com', 'hr.a@example.com', 'hr.b@example.com', 'js.a@example.com'] as $skipped) {
            $this->assertNull(User::query()->where('username', $skipped)->first());
        }

        foreach ($created as $u) {
            $this->assertTrue($u->must_change_password);
            $this->assertTrue($u->is_active);
            $this->assertTrue(Hash::check(self::TEST_PASSWORD, $u->password));
            $isAdmin = $u->username === 'dev.a@example.com';
            $this->assertSame($isAdmin, $u->all_stores, $u->username);
            $this->assertSame($isAdmin, $u->all_warehouses, $u->username);
            $this->assertSame(0, $u->stores()->count());
            $this->assertSame(0, $u->warehouses()->count());
        }
        $this->assertSame('测试物流', $created['wl.a@example.com']->name);
        $this->assertSame(6, AuditLog::query()->where('action', '名册建号')->count());

        // 用邮箱和统一初始密码登录，登录后先改密码
        $this->postJson('/api/auth/login', ['username' => 'op.a@example.com', 'password' => self::TEST_PASSWORD])
            ->assertOk()->assertJsonPath('must_change_password', true);
    }

    /** 已存在的账号跳过、不覆盖原来的角色和密码；全部已存在时提示没有需要新建的。 */
    public function test_existing_accounts_are_skipped_and_not_overwritten(): void
    {
        $existing = $this->makeUser(['只读'], null, null, 'op.a@example.com');
        $this->artisan('meridian:create-roster-users', ['file' => $this->roster($this->sampleRows()), '--password-file' => $this->passwordFile()])
            ->expectsOutputToContain('第 2 行（序号 1）：账号已存在，跳过')
            ->expectsOutputToContain('已新建 5 个账号')
            ->assertSuccessful();
        $existing->refresh();
        $this->assertSame(['只读'], $existing->getRoleNames()->all());
        $this->assertFalse(Hash::check(self::TEST_PASSWORD, $existing->password));

        // 再跑一次：全部已存在，不新建
        $this->artisan('meridian:create-roster-users', ['file' => $this->roster($this->sampleRows()), '--password-file' => $this->passwordFile()])
            ->expectsOutputToContain('没有需要新建的账号')
            ->assertSuccessful();
    }

    /** 名册里有没约定的职位、不合规的邮箱或重复的邮箱（不分大小写）时，报出问题行，一个账号都不建。 */
    public function test_unknown_position_or_bad_email_stops_without_creating_anyone(): void
    {
        $before = User::query()->count();
        $rows = $this->sampleRows();
        $rows[] = [11, '客服', '测试客服', '客服部', 'kf.a@example.com'];
        $this->artisan('meridian:create-roster-users', ['file' => $this->roster($rows), '--password-file' => $this->passwordFile()])
            ->expectsOutputToContain('职位「客服」没有约定对应的角色')
            ->assertFailed();

        $rows = $this->sampleRows();
        $rows[0][4] = '测试 邮箱@example.com';
        $rows[] = [12, '运营', '测试重复', '运营部', 'WL.A@example.com'];
        $this->artisan('meridian:create-roster-users', ['file' => $this->roster($rows), '--password-file' => $this->passwordFile()])
            ->expectsOutputToContain('企业邮箱为空或不符合账号规则')
            ->expectsOutputToContain('企业邮箱和第 4 行重复')
            ->assertFailed();
        $this->assertSame($before, User::query()->count());
    }

    /** 没给统一初始密码、或密码不符合规则时不建账号；--dry-run 只显示统计、不写库。 */
    public function test_password_must_be_given_and_follow_rules(): void
    {
        $before = User::query()->count();
        $file = $this->roster($this->sampleRows());
        $this->artisan('meridian:create-roster-users', ['file' => $file])
            ->expectsOutputToContain('没有读到统一初始密码')->assertFailed();
        $this->artisan('meridian:create-roster-users', ['file' => $file, '--password-file' => $this->passwordFile('onlyletters')])
            ->expectsOutputToContain('不符合规则')->assertFailed();
        $this->artisan('meridian:create-roster-users', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('将新建 6 个账号')->expectsOutputToContain('没有写数据库')->assertSuccessful();
        $this->assertSame($before, User::query()->count());
    }

    /** 用户管理里新建账号也可以用邮箱；空格、中文、超过 50 字的账号被拒；只差大小写算同一个账号。 */
    public function test_account_may_be_an_email_when_created_in_user_management(): void
    {
        $this->actingAs($this->makeUser());
        $this->postJson('/api/admin/users', ['username' => 'he.yy@example.com', 'name' => '何运营', 'roles' => ['销售运营']])->assertCreated();
        $this->postJson('/api/admin/users', ['username' => 'he yy', 'name' => '空格'])
            ->assertStatus(422)->assertJsonPath('errors.username.0', '账号只能用字母、数字和 _ . - @');
        $this->postJson('/api/admin/users', ['username' => '中文账号', 'name' => '中文'])->assertStatus(422);
        $this->postJson('/api/admin/users', ['username' => str_repeat('a', 46).'@x.co', 'name' => '过长'])->assertStatus(422);
        // 只差大小写也算同一个账号（库的排序规则不区分大小写），登录时大小写也不影响
        $this->postJson('/api/admin/users', ['username' => 'HE.YY@Example.com', 'name' => '大小写'])
            ->assertStatus(422)->assertJsonPath('errors.username.0', '账号已存在。');
    }
}
