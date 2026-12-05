<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShipLine;
use App\Models\Store;
use App\Services\DataScope;
use App\Services\Import\ImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 页面下拉选项：当前用户可见的店铺、仓库，以及行类别等 */
class MetaController extends Controller
{
    /** 返回页面下拉要用的选项：本人有权限的店铺和仓库（经 DataScope）、发货行类别，以及后台任务（队列）是否在运行、积压几条、多大的文件当场解析。 */
    public function index(Request $request, ImportService $imports): JsonResponse
    {
        $scope = DataScope::for($request->user());

        return response()->json([
            'stores' => Store::query()->whereIn('id', $scope->storeIds() ?: [0])->orderBy('sort')->orderBy('id')
                ->get(['id', 'code', 'name', 'platform', 'currency']),
            'warehouses' => $scope->warehouses()->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'kind' => $w->kind])->values(),
            'line_types' => collect(ShipLine::TYPE_NAMES)->map(fn ($name, $key) => ['value' => $key, 'label' => $name])->values(),
            'queue' => [
                'alive' => $imports->queueAlive(),
                'pending' => DB::table('jobs')->count(),
                'sync_max_mb' => round(config('meridian.import_sync_max_bytes') / 1048576, 1),
            ],
        ]);
    }
}
