<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Audit;
use App\Services\DataScope;
use App\Services\SettingsService;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request, SettingsService $settings): JsonResponse
    {
        $data = $request->validate(['username' => 'required|string|max:50', 'password' => 'required|string|max:200']);
        /** @var User|null $user */
        $user = User::query()->where('username', $data['username'])->first();
        if ($user && $user->locked_until && $user->locked_until->isFuture()) {
            throw ValidationException::withMessages(['username' => '密码错误次数过多，账号已锁定到 '.$user->locked_until->format('H:i').'，请稍后再试或联系管理员']);
        }
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            if ($user) {
                $user->failed_logins++;
                if ($user->failed_logins >= $settings->int('login_max_failures')) {
                    $user->locked_until = now()->addMinutes($settings->int('login_lock_minutes'));
                    $user->failed_logins = 0;
                    $user->save();
                    Audit::log('账号锁定', $user->username, '连续输错密码', $user->id);
                    // 这一次正好输错到上限：直接提示已锁定（需求说明 v1.1 3.9）
                    throw ValidationException::withMessages(['username' => '密码错误次数过多，账号已锁定到 '.$user->locked_until->format('H:i').'，请稍后再试或联系管理员']);
                }
                $user->save();
            }
            // 不区分账号不存在还是密码错，也不显示剩余次数（需求说明 v1.1 3.9，D-登录提示）
            throw ValidationException::withMessages(['username' => '账号或密码错误']);
        }
        if (! $user->is_active) {
            throw ValidationException::withMessages(['username' => '账号已停用，请联系管理员']);
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        Audit::log('登录', $user->username);

        return response()->json($this->profile($user));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        Audit::log('退出登录', $request->user()?->username);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers()],
        ], [], ['password' => '新密码', 'current_password' => '当前密码']);
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => '当前密码不正确']);
        }
        $user->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();
        Audit::log('修改密码', $user->username);

        return response()->json($this->profile($user));
    }

    /** @return array<string, mixed> */
    private function profile(User $user): array
    {
        $scope = DataScope::for($user);

        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => $user->name,
            'branch' => $user->branch,
            'must_change_password' => $user->must_change_password,
            'roles' => $user->getRoleNames()->values(),
            'permissions' => $user->hasRole(Permissions::ROLE_ADMIN)
                ? Permissions::keys()
                : $user->getAllPermissions()->pluck('name')->values()->all(),
            'all_stores' => $user->all_stores,
            'all_warehouses' => $user->all_warehouses,
            'store_count' => count($scope->storeIds()),
            'warehouse_count' => count($scope->warehouseIds()),
            // 欢迎页列出可见的店铺、仓库；「全部」时不列
            'stores' => $user->all_stores ? [] : Store::query()->whereIn('id', $scope->storeIds() ?: [0])
                ->orderBy('sort')->orderBy('id')->pluck('code')->all(),
            'warehouses' => $user->all_warehouses ? [] : Warehouse::query()->whereIn('id', $scope->warehouseIds() ?: [0])
                ->orderBy('sort')->orderBy('id')->pluck('name')->all(),
        ];
    }
}
