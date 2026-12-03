<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\RecordChange;
use App\Services\Audit;
use App\Services\Import\ProductImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 商品清单：公司 SKU 档案（发货表、库存表的 SKU 必须在这里） */
class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Product::query();
        if ($kw = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('sku', 'like', "%{$kw}%")->orWhere('name', 'like', "%{$kw}%"));
        }
        foreach (['category', 'tier', 'status'] as $f) {
            if ($v = $request->input($f)) {
                $q->where($f, $v);
            }
        }
        $page = $q->orderBy('sku')->paginate(min(200, max(10, (int) $request->input('per_page', 50))));

        return response()->json([
            'data' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'options' => [
                'category' => Product::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
                'tier' => Product::query()->whereNotNull('tier')->distinct()->orderBy('tier')->pluck('tier'),
                'status' => Product::query()->distinct()->orderBy('status')->pluck('status'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $product = Product::query()->create($data);
        Audit::log('新建商品', $product->sku);

        return response()->json($product, 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $data = $this->validated($request, $product);
        unset($data['sku']);
        $before = $product->only(array_keys($data));
        $product->update($data);
        RecordChange::query()->create(['user_id' => $request->user()->id, 'entity' => 'product', 'entity_id' => $product->id,
            'action' => 'manual_edit', 'before' => $before, 'after' => $data]);
        Audit::log('编辑商品', $product->sku);

        return response()->json($product);
    }

    public function template(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $w = new Writer;
            $w->openToFile('php://output');
            $w->addRow(Row::fromValues(ProductImporter::TEMPLATE_HEADERS));
            $w->addRow(Row::fromValues(['35084-BK-H', '示例：吊扇 52 寸 黑色', '吊扇', '走量款', '在售', 35, 14, '提前期、安全天数留空则用系统默认值']));
            $w->close();
        }, '商品清单模板.xlsx');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Product $product): array
    {
        return $request->validate([
            'sku' => [$product ? 'sometimes' : 'required', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product?->id)],
            'name' => 'nullable|string|max:200',
            'category' => 'nullable|string|max:60',
            'tier' => 'nullable|string|max:30',
            'status' => 'nullable|string|max:20',
            'lead_days' => 'nullable|integer|min:0|max:3650',
            'safety_days' => 'nullable|integer|min:0|max:3650',
            'remark' => 'nullable|string|max:500',
        ], [], ['sku' => '公司SKU', 'lead_days' => '提前期', 'safety_days' => '安全天数']);
    }
}
