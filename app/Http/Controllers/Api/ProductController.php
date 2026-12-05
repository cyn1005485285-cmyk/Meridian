<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\RecordChange;
use App\Services\Audit;
use App\Services\DataScope;
use App\Services\Product\ProductRules;
use App\Services\Product\ProductTemplate;
use App\Services\SettingsService;
use App\Support\Normalize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * 商品清单（需求说明 v1.12 3.1）：公司 SKU 档案。发货表、库存表的公司 SKU 必须先在这里建档（K-未建档）。
 * - 查看要 products.view，所有人看到全部商品（商品不分店铺、仓库）；
 * - 新增、编辑、传图片、下载导入模板要 products.manage（D-商品维护）；
 * - 最新采购价和币种要 products.purchase_price 才返回（D-采购价权限）；
 * - 只有 products.launch_date 的人只能改上架日期（D-上架日期）；
 * - 商品不提供删除，停用就把状态改成「淘汰」或「不再合作」。
 */
class ProductController extends Controller
{
    /**
     * 商品清单列表：按条件筛选、分页（每页 50），同时返回统计卡片的个数（不随筛选变）和「最新工厂」下拉的可选值。
     * 视图 group（默认）按主 SKU 分组：其他用名、组装分件排在主 SKU 后面；flat 按公司 SKU 升序平铺。
     */
    public function index(Request $request, SettingsService $settings): JsonResponse
    {
        $q = Product::query()->with('updater:id,name');
        $this->applyFilters($q, $request);
        if ($request->input('view') === 'flat') {
            $q->orderBy('sku');
        } else {
            // 主 SKU 和挂在它下面的 SKU 排在一起：先按「主 SKU（自己是主 SKU 时就是自己）」，主 SKU 本身排第一行
            $q->orderByRaw('COALESCE(main_sku, sku)')->orderByRaw('main_sku IS NOT NULL')->orderBy('sku');
        }
        $page = $q->paginate(min(200, max(10, (int) $request->input('per_page', 50))));
        $items = collect($page->items());
        $sets = $this->setSkus($items->pluck('sku')->all());
        $price = $request->user()->can('products.purchase_price');

        return response()->json([
            'data' => $items->map(fn (Product $p) => $this->present($p, $price, $sets)),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'stats' => [
                'total' => Product::query()->count(),
                'mains' => Product::query()->whereNull('main_sku')->count(),
                'aliases' => Product::query()->whereNotNull('main_sku')->whereNull('set_sku')->count(),
                'parts' => Product::query()->whereNotNull('set_sku')->count(),
                'incomplete' => $this->whereIncomplete(Product::query())->count(),
                'no_launch' => $this->whereNoLaunch(Product::query())->count(),
            ],
            'options' => ['factory' => Product::query()->whereNotNull('factory')->distinct()->orderBy('factory')->pluck('factory')],
            'defaults' => ['lead_days' => $settings->int('lead_days'), 'safety_days' => $settings->int('safety_days')],
        ]);
    }

    /**
     * 商品详情（详情抽屉）：全部字段，加上换算好的英寸、磅、CBM，以及「关联 SKU」：
     * 主 SKU 列出挂在它下面的其他用名和分件；其他用名、分件列出它的主 SKU 和同一主 SKU 下的其他 SKU。
     * stock_available 是「可售（授权仓）」：这个 SKU 在本人授权仓库的可售数相加；没有库存记录时为 null（显示「—」，原型同此）。
     */
    public function show(Request $request, Product $product): JsonResponse
    {
        $product->load('creator:id,name', 'updater:id,name');
        $main = $product->main_sku;
        $related = Product::query()
            ->when($main === null, fn ($q) => $q->where('main_sku', $product->sku),
                fn ($q) => $q->where(fn ($w) => $w->where('sku', $main)->orWhere('main_sku', $main))->where('id', '!=', $product->id))
            ->orderByRaw('main_sku IS NOT NULL')->orderBy('sku')->get();
        $price = $request->user()->can('products.purchase_price');
        $sets = $this->setSkus([$product->sku]);

        $hasStock = DB::table('stock_items')->where('sku', $product->sku)->exists();
        $available = $hasStock ? (int) DB::table('stock_levels')->where('sku', $product->sku)
            ->whereIn('warehouse_id', DataScope::for($request->user())->warehouseIds() ?: [0])->sum('qty') : null;

        return response()->json($this->present($product, $price, $sets, true) + [
            'stock_available' => $available,
            'related' => $related->map(fn (Product $r) => [
                'id' => $r->id, 'sku' => $r->sku, 'factory' => $r->factory, 'status' => $r->status,
                // 整套是其他用名时，分件挂在整套的主 SKU 下，关系里写明是哪个整套的分件
                'relation' => $r->main_sku === null ? '主 SKU' : ($r->set_sku !== null
                    ? "分件 {$r->set_index}/{$r->set_total}".($r->set_sku !== $r->main_sku ? "（{$r->set_sku}）" : '') : '其他用名'),
            ]),
        ]);
    }

