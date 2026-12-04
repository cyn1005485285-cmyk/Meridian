<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit;
use App\Services\Import\ImportProblem;
use App\Services\Import\SpreadsheetReader;
use App\Support\Permissions;
use Illuminate\Console\Command;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * 武汉员工按名册一次性建账号（需求说明 v1.4 3.12「武汉员工名册建号」，D-名册建号）。
 *
 * - 名册列：序号、职位、姓名、部门、企业邮箱（按表头找列）。账号 = 企业邮箱，姓名 = 名册姓名，分公司 = 武汉。
 * - 按职位定角色（不按部门）；名册里出现下面没列的职位就报错停下，一个账号都不建。
 * - 统一初始密码由用户指定，首次登录必须修改。密码从 --password-file 指向的本机文件（MERIDIAN_INITIAL_PASSWORD=…）
 *   或环境变量 MERIDIAN_INITIAL_PASSWORD 读入，不在命令行明文传入，也不显示。
 * - 销售运营、物流、财务不授权店铺和仓库，由管理员逐人分配；系统管理员给全部店铺、全部仓库（自己不能改自己的授权）。
 * - 已存在的账号跳过、不覆盖；admin 不动。每建一个记一条操作日志。
 * - 输出只有行号、序号和人数，不显示姓名和邮箱。
 */
class CreateRosterUsers extends Command
{
    protected $signature = 'meridian:create-roster-users
        {file : 名册 .xlsx 文件}
        {--password-file= : 存放统一初始密码的本机文件，内容为 MERIDIAN_INITIAL_PASSWORD=…}
        {--dry-run : 只检查名册、显示会建哪些，不写数据库}';

    protected $description = '按员工名册一次性建账号（账号 = 企业邮箱，按职位定角色）';

    /** 职位 => 角色（用户 12-03 确认，D-名册建号） */
    public const ROLE_BY_POSITION = [
        '运营' => '销售运营',
        '运营助理' => '销售运营',
        '物流' => '物流',
        '财务' => '财务',
        '财务助理' => '财务',
        '程序员' => Permissions::ROLE_ADMIN,
    ];

    /** 不建账号的职位 */
    public const SKIPPED_POSITIONS = ['美工', '人事', '人事主管', '技术'];

    public const BRANCH = '武汉';

    /**
     * 按名册建账号：读名册（有问题就一个都不建）→ 检查需要的角色都已存在 → 跳过已存在的账号
     * → --dry-run 只显示统计 → 读统一初始密码 → 在一个事务里逐个建账号、记操作日志。
     */
    public function handle(): int
    {
        try {
            $people = $this->readRoster((string) $this->argument('file'));
        } catch (ImportProblem $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach (array_unique(array_column($people, 'role')) as $role) {
            if (! Role::query()->where('name', $role)->where('guard_name', 'web')->exists()) {
                $this->error("系统里没有角色「{$role}」，请先执行 php artisan db:seed --class=PermissionSeeder");

                return self::FAILURE;
            }
        }

        $existing = User::query()->whereIn('username', array_column($people, 'username'))->pluck('username')
            ->map(fn ($u) => mb_strtolower($u))->all();
        $toCreate = array_values(array_filter($people, fn ($p) => ! in_array(mb_strtolower($p['username']), $existing, true)));
        foreach ($people as $p) {
            if (in_array(mb_strtolower($p['username']), $existing, true)) {
                $this->line("第 {$p['row']} 行（序号 {$p['seq']}）：账号已存在，跳过");
            }
        }

        if ($this->option('dry-run')) {
            $this->summary($toCreate, count($people) - count($toCreate), '将新建');
            $this->info('只做了检查（--dry-run），没有写数据库。');

            return self::SUCCESS;
        }
        if ($toCreate === []) {
            $this->info('没有需要新建的账号。');

            return self::SUCCESS;
        }

        $password = $this->password();
        if ($password === null) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($toCreate, $password) {
            foreach ($toCreate as $p) {
                $isAdmin = $p['role'] === Permissions::ROLE_ADMIN;
                $user = User::query()->create([
                    'username' => $p['username'], 'name' => $p['name'], 'branch' => self::BRANCH,
                    'password' => $password, 'is_active' => true, 'must_change_password' => true,
                    'all_stores' => $isAdmin, 'all_warehouses' => $isAdmin,
                ]);
                $user->syncRoles([$p['role']]);
                Audit::log('名册建号', $user->username,
                    "角色：{$p['role']}；分公司：".self::BRANCH.'；店铺：'.($isAdmin ? '全部' : '无').'；仓库：'.($isAdmin ? '全部' : '无'));
            }
        });
        $this->summary($toCreate, count($people) - count($toCreate), '已新建');
        $this->info('首次登录必须修改初始密码。销售运营、物流、财务的店铺和仓库请在「用户管理」里逐人分配。');

        return self::SUCCESS;
    }

