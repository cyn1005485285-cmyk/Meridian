<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RecordChange;
use App\Models\ShipLine;
use App\Services\Analytics\Fx;
use App\Services\Audit;
use App\Services\DataScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 订单与出库明细（按店铺授权；客户资料、金额按权限显示） */
class OrderController extends Controller
{
    private const EXPORT_MAX = 200000;

    /**
     * 订单与出库明细列表（第二批页面）：按筛选条件分页，并给出合计行数、件数和订单数（只数正常行）。
     * 客户资料、金额按 orders.customer、orders.amount 权限决定返回不返回。
     */
    public function index(Request $request, Fx $fx): JsonResponse
    {
        $user = $request->user();
        $query = $this->filtered($request);
        $totals = (clone $query)->toBase()
            ->selectRaw('COUNT(*) lines_count, COALESCE(SUM(qty),0) qty, COUNT(DISTINCT CASE WHEN line_type = ? THEN CONCAT(store_id, "|", order_key) END) orders', [ShipLine::TYPE_NORMAL])
            ->first();
        $page = $query->with('store:id,code')->orderByDesc('order_date')->orderByDesc('id')
            ->paginate(min(200, max(10, (int) $request->input('per_page', 50))));

        $canCustomer = $user->can('orders.customer');
        $canAmount = $user->can('orders.amount');

        return response()->json([
            'totals' => ['lines' => (int) $totals->lines_count, 'qty' => (int) $totals->qty, 'orders' => (int) $totals->orders],
            'data' => collect($page->items())->map(fn (ShipLine $l) => $this->present($l, $canCustomer, $canAmount, $fx)),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'can' => ['customer' => $canCustomer, 'amount' => $canAmount],
        ]);
    }

    /** 一行出库明细的详情：店铺不在授权范围内 403；有 orders.customer 才带地址电话；附带这一行被导入覆盖、手工补录的历史。 */
    public function show(Request $request, ShipLine $line, Fx $fx): JsonResponse
    {
        $user = $request->user();
        abort_unless(DataScope::for($user)->canStore($line->store_id), 403, '没有这个店铺的权限');
        $data = $this->present($line->load('store:id,code'), $user->can('orders.customer'), $user->can('orders.amount'), $fx);
        if ($user->can('orders.customer')) {
            $data['contact'] = $line->contact?->only(['address1', 'address2', 'city', 'state', 'zip', 'phone']);
        }
        $data['history'] = RecordChange::query()->where('entity', 'ship_line')->where('entity_id', $line->id)
            ->orderBy('id')->get(['batch_id', 'user_id', 'action', 'created_at'])
            ->map(fn ($c) => ['batch_id' => $c->batch_id, 'action' => $c->action === 'manual_fill' ? '手工补录' : '导入覆盖',
                'at' => $c->created_at?->format('Y-m-d H:i')]);

        return response()->json($data);
    }

