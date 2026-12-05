<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 系统参数：默认提前期、安全天数、登录锁定、非真实发货关键字等 */
class SettingController extends Controller
{
    /** 读取全部系统参数（没保存过的取默认值，见 SettingsService::DEFAULTS）。 */
    public function show(SettingsService $settings): JsonResponse
    {
        return response()->json($settings->all());
    }

    /** 保存系统参数：只校验并保存提交上来的那几项，记一条操作日志，返回保存后的全部参数。 */
    public function update(Request $request, SettingsService $settings): JsonResponse
    {
        $data = $request->validate([
            'lead_days' => 'sometimes|integer|min:0|max:3650',
            'safety_days' => 'sometimes|integer|min:0|max:3650',
            'low_cover_days' => 'sometimes|integer|min:0|max:3650',
            'login_max_failures' => 'sometimes|integer|min:3|max:20',
            'login_lock_minutes' => 'sometimes|integer|min:1|max:1440',
            'reissue_keywords' => 'sometimes|array', 'reissue_keywords.*' => 'string|max:20',
            'sample_keywords' => 'sometimes|array', 'sample_keywords.*' => 'string|max:20',
            'not_shipped_wh_keywords' => 'sometimes|array', 'not_shipped_wh_keywords.*' => 'string|max:20',
            'not_shipped_wh_values' => 'sometimes|array', 'not_shipped_wh_values.*' => 'string|max:20',
            'not_shipped_marks' => 'sometimes|array', 'not_shipped_marks.*' => 'string|max:30',
            'blank_tracking_values' => 'sometimes|array', 'blank_tracking_values.*' => 'string|max:20',
        ]);
        $settings->put($data, $request->user()->id);
        Audit::log('修改系统参数', null, json_encode($data, JSON_UNESCAPED_UNICODE));

        return response()->json($settings->all());
    }
}
