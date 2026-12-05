<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** 创建系统管理员，生成随机初始密码（首次登录必须修改） */
class CreateAdmin extends Command
{
    protected $signature = 'meridian:create-admin
        {username=admin : 登录账号}
        {--name=系统管理员 : 姓名}
        {--save-to= : 把初始密码追加写入这个文件（不在屏幕上显示）}';

    protected $description = '创建系统管理员账号并生成初始密码';

    /**
     * 建系统管理员账号：账号已存在就报错退出；生成 14 位随机初始密码，给全部店铺、全部仓库授权，首次登录必须修改。
     * 指定 --save-to 时把密码追加写进那个本机文件、屏幕上不显示；不指定时只在屏幕上显示这一次。
     */
    public function handle(): int
    {
        $username = (string) $this->argument('username');
        if (User::query()->where('username', $username)->exists()) {
            $this->error("账号 {$username} 已存在。需要重置密码请在系统里操作，或换一个账号名。");

            return self::FAILURE;
        }
        $password = Str::password(14, symbols: false);
        $user = User::query()->create([
            'username' => $username,
            'name' => (string) $this->option('name'),
            'password' => $password,
            'is_active' => true,
            'must_change_password' => true,
            'all_stores' => true,
            'all_warehouses' => true,
        ]);
        $user->assignRole(Permissions::ROLE_ADMIN);

        $file = $this->option('save-to');
        if ($file) {
            file_put_contents($file, sprintf("\n[系统管理员账号]\n账号：%s\n初始密码：%s（首次登录后必须修改）\n创建时间：%s\n",
                $username, $password, now()->format('Y-m-d H:i')), FILE_APPEND);
            $this->info("管理员 {$username} 已创建，初始密码已写入 {$file}");
        } else {
            $this->info("管理员 {$username} 已创建。");
            $this->line("初始密码：{$password}");
            $this->warn('请立即记下这个密码，它只显示这一次；首次登录后必须修改。');
        }

        return self::SUCCESS;
    }
}
