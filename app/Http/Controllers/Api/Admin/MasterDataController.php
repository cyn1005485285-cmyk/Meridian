<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShipLine;
use App\Models\ShipWarehouseLabel;
use App\Models\Store;
use App\Models\StoreLabel;
use App\Models\Warehouse;
use App\Services\Audit;
use App\Support\Normalize;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 店铺与平台标签、仓库、发货表仓库写法。
 * 改了店铺计单规则、标签或仓库写法后，已入库的行要运行 `php artisan meridian:recompute-lines` 重新计算。
 */
class MasterDataController extends Controller
{
    /** 店铺列表（含各店铺的平台写法），按排序号、ID 排。 */
    public function stores(): JsonResponse
    {
        return response()->json(Store::query()->with('labels:id,store_id,label,line_type')->orderBy('sort')->orderBy('id')->get());
    }

    /**
     * 新建或修改店铺（权限点 admin.master）。新建时自动把店铺编码登记为它的第一个平台写法。
     * 修改了计单规则、且这个店铺已有发货行时，返回 needs_recompute = true，提示管理员运行 meridian:recompute-lines 重算。
     */
    public function saveStore(Request $request, ?Store $store = null): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', Rule::unique('stores', 'code')->ignore($store?->id)],
            'name' => 'required|string|max:100',
            'platform' => 'nullable|string|max:60',
            'currency' => 'required|string|size:3|exists:currencies,code',
            'order_rule' => ['required', Rule::in([Store::RULE_STRIP_CX, Store::RULE_LAST_DASH])],
            'is_active' => 'sometimes|boolean',
            'sort' => 'sometimes|integer|min:0',
        ], [], ['code' => '店铺编码', 'name' => '名称', 'order_rule' => '计单规则']);
        $isNew = ! $store;
        $store ??= new Store;
        $ruleChanged = $store->exists && $store->order_rule !== $data['order_rule'];
        $store->fill($data)->save();
        if ($isNew) {
            $this->assertLabelFree($data['code']);
            $store->labels()->create(['label' => $data['code'], 'label_norm' => Normalize::key($data['code']), 'line_type' => 'normal']);
        }
        Audit::log($isNew ? '新建店铺' : '修改店铺', $store->code, json_encode($data, JSON_UNESCAPED_UNICODE));

        return response()->json(['store' => $store->load('labels'), 'needs_recompute' => $ruleChanged && ShipLine::query()->where('store_id', $store->id)->exists()]);
    }

    /** 给店铺加一个平台写法（发货表「平台」列的写法），并指定这个写法的行类别（正常、补发、送测）。写法不区分大小写和多余空格，不能和别的店铺重复。 */
    public function addLabel(Request $request, Store $store): JsonResponse
    {
        $data = $request->validate([
            'label' => 'required|string|max:100',
            'line_type' => ['required', Rule::in([ShipLine::TYPE_NORMAL, ShipLine::TYPE_REISSUE, ShipLine::TYPE_SAMPLE])],
        ], [], ['label' => '平台写法']);
        $this->assertLabelFree($data['label']);
        $label = $store->labels()->create(['label' => Normalize::squish($data['label']), 'label_norm' => Normalize::key($data['label']), 'line_type' => $data['line_type']]);
        Audit::log('添加平台写法', $store->code, $label->label.'（'.(ShipLine::TYPE_NAMES[$label->line_type] ?? $label->line_type).'）');

        return response()->json($label, 201);
    }

    /** 删除店铺的一个平台写法；每个店铺至少要留一个。 */
    public function deleteLabel(StoreLabel $label): JsonResponse
    {
        if ($label->store->labels()->count() <= 1) {
            throw ValidationException::withMessages(['label' => '店铺至少要保留一个写法']);
        }
        Audit::log('删除平台写法', $label->store->code, $label->label);
        $label->delete();

        return response()->json(['ok' => true]);
    }

    /** 仓库列表（库存表里的各仓），按排序号、ID 排。 */
    public function warehouses(): JsonResponse
    {
        return response()->json(Warehouse::query()->orderBy('sort')->orderBy('id')->get());
    }

    /** 新建或修改仓库：名称、类型（海外仓 / 平台仓）、库存表表头的其他写法、三方仓编码（预留）等。 */
    public function saveWarehouse(Request $request, ?Warehouse $warehouse = null): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('warehouses', 'name')->ignore($warehouse?->id)],
            'kind' => 'required|in:overseas,platform',
            'header_aliases' => 'nullable|array', 'header_aliases.*' => 'string|max:60',
            'external_code' => 'nullable|string|max:100',
            'is_active' => 'sometimes|boolean',
            'sort' => 'sometimes|integer|min:0',
        ], [], ['name' => '仓库名称', 'kind' => '类型']);
        $warehouse ??= new Warehouse;
        $warehouse->fill($data)->save();
        Audit::log('保存仓库', $warehouse->name, json_encode($data, JSON_UNESCAPED_UNICODE));

        return response()->json($warehouse);
    }

    /** 发货表「仓库」列的写法登记表（v0.1.0 的做法；v1 起不再对照 Sheet2，恢复导入时按需求说明当前确认版本调整）。 */
    public function shipWarehouses(): JsonResponse
    {
        return response()->json(ShipWarehouseLabel::query()->orderBy('warehouse_name')->orderBy('label')->get());
    }

    /** 新建或修改一个发货表仓库写法：规范名称、是否真实发货。写法不区分大小写和多余空格，不能重复。 */
    public function saveShipWarehouse(Request $request, ?ShipWarehouseLabel $label = null): JsonResponse
    {
        $data = $request->validate([
            'label' => 'required|string|max:100',
            'warehouse_name' => 'required|string|max:60',
            'is_real' => 'required|boolean',
        ], [], ['label' => '发货表写法', 'warehouse_name' => '规范名称']);
        $norm = Normalize::key($data['label']);
        if (ShipWarehouseLabel::query()->where('label_norm', $norm)->when($label, fn ($q) => $q->whereKeyNot($label->id))->exists()) {
            throw ValidationException::withMessages(['label' => '这个写法已经登记过']);
        }
        $label ??= new ShipWarehouseLabel;
        $label->fill(['label' => Normalize::squish($data['label']), 'label_norm' => $norm, 'warehouse_name' => $data['warehouse_name'], 'is_real' => $data['is_real']])->save();
        Audit::log('保存发货仓写法', $label->label, $label->warehouse_name.($label->is_real ? '' : '（非真实发货）'));

        return response()->json($label);
    }

    /** 删除一个发货表仓库写法。 */
    public function deleteShipWarehouse(ShipWarehouseLabel $label): JsonResponse
    {
        Audit::log('删除发货仓写法', $label->label);
        $label->delete();

        return response()->json(['ok' => true]);
    }

    /** 检查平台写法还没被任何店铺用过（按归一后的写法比较），用过就报 422。 */
    private function assertLabelFree(string $label): void
    {
        if (StoreLabel::query()->where('label_norm', Normalize::key($label))->exists()) {
            throw ValidationException::withMessages(['label' => "写法「{$label}」已经属于某个店铺"]);
        }
    }
}