    /** 新增商品（products.manage）：校验字段和关系（分件的所属主 SKU 由系统推出，v1.11），记创建人、操作日志和修改记录。 */
    public function store(Request $request): JsonResponse
    {
        $sku = Normalize::text($request->input('sku'));
        [$values, $errors] = $this->parseInput($request, ProductRules::DATA_FIELDS);
        if ($sku === '') {
            $errors['sku'] = '公司 SKU 必填';
        } elseif ($err = ProductRules::parse('sku', $sku)[1]) {
            $errors['sku'] = $err;
        } elseif (Product::query()->where('sku', $sku)->exists()) {
            $errors['sku'] = "公司 SKU「{$sku}」已存在";
        }
        if (! isset($values['status']) && ! isset($errors['status'])) {
            $errors['status'] = '状态必填';
        }
        [$main, $mainErr] = ProductRules::parse('main_sku', $request->input('main_sku'));
        $errors += $mainErr ? ['main_sku' => $mainErr] : [];
        $this->throwIf($errors);
        $rel = $this->relations($sku, $main);
        $data = ['sku' => $sku] + $rel + $values;
        $product = Product::query()->create($data + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        RecordChange::query()->create(['user_id' => $request->user()->id, 'entity' => 'product', 'entity_id' => $product->id,
            'action' => 'create', 'before' => null, 'after' => $data]);
        Audit::log('新建商品', $product->sku);

        return response()->json($this->present($product->refresh(), $request->user()->can('products.purchase_price'), $this->setSkus([$sku]), true), 201);
    }

    /**
     * 编辑商品（products.manage）：公司 SKU 不能改；请求里带了的字段才改，空值表示清空；
     * 没有采购价权限的人带了采购价、币种也忽略。修改前后的值记进 record_changes，操作日志写明改了什么。
     */
    public function update(Request $request, Product $product): JsonResponse
    {
        // 只处理请求里带了的字段；没有采购价权限的人，采购价、币种不动（不会被清空）
        $price = $request->user()->can('products.purchase_price');
        $fields = array_values(array_filter(ProductRules::DATA_FIELDS,
            fn ($f) => $request->exists($f) && ($price || ! in_array($f, Product::PRICE_FIELDS, true))));
        [$values, $errors] = $this->parseInput($request, $fields);
        if ($request->exists('status') && ! isset($values['status']) && ! isset($errors['status'])) {
            $errors['status'] = '状态必填';
        }
        $main = $product->main_sku;
        if ($request->exists('main_sku')) {
            [$main, $mainErr] = ProductRules::parse('main_sku', $request->input('main_sku'));
            $errors += $mainErr ? ['main_sku' => $mainErr] : [];
        }
        $this->throwIf($errors);
        $after = $this->relations($product->sku, $main, $product) + array_fill_keys($fields, null);
        $after = array_merge($after, $values);
        $changes = array_filter($after, fn ($v, $f) => ! ProductRules::same($f, $product->getAttribute($f), $v), ARRAY_FILTER_USE_BOTH);
        if ($changes) {
            $before = array_intersect_key($product->getAttributes(), $changes);
            $product->update($changes + ['updated_by' => $request->user()->id]);
            RecordChange::query()->create(['user_id' => $request->user()->id, 'entity' => 'product', 'entity_id' => $product->id,
                'action' => 'manual_edit', 'before' => $before, 'after' => $changes]);
            $detail = ProductRules::describeChanges($before, array_diff_key($changes, array_flip(['set_sku', 'set_index', 'set_total'])));
            if (array_key_exists('main_sku', $changes)
                && ($n = Product::syncPartsMain($product->sku, $changes['main_sku'], $request->user()->id)) > 0) {
                // 整套 SKU 的所属主 SKU 变了，分件跟着改（v1.11）
                $detail .= "（{$n} 个分件的所属主 SKU 跟着改为 ".($changes['main_sku'] ?? $product->sku).'）';
            }
            Audit::log('编辑商品', $product->sku, $detail);
        }

        return response()->json($this->present($product->refresh(), $request->user()->can('products.purchase_price'), $this->setSkus([$product->sku]), true));
    }

    /**
     * 只改上架日期（products.launch_date 或 products.manage，D-上架日期）：可以清空，可以填未来日期（计划上架）。
     * 操作日志记「上架日期 旧值 → 新值」。
     */
    public function launchDate(Request $request, Product $product): JsonResponse
    {
        [$date, $err] = ProductRules::parse('launch_date', $request->input('launch_date'));
        $this->throwIf($err ? ['launch_date' => $err] : []);
        if (! ProductRules::same('launch_date', $product->launch_date, $date)) {
            $before = ['launch_date' => $product->launch_date?->format('Y-m-d')];
            $product->update(['launch_date' => $date, 'updated_by' => $request->user()->id]);
            RecordChange::query()->create(['user_id' => $request->user()->id, 'entity' => 'product', 'entity_id' => $product->id,
                'action' => 'launch_date', 'before' => $before, 'after' => ['launch_date' => $date]]);
            Audit::log('修改上架日期', $product->sku, ProductRules::describeChanges($before, ['launch_date' => $date]));
        }

        return response()->json($this->present($product->refresh(), $request->user()->can('products.purchase_price'), $this->setSkus([$product->sku]), true));
    }

    /**
     * 上传或更换商品图片（products.manage，3.1「上传图片」）：一张主图，jpg / png / webp，不超过 5MB；
     * 另存一张 320 像素的缩略图给列表用（服务器没有 GD 扩展时列表直接用原图）。旧图删掉，记操作日志。
     */
    public function uploadImage(Request $request, Product $product): JsonResponse
    {
        $request->validate(['image' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120'], [], ['image' => '图片']);
        $file = $request->file('image');
        $dir = 'products/'.$product->id;
        $name = Str::uuid()->toString();
        $path = $file->storeAs($dir, $name.'.'.strtolower($file->getClientOriginalExtension()), 'local');
        $this->makeThumbnail(Storage::disk('local')->path($path), Storage::disk('local')->path($dir.'/'.$name.'_thumb.jpg'));
        $old = $product->image_path;
        $product->update(['image_path' => $path, 'updated_by' => $request->user()->id]);
        if ($old) {
            Storage::disk('local')->delete([$old, self::thumbPath($old)]);
        }
        Audit::log($old ? '更换商品图片' : '上传商品图片', $product->sku);

        return response()->json($this->present($product->refresh(), $request->user()->can('products.purchase_price'), $this->setSkus([$product->sku]), true));
    }

    /** 读商品图片（products.view）：size=thumb 取缩略图，没有缩略图时给原图。地址带版本号，浏览器可以缓存一天。 */
    public function image(Request $request, Product $product): BinaryFileResponse
    {
        abort_unless($product->image_path !== null, 404);
        $disk = Storage::disk('local');
        $path = $request->input('size') === 'thumb' && $disk->exists(self::thumbPath($product->image_path))
            ? self::thumbPath($product->image_path) : $product->image_path;
        abort_unless($disk->exists($path), 404);

        return response()->file($disk->path($path), ['Cache-Control' => 'private, max-age=86400']);
    }

    /** 下载商品清单导入模板（products.manage，需求说明第四节）。 */
    public function template(): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'tpl');
        ProductTemplate::write($path);

        return response()->download($path, '商品清单导入模板.xlsx')->deleteFileAfterSend();
    }

    /**
     * 列表筛选（3.1「筛选」）：SKU 搜索同时匹配公司 SKU 和所属主 SKU；SPU 模糊搜索；类型、等级、状态、最新工厂精确匹配；
     * 只看主 SKU；资料不全；缺上架日期。
     *
     * @param  Builder<Product>  $q
     */
    private function applyFilters(Builder $q, Request $request): void
    {
        if ($kw = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('sku', 'like', "%{$kw}%")->orWhere('main_sku', 'like', "%{$kw}%"));
        }
        if ($spu = trim((string) $request->input('spu'))) {
            $q->where('spu', 'like', "%{$spu}%");
        }
        foreach (['type', 'grade', 'status', 'factory'] as $f) {
            if ($v = $request->input($f)) {
                $q->where($f, $v);
            }
        }
        if ($request->boolean('only_main')) {
            $q->whereNull('main_sku');
        }
        if ($request->boolean('incomplete')) {
            $this->whereIncomplete($q);
        }
        if ($request->boolean('no_launch')) {
            $this->whereNoLaunch($q);
        }
    }