    /**
     * 按当前筛选导出 xlsx（权限点 orders.export），单次最多 EXPORT_MAX 行，超过就提示缩小日期范围。
     * 分块读库、边读边写，避免一次把几十万行读进内存。没有权限的列不导出。
     */
    public function export(Request $request, Fx $fx): StreamedResponse
    {
        $user = $request->user();
        $query = $this->filtered($request);
        $count = (clone $query)->count();
        if ($count > self::EXPORT_MAX) {
            throw ValidationException::withMessages(['from' => "超过 {$count} 行，单次最多导出 ".self::EXPORT_MAX.' 行，请缩小日期范围']);
        }
        $canCustomer = $user->can('orders.customer');
        $canAmount = $user->can('orders.amount');
        Audit::log('导出订单', null, "{$count} 行；".json_encode($request->only(['from', 'to', 'store_ids', 'sku', 'q', 'line_type']), JSON_UNESCAPED_UNICODE));

        $headers = ['店铺', '平台原文', '类别', '订单日期', '日期附注', '订单号', '母单号', '物流单号', '平台SKU', '公司SKU', '数量', '海外仓', '标记', '发货日期'];
        if ($canCustomer) {
            array_push($headers, '客户名称', '地址', '地址2', '城市', '州', '邮编', '电话');
        }
        if ($canAmount) {
            array_push($headers, '币种', '单价', '单价待补录', '成本', '成本缺项', '金额(USD)');
        }

        return response()->streamDownload(function () use ($query, $headers, $canCustomer, $canAmount, $fx) {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues($headers));
            $query->with(['store:id,code', 'contact'])->orderBy('order_date')->orderBy('id')
                ->chunk(2000, function ($lines) use ($writer, $canCustomer, $canAmount, $fx) {
                    foreach ($lines as $l) {
                        $row = [$l->store?->code, $l->label_raw, ShipLine::TYPE_NAMES[$l->line_type] ?? $l->line_type,
                            $l->order_date->format('Y-m-d'), $l->order_date_note, $l->order_no, $l->parent_no, $l->tracking_no,
                            $l->platform_sku, $l->sku, $l->qty, $l->wh_raw, $l->mark, $l->ship_date_raw];
                        if ($canCustomer) {
                            $c = $l->contact;
                            array_push($row, $l->customer_name, $c?->address1, $c?->address2, $c?->city, $c?->state, $c?->zip, $c?->phone);
                        }
                        if ($canAmount) {
                            array_push($row, $l->currency, $l->unit_price, $l->price_missing ? '是' : '', $l->unit_cost, $l->cost_missing ? '是' : '',
                                $fx->toUsd($l->unit_price * $l->qty, $l->currency, $l->order_date->format('Y-m-d')));
                        }
                        $writer->addRow(Row::fromValues($row));
                    }
                });
            $writer->close();
        }, '订单出库明细_'.now()->format('Ymd_His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** 待补录：单价为空（存 0）或成本为空的行 */
    public function pending(Request $request, Fx $fx): JsonResponse
    {
        $request->merge(['missing' => $request->input('missing', 'price')]);
        $query = $this->filtered($request);
        $page = $query->with('store:id,code')->orderByDesc('order_date')->orderByDesc('id')
            ->paginate(min(200, max(10, (int) $request->input('per_page', 50))));
        $user = $request->user();

        return response()->json([
            'data' => collect($page->items())->map(fn (ShipLine $l) => $this->present($l, $user->can('orders.customer'), true, $fx)),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ]);
    }

    /**
     * 补录一行的单价或成本（权限点 orders.fill_amount）：填了哪项就改哪项并去掉「待补录」标记，
     * 修改前后的值记进 record_changes 和操作日志。店铺不在授权范围内 403。
     */
    public function fillAmounts(Request $request, ShipLine $line, Fx $fx): JsonResponse
    {
        $user = $request->user();
        abort_unless(DataScope::for($user)->canStore($line->store_id), 403, '没有这个店铺的权限');
        $data = $request->validate([
            'unit_price' => 'nullable|numeric|min:0|max:9999999',
            'unit_cost' => 'nullable|numeric|min:0|max:9999999',
        ], [], ['unit_price' => '单价', 'unit_cost' => '成本']);
        $changes = [];
        if ($request->filled('unit_price')) {
            $changes['unit_price'] = round((float) $data['unit_price'], 4);
            $changes['price_missing'] = false;
        }
        if ($request->filled('unit_cost')) {
            $changes['unit_cost'] = round((float) $data['unit_cost'], 4);
            $changes['cost_missing'] = false;
        }
        if (! $changes) {
            throw ValidationException::withMessages(['unit_price' => '请填写单价或成本']);
        }
        $before = $line->only(array_keys($changes));
        $line->forceFill($changes + ['manual_updated_at' => now(), 'manual_updated_by' => $user->id])->save();
        RecordChange::query()->create(['user_id' => $user->id, 'entity' => 'ship_line', 'entity_id' => $line->id,
            'action' => 'manual_fill', 'before' => $before, 'after' => $changes]);
        Audit::log('补录单价成本', $line->order_no, json_encode(['before' => $before, 'after' => $changes], JSON_UNESCAPED_UNICODE));

        return response()->json($this->present($line->load('store:id,code'), $user->can('orders.customer'), true, $fx));
    }

    /**
     * 订单查询的公共筛选：先经 DataScope 限定授权店铺，再按日期、SKU、行类别、关键字、待补录、导入批次筛选。
     * 关键字可搜单号、母单号、物流单号、平台 SKU；有 orders.customer 的人还能搜客户名。
     *
     * @return Builder<ShipLine>
     */
    private function filtered(Request $request): Builder
    {
        $scope = DataScope::for($request->user());
        $q = ShipLine::query();
        $scope->applyStores($q->getQuery(), 'ship_lines.store_id', array_filter((array) $request->input('store_ids', [])));
        if ($v = $request->input('from')) {
            $q->where('order_date', '>=', $v);
        }
        if ($v = $request->input('to')) {
            $q->where('order_date', '<=', $v);
        }
        if ($v = trim((string) $request->input('sku'))) {
            $q->where('sku', $v);
        }
        if ($v = $request->input('line_type')) {
            $q->whereIn('line_type', (array) $v);
        }
        if ($v = trim((string) $request->input('q'))) {
            $q->where(function ($w) use ($v, $request) {
                $w->where('order_no', 'like', $v.'%')->orWhere('parent_no', $v)->orWhere('tracking_no', $v)
                    ->orWhere('platform_sku', $v);
                if ($request->user()->can('orders.customer')) {
                    $w->orWhere('customer_name', 'like', '%'.$v.'%');
                }
            });
        }
        if ($request->input('missing') === 'price') {
            $q->where('price_missing', true);
        } elseif ($request->input('missing') === 'cost') {
            $q->where('cost_missing', true);
        } elseif ($request->input('missing') === 'any') {
            $q->where(fn ($w) => $w->where('price_missing', true)->orWhere('cost_missing', true));
        }
        if ($v = $request->input('batch_id')) {
            $q->where(fn ($w) => $w->where('created_batch_id', $v)->orWhere('updated_batch_id', $v));
        }

        return $q;
    }

    /**
     * 一行出库明细在接口里的返回格式。没有 orders.customer 时客户名打码；有 orders.amount 才带单价、成本和折算成 USD 的金额（缺汇率时标出来）。
     *
     * @return array<string, mixed>
     */
    private function present(ShipLine $l, bool $canCustomer, bool $canAmount, Fx $fx): array
    {
        $out = [
            'id' => $l->id,
            'store' => $l->store?->code,
            'store_id' => $l->store_id,
            'label_raw' => $l->label_raw,
            'line_type' => $l->line_type,
            'line_type_name' => ShipLine::TYPE_NAMES[$l->line_type] ?? $l->line_type,
            'order_no' => $l->order_no,
            'parent_no' => $l->parent_no,
            'order_date' => $l->order_date->format('Y-m-d'),
            'order_date_note' => $l->order_date_note,
            'ship_date' => $l->ship_date_raw,
            'tracking_no' => $l->tracking_no,
            'platform_sku' => $l->platform_sku,
            'sku' => $l->sku,
            'qty' => $l->qty,
            'wh_raw' => $l->wh_raw,
            'wh_name' => $l->wh_name,
            'mark' => $l->mark,
            'customer_name' => $canCustomer ? $l->customer_name : self::mask($l->customer_name),
            'source' => trim(($l->source_sheet ?? '').' 页第 '.($l->source_row ?? '').' 行'),
            'created_batch_id' => $l->created_batch_id,
            'updated_batch_id' => $l->updated_batch_id,
        ];
        if ($canAmount) {
            $date = $l->order_date->format('Y-m-d');
            $out += [
                'currency' => $l->currency,
                'unit_price' => $l->unit_price,
                'unit_cost' => $l->unit_cost,
                'price_missing' => $l->price_missing,
                'cost_missing' => $l->cost_missing,
                'amount_usd' => $l->price_missing ? null : $fx->toUsd($l->unit_price * $l->qty, $l->currency, $date),
                'fx_missing' => $fx->rate($l->currency, $date) === null,
                'manual_updated_at' => $l->manual_updated_at?->format('Y-m-d H:i'),
            ];
        }

        return $out;
    }

    /** 客户名打码：只留第一个字，后面用 *** 代替。 */
    private static function mask(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        return mb_substr($name, 0, 1).'***';
    }
}
