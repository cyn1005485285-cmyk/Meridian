<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\FxRate;
use App\Services\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 汇率：每日 EUR 等 → USD */
class FxController extends Controller
{
    /** 汇率列表（权限点 admin.fx）：按日期倒序，可按币种筛选，每页 50 条；同时返回币种清单给下拉。 */
    public function index(Request $request): JsonResponse
    {
        $q = FxRate::query()->orderByDesc('rate_date')->orderBy('base');
        if ($b = $request->input('base')) {
            $q->where('base', $b);
        }
        $page = $q->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => ['id' => $r->id, 'rate_date' => $r->rate_date->format('Y-m-d'),
                'base' => $r->base, 'quote' => $r->quote, 'rate' => $r->rate]),
            'total' => $page->total(), 'page' => $page->currentPage(),
            'currencies' => Currency::query()->orderBy('code')->get(['code', 'name']),
        ]);
    }

    /** 新增或修改某天的汇率；可一次提交一段日期 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'base' => 'required|string|size:3|exists:currencies,code|not_in:USD',
            'rate' => 'required|numeric|gt:0|lt:1000',
            'from' => 'required|date',
            'to' => 'nullable|date|after_or_equal:from',
        ], [], ['base' => '币种', 'rate' => '汇率', 'from' => '日期']);
        $from = CarbonImmutable::parse($data['from']);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to']) : $from;
        abort_if($from->diffInDays($to) > 366, 422, '一次最多一年');
        $n = 0;
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            FxRate::query()->updateOrCreate(
                ['rate_date' => $d->format('Y-m-d'), 'base' => strtoupper($data['base']), 'quote' => 'USD'],
                ['rate' => $data['rate'], 'updated_by' => $request->user()->id],
            );
            $n++;
        }
        Audit::log('维护汇率', strtoupper($data['base']).'→USD', "{$from->format('Y-m-d')} 起 {$n} 天，汇率 {$data['rate']}");

        return response()->json(['saved' => $n]);
    }

    /** 删除某一天某个币种的汇率，先记操作日志再删。 */
    public function destroy(FxRate $rate): JsonResponse
    {
        Audit::log('删除汇率', $rate->base.' '.$rate->rate_date->format('Y-m-d'));
        $rate->delete();

        return response()->json(['ok' => true]);
    }
}