    /**
     * 资料不全（3.1）：有采购价但缺采购价币种、缺图片，或缺包装规格（外箱长、宽、高任一为空）。
     *
     * @param  Builder<Product>  $q
     * @return Builder<Product>
     */
    private function whereIncomplete(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->where(fn ($x) => $x->whereNotNull('purchase_price')->whereNull('price_currency'))
            ->orWhereNull('image_path')->orWhereNull('box_length_cm')->orWhereNull('box_width_cm')->orWhereNull('box_height_cm'));
    }

    /**
     * 缺上架日期（3.1、D-上架日期）：状态为在售、没填上架日期，不含组装分件（分件看整套 SKU）。
     *
     * @param  Builder<Product>  $q
     * @return Builder<Product>
     */
    private function whereNoLaunch(Builder $q): Builder
    {
        return $q->where('status', '在售')->whereNull('launch_date')->whereNull('set_sku');
    }

    /**
     * 解析页面提交的字段（规则和导入共用 ProductRules）。没有采购价权限的人，采购价和币种不处理。
     *
     * @param  array<int, string>  $fields
     * @return array{0: array<string, mixed>, 1: array<string, string>} [字段 => 值, 字段 => 错误]
     */
    private function parseInput(Request $request, array $fields): array
    {
        $values = [];
        $errors = [];
        $price = $request->user()->can('products.purchase_price');
        foreach ($fields as $f) {
            if (! $price && in_array($f, Product::PRICE_FIELDS, true)) {
                continue;
            }
            [$v, $err] = ProductRules::parse($f, $request->input($f));
            if ($err) {
                $errors[$f] = $err;
            } elseif ($v !== null) {
                $values[$f] = $v;
            }
        }

        return [$values, $errors];
    }

    /**
     * 按库里现有商品检查所属主 SKU 和组装分件（ProductRules::relations），不通过就报 422。
     *
     * @return array{main_sku: string|null, set_sku: string|null, set_index: int|null, set_total: int|null}
     */
    private function relations(string $sku, ?string $main, ?Product $self = null): array
    {
        $find = function (string $s): ?array {
            $p = Product::query()->where('sku', $s)->first();

            return $p ? ['sku' => $p->sku, 'main_sku' => $p->main_sku] : null;
        };
        // 「不能两层」只看挂在下面的其他用名，分件不算（v1.12）
        $hasChildren = fn (string $s) => $self !== null && Product::query()->where('main_sku', $s)->whereNull('set_sku')->exists();
        [$rel, $field, $err] = ProductRules::relations($sku, $main, $find, $hasChildren);
        $this->throwIf($err ? [(string) $field => $err] : []);

        return $rel;
    }

    /**
     * 有错误就按 Laravel 的格式报 422（页面按字段显示）。
     *
     * @param  array<string, string>  $errors
     */
    private function throwIf(array $errors): void
    {
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * 这些 SKU 里哪些是组装产品的整套 SKU（有分件挂在下面），列表上显示「整套」标签。
     *
     * @param  array<int, string>  $skus
     * @return array<string, bool> 大写 SKU => true
     */
    private function setSkus(array $skus): array
    {
        return Product::query()->whereIn('set_sku', $skus)->distinct()->pluck('set_sku')
            ->mapWithKeys(fn ($s) => [mb_strtoupper($s) => true])->all();
    }

    /**
     * 商品在接口里的返回格式。没有采购价权限时不返回采购价和币种（接口也不给，D-采购价权限）。
     * full = true（详情、编辑）时再带上全部字段和换算值：英寸（1 位小数）、磅（1 位小数）、CBM（长×宽×高÷1,000,000，4 位小数）。
     *
     * @param  array<string, bool>  $sets
     * @return array<string, mixed>
     */
    private function present(Product $p, bool $price, array $sets, bool $full = false): array
    {
        $num = fn ($v) => $v === null ? null : rtrim(rtrim((string) $v, '0'), '.');
        $out = [
            'id' => $p->id, 'sku' => $p->sku, 'main_sku' => $p->main_sku,
            'set_sku' => $p->set_sku, 'set_index' => $p->set_index, 'set_total' => $p->set_total,
            'is_set' => isset($sets[mb_strtoupper($p->sku)]),
            'spu' => $p->spu, 'style' => $p->style, 'type' => $p->type, 'size_in' => $num($p->size_in), 'grade' => $p->grade,
            'status' => $p->status, 'launch_date' => $p->launch_date?->format('Y-m-d'),
            // 计划上架：上架日期在今天（北京时间）之后（v1.6）
            'planned' => $p->launch_date !== null && $p->launch_date->isAfter(today()),
            'factory' => $p->factory, 'lead_days' => $p->lead_days, 'safety_days' => $p->safety_days,
            'has_image' => $p->image_path !== null,
            'image_version' => $p->image_path ? substr(md5($p->image_path), 0, 8) : null,
            'updated_by' => $p->updater?->name, 'updated_at' => $p->updated_at?->format('Y-m-d H:i'),
        ];
        if ($price) {
            $out['purchase_price'] = $p->purchase_price;
            $out['price_currency'] = $p->price_currency;
        }
        if ($full) {
            [$l, $w, $h] = [$p->box_length_cm, $p->box_width_cm, $p->box_height_cm];
            $inch = fn ($v) => $v === null ? null : number_format((float) $v / 2.54, 1, '.', '');
            $lb = fn ($v) => $v === null ? null : number_format((float) $v * 2.20462, 1, '.', '');
            $out += [
                'has_light' => $p->has_light, 'light_type' => $p->light_type, 'blade_material' => $p->blade_material,
                'blade_count' => $p->blade_count, 'remark' => $p->remark,
                'box_length_cm' => $num($l), 'box_width_cm' => $num($w), 'box_height_cm' => $num($h),
                'gross_weight_kg' => $num($p->gross_weight_kg), 'net_weight_kg' => $num($p->net_weight_kg),
                'box_in' => $l !== null && $w !== null && $h !== null ? [$inch($l), $inch($w), $inch($h)] : null,
                'cbm' => $l !== null && $w !== null && $h !== null ? number_format((float) $l * (float) $w * (float) $h / 1_000_000, 4, '.', '') : null,
                'gross_weight_lb' => $lb($p->gross_weight_kg), 'net_weight_lb' => $lb($p->net_weight_kg),
                'created_by' => $p->creator?->name, 'created_at' => $p->created_at?->format('Y-m-d H:i'),
            ];
        }

        return $out;
    }

    /** 缩略图的存放位置：原图同目录，文件名加 _thumb，统一存成 jpg。 */
    private static function thumbPath(string $path): string
    {
        return preg_replace('/\.[^.\/]+$/', '', $path).'_thumb.jpg';
    }

    /** 用 GD 生成最长边 320 像素的 jpg 缩略图；没有 GD 或图片读不了就不生成（列表改用原图）。 */
    private function makeThumbnail(string $src, string $dest): void
    {
        if (! function_exists('imagecreatefromstring')) {
            return;
        }
        $img = @imagecreatefromstring((string) file_get_contents($src));
        if ($img === false) {
            return;
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        $scale = min(1, 320 / max($w, $h, 1));
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $thumb = imagecreatetruecolor($tw, $th);
        // 透明背景（png、webp）铺成白色，jpg 不支持透明
        imagefill($thumb, 0, 0, (int) imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $img, 0, 0, 0, 0, $tw, $th, $w, $h);
        imagejpeg($thumb, $dest, 82);
    }
}