    /**
     * 读名册，返回要建账号的人。名册有问题（缺列、未知职位、邮箱不合规、重复）时抛 ImportProblem，一个都不建。
     *
     * @return array<int, array{row: int, seq: string, username: string, name: string, role: string}>
     */
    private function readRoster(string $file): array
    {
        if (! is_file($file)) {
            throw new ImportProblem("找不到名册文件：{$file}");
        }
        $rows = iterator_to_array((new SpreadsheetReader($file))->rows(), false);
        $sheet = $rows[0]['sheet'] ?? null;
        $rows = array_values(array_filter($rows, fn ($r) => $r['sheet'] === $sheet)); // 只读第一个工作表
        $header = array_map(fn ($v) => trim((string) $v), array_shift($rows)['values'] ?? []);
        $col = [];
        foreach (['序号', '职位', '姓名', '企业邮箱'] as $need) {
            $i = array_search($need, $header, true);
            if ($i === false) {
                throw new ImportProblem("名册第一行没有「{$need}」列（需要：序号、职位、姓名、部门、企业邮箱）");
            }
            $col[$need] = $i;
        }

        $people = [];
        $problems = [];
        $seen = [];
        foreach ($rows as $r) {
            $v = $r['values'];
            $get = fn (string $k) => trim((string) ($v[$col[$k]] ?? ''));
            $position = $get('职位');
            $where = "第 {$r['row']} 行（序号 {$get('序号')}）";
            if (in_array($position, self::SKIPPED_POSITIONS, true)) {
                continue;
            }
            if (! array_key_exists($position, self::ROLE_BY_POSITION)) {
                $problems[] = "{$where}：职位「{$position}」没有约定对应的角色，请先确认";

                continue;
            }
            $email = $get('企业邮箱');
            $name = $get('姓名');
            if ($email === '' || ! preg_match('/^[A-Za-z0-9_.@\-]+$/', $email) || mb_strlen($email) > 50) {
                $problems[] = "{$where}：企业邮箱为空或不符合账号规则（字母、数字和 _ . - @，最多 50 字）";

                continue;
            }
            if ($name === '' || mb_strlen($name) > 50) {
                $problems[] = "{$where}：姓名为空或超过 50 字";

                continue;
            }
            if (isset($seen[mb_strtolower($email)])) {
                $problems[] = "{$where}：企业邮箱和第 {$seen[mb_strtolower($email)]} 行重复";

                continue;
            }
            $seen[mb_strtolower($email)] = $r['row'];
            $people[] = ['row' => $r['row'], 'seq' => $get('序号'), 'username' => $email, 'name' => $name, 'role' => self::ROLE_BY_POSITION[$position]];
        }
        if ($problems !== []) {
            throw new ImportProblem("名册有问题，没有建任何账号：\n".implode("\n", $problems));
        }

        return $people;
    }

    /** 统一初始密码：先看 --password-file，再看环境变量；不在屏幕上显示 */
    private function password(): ?string
    {
        $password = null;
        $file = $this->option('password-file');
        if ($file) {
            if (! is_readable($file)) {
                $this->error("读不到密码文件：{$file}");

                return null;
            }
            foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
                if (preg_match('/^\s*MERIDIAN_INITIAL_PASSWORD\s*=\s*(.+?)\s*$/', $line, $m)) {
                    $password = $m[1];
                }
            }
        } else {
            $password = Env::get('MERIDIAN_INITIAL_PASSWORD');
        }
        if ($password === null || $password === '') {
            $this->error('没有读到统一初始密码：请用 --password-file 指向本机密码文件（MERIDIAN_INITIAL_PASSWORD=…），或设置环境变量 MERIDIAN_INITIAL_PASSWORD');

            return null;
        }
        if (mb_strlen($password) < 8 || ! preg_match('/[A-Za-z]/', $password) || ! preg_match('/\d/', $password)) {
            $this->error('统一初始密码不符合规则：至少 8 位，同时包含字母和数字');

            return null;
        }

        return $password;
    }

    /**
     * 输出一行统计：新建（或将新建）几个账号、各角色几个、已存在跳过几个。不显示姓名和邮箱。
     *
     * @param  array<int, array{role: string}>  $people
     */
    private function summary(array $people, int $skipped, string $verb): void
    {
        $byRole = array_count_values(array_column($people, 'role'));
        $parts = array_map(fn ($role, $n) => "{$role} {$n}", array_keys($byRole), $byRole);
        $this->info("{$verb} ".count($people).' 个账号（'.(implode('、', $parts) ?: '无')."），已存在跳过 {$skipped} 个。");
    }
}
