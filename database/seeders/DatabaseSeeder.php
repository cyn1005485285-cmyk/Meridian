<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** 初始化：权限与内置角色、店铺与标签、仓库、发货表仓库写法、币种。可以重复运行，不会覆盖已改过的数据。 */
class DatabaseSeeder extends Seeder
{
    /** php artisan db:seed（或 migrate --seed）的入口：先同步权限点和内置角色，再补初始主数据。 */
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            MasterDataSeeder::class,
        ]);
    }
}
