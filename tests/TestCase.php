<?php

namespace Tests;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Permissions;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

/**
 * 所有测试的基类：每个测试都在空库上跑完整的 seed（权限、角色、店铺、仓库等），结束后回滚（RefreshDatabase）。
 * 测试数据一律现场生成、只用虚构内容，不用真实表格里的客户资料。
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected string $seeder = DatabaseSeeder::class;

    /** 每个测试开始前把本地文件存储换成假的，上传的文件不会写进真实目录。 */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * 建一个测试用户：指定角色，店铺编码、仓库名称传 null 表示全部授权；密码固定、不需要改密码。
     *
     * @param  array<int, string>  $roles
     * @param  array<int, string>|null  $storeCodes  null 表示全部店铺
     * @param  array<int, string>|null  $warehouseNames  null 表示全部仓库
     */
    protected function makeUser(array $roles = [Permissions::ROLE_ADMIN], ?array $storeCodes = null, ?array $warehouseNames = null, string $username = 'tester'): User
    {
        $user = User::query()->create([
            'username' => $username, 'name' => $username, 'password' => 'Passw0rd!', 'is_active' => true,
            'must_change_password' => false, 'all_stores' => $storeCodes === null, 'all_warehouses' => $warehouseNames === null,
        ]);
        $user->syncRoles($roles);
        if ($storeCodes !== null) {
            $user->stores()->sync(Store::query()->whereIn('code', $storeCodes)->pluck('id'));
        }
        if ($warehouseNames !== null) {
            $user->warehouses()->sync(Warehouse::query()->whereIn('name', $warehouseNames)->pluck('id'));
        }

        return $user;
    }

    /**
     * 把这些 SKU 建进商品清单（状态「在售」），导入测试要求 SKU 先建档。
     *
     * @param  array<int, string>  $skus
     */
    protected function makeProducts(array $skus): void
    {
        foreach ($skus as $sku) {
            Product::query()->firstOrCreate(['sku' => $sku], ['status' => '在售']);
        }
    }
}
