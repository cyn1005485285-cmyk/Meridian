<?php

namespace App\Services;

use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Collection;

/**
 * 数据范围：订单按店铺授权，库存按仓库授权。
 * 所有订单、动销、库存查询都要经过这里过滤，不要在控制器里自己拼条件。
 */
class DataScope
{
    /** @var array<int, int>|null */
    private ?array $storeIds = null;

    /** @var array<int, int>|null */
    private ?array $warehouseIds = null;

    /** 为某个用户建数据范围；店铺、仓库 ID 第一次用到时才查库，之后缓存在对象里。 */
    public function __construct(private readonly User $user) {}

    /** 为某个用户建数据范围（DataScope::for($user) 的写法更好读）。 */
    public static function for(User $user): self
    {
        return new self($user);
    }

    /** 这个数据范围属于哪个用户。 */
    public function user(): User
    {
        return $this->user;
    }

    /**
     * 本人能看的店铺 ID：「全部店铺」时是所有店铺（含以后新增的），否则是授权的店铺。
     *
     * @return array<int, int>
     */
    public function storeIds(): array
    {
        return $this->storeIds ??= $this->user->all_stores
            ? Store::query()->orderBy('id')->pluck('id')->all()
            : $this->user->stores()->orderBy('stores.id')->pluck('stores.id')->all();
    }

    /**
     * 本人能看的仓库 ID：「全部仓库」时是所有仓库（含以后新增的），否则是授权的仓库。
     *
     * @return array<int, int>
     */
    public function warehouseIds(): array
    {
        return $this->warehouseIds ??= $this->user->all_warehouses
            ? Warehouse::query()->orderBy('id')->pluck('id')->all()
            : $this->user->warehouses()->orderBy('warehouses.id')->pluck('warehouses.id')->all();
    }

    /** 某个店铺在不在本人的授权范围内。 */
    public function canStore(int $storeId): bool
    {
        return in_array($storeId, $this->storeIds(), true);
    }

    /**
     * 按店铺过滤。传入 $storeIds 时取与授权范围的交集。
     *
     * @param  array<int, int>|null  $storeIds
     */
    public function applyStores(QueryBuilder $query, string $column = 'store_id', ?array $storeIds = null): QueryBuilder
    {
        $ids = $this->storeIds();
        if ($storeIds) {
            $ids = array_values(array_intersect($ids, array_map('intval', $storeIds)));
        }

        return $query->whereIn($column, $ids ?: [0]);
    }

    /**
     * 当前用户可见的仓库，按库存表列顺序。
     *
     * @param  array<int, int>|null  $warehouseIds
     * @return Collection<int, Warehouse>
     */
    public function warehouses(?array $warehouseIds = null, ?string $kind = null)
    {
        $ids = $this->warehouseIds();
        if ($warehouseIds) {
            $ids = array_values(array_intersect($ids, array_map('intval', $warehouseIds)));
        }

        return Warehouse::query()
            ->whereIn('id', $ids ?: [0])
            ->when($kind, fn ($q) => $q->where('kind', $kind))
            ->orderBy('sort')->orderBy('id')
            ->get();
    }
}
