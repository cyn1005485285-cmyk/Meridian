<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\DataScope;
use App\Services\Stock\StockView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 库存（需求说明 v1.14 3.7，权限 inventory.view）：当前库存列表和 SKU 详情里的库存两块，都按仓库授权（DataScope）。 */
class StockController extends Controller
{
    /**
     * 库存页列表：warehouse_ids 选仓库（默认全部授权仓库）、q 搜公司 SKU 或主 SKU、only_stock 只看有库存（默认是）。
     * 当前库存 = 每个 SKU 最近一次导入覆盖后的值（D-库存覆盖）。不按店铺筛选（D-库存筛选）。
     */
    public function index(Request $request, StockView $view): JsonResponse
    {
        $request->validate(['warehouse_ids' => 'nullable|array', 'warehouse_ids.*' => 'integer', 'q' => 'nullable|string|max:100']);

        return response()->json($view->list(
            DataScope::for($request->user()),
            $this->warehouseIds($request),
            (string) $request->input('q', ''),
            $request->boolean('only_stock', true),
        ));
    }

    /**
     * SKU 详情（3.14）里的「各仓可售」「库存变更记录」：sku 必须已建档；warehouse_ids 是库存页上选中的仓库。
     * 点组装分件按整套显示（set_sku）。
     */
    public function detail(Request $request, StockView $view): JsonResponse
    {
        $request->validate(['sku' => 'required|string|max:100', 'warehouse_ids' => 'nullable|array', 'warehouse_ids.*' => 'integer']);
        $product = Product::query()->where('sku', $request->input('sku'))->firstOrFail();

        return response()->json($view->detail(DataScope::for($request->user()), $product, $this->warehouseIds($request)));
    }

    /**
     * 请求里选中的仓库 ID；没选时为 null（= 全部授权仓库）。
     *
     * @return array<int, int>|null
     */
    private function warehouseIds(Request $request): ?array
    {
        return array_values(array_filter(array_map('intval', (array) $request->input('warehouse_ids', [])))) ?: null;
    }
}
