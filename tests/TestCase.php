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

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected string $seeder = DatabaseSeeder::class;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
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

    /** @param array<int, string> $skus */
    protected function makeProducts(array $skus): void
    {
        foreach ($skus as $sku) {
            Product::query()->firstOrCreate(['sku' => $sku], ['status' => '在售']);
        }
    }
}
