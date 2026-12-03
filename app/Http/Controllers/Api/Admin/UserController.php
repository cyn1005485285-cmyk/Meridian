<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Audit;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/** 用户与数据授权：角色、可见店铺、可见仓库 */
class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = User::query()->with(['roles:id,name', 'stores:id,code', 'warehouses:id,name'])->orderBy('id');
        if ($kw = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('username', 'like', "%{$kw}%")->orWhere('name', 'like', "%{$kw}%"));
        }

        return response()->json($q->get()->map(fn (User $u) => $this->present($u)));
    }

    /** 分配授权用的选项：全部角色、店铺、仓库 */
    public function options(): JsonResponse
    {
        return response()->json([
            'roles' => Role::query()->orderBy('id')->pluck('name'),
            'stores' => Store::query()->orderBy('sort')->orderBy('id')->get(['id', 'code', 'name', 'platform', 'is_active']),
            'warehouses' => Warehouse::query()->orderBy('sort')->orderBy('id')->get(['id', 'name', 'kind', 'is_active']),
            'branches' => User::query()->whereNotNull('branch')->distinct()->orderBy('branch')->pluck('branch'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $password = Str::password(12, symbols: false);
        $user = DB::transaction(function () use ($data, $password) {
            $user = User::query()->create([
                'username' => $data['username'], 'name' => $data['name'], 'branch' => $data['branch'] ?? null,
                'password' => $password, 'is_active' => $data['is_active'] ?? true, 'must_change_password' => true,
                'all_stores' => $data['all_stores'] ?? false, 'all_warehouses' => $data['all_warehouses'] ?? false,
            ]);
            $this->syncScopes($user, $data);

            return $user;
        });
        Audit::log('新建用户', $user->username, $this->scopeText($user));

        // 初始密码只在这次返回里显示一次，由管理员转交本人
        return response()->json($this->present($user->fresh(['roles', 'stores', 'warehouses'])) + ['initial_password' => $password], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $this->validated($request, $user);
        if ($user->id === $request->user()->id && isset($data['is_active']) && ! $data['is_active']) {
            throw ValidationException::withMessages(['is_active' => '不能停用自己的账号']);
        }
        $this->assertKeepsAnActiveAdmin($user, $data);
        DB::transaction(function () use ($user, $data) {
            $user->forceFill(array_intersect_key($data, array_flip(['name', 'branch', 'is_active', 'all_stores', 'all_warehouses'])))->save();
            $this->syncScopes($user, $data);
        });
        Audit::log('修改用户授权', $user->username, $this->scopeText($user->fresh(['roles', 'stores', 'warehouses'])));

        return response()->json($this->present($user->fresh(['roles', 'stores', 'warehouses'])));
    }

    /**
     * 目标当前是「启用的系统管理员」，而这次操作后不再是（停用，或去掉管理员角色）时，
     * 除他以外必须还有至少一个启用的系统管理员。没有提交的字段按原值算。
     *
     * @param  array<string, mixed>  $data
     */
    private function assertKeepsAnActiveAdmin(User $user, array $data): void
    {
        $isActiveAdmin = $user->is_active && $user->hasRole(Permissions::ROLE_ADMIN);
        if (! $isActiveAdmin) {
            return;
        }
        $willBeActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $user->is_active;
        $willBeAdmin = array_key_exists('roles', $data)
            ? in_array(Permissions::ROLE_ADMIN, $data['roles'], true)
            : true;
        if ($willBeActive && $willBeAdmin) {
            return;
        }
        $others = User::role(Permissions::ROLE_ADMIN)->where('is_active', true)->whereKeyNot($user->id)->count();
        if ($others === 0) {
            throw ValidationException::withMessages([
                $willBeActive ? 'roles' : 'is_active' => '至少要保留一个启用的系统管理员',
            ]);
        }
    }

    public function resetPassword(User $user): JsonResponse
    {
        $password = Str::password(12, symbols: false);
        $user->forceFill(['password' => $password, 'must_change_password' => true, 'failed_logins' => 0, 'locked_until' => null])->save();
        Audit::log('重置密码', $user->username);

        return response()->json(['initial_password' => $password]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?User $user): array
    {
        return $request->validate([
            'username' => [$user ? 'prohibited' : 'required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_.\-]+$/', Rule::unique('users', 'username')],
            'name' => [$user ? 'sometimes' : 'required', 'string', 'max:50'],
            'branch' => 'nullable|string|max:20',
            'is_active' => 'sometimes|boolean',
            'all_stores' => 'sometimes|boolean',
            'all_warehouses' => 'sometimes|boolean',
            'roles' => 'sometimes|array', 'roles.*' => 'string|exists:roles,name',
            'store_ids' => 'sometimes|array', 'store_ids.*' => 'integer|exists:stores,id',
            'warehouse_ids' => 'sometimes|array', 'warehouse_ids.*' => 'integer|exists:warehouses,id',
        ], ['username.regex' => '账号只能用字母、数字和 _ . -'], ['username' => '账号', 'name' => '姓名']);
    }

    /** @param array<string, mixed> $data */
    private function syncScopes(User $user, array $data): void
    {
        if (array_key_exists('roles', $data)) {
            $user->syncRoles($data['roles']);
        }
        if (array_key_exists('store_ids', $data)) {
            $user->stores()->sync($data['store_ids']);
        }
        if (array_key_exists('warehouse_ids', $data)) {
            $user->warehouses()->sync($data['warehouse_ids']);
        }
    }

    private function scopeText(User $u): string
    {
        return '角色：'.$u->getRoleNames()->implode('、')
            .'；店铺：'.($u->all_stores ? '全部' : $u->stores->pluck('code')->implode('、'))
            .'；仓库：'.($u->all_warehouses ? '全部' : $u->warehouses->pluck('name')->implode('、'));
    }

    /** @return array<string, mixed> */
    private function present(User $u): array
    {
        return [
            'id' => $u->id, 'username' => $u->username, 'name' => $u->name, 'branch' => $u->branch,
            'is_active' => $u->is_active, 'must_change_password' => $u->must_change_password,
            'all_stores' => $u->all_stores, 'all_warehouses' => $u->all_warehouses,
            'roles' => $u->roles->pluck('name'),
            'store_ids' => $u->stores->pluck('id'), 'stores' => $u->stores->pluck('code'),
            'warehouse_ids' => $u->warehouses->pluck('id'), 'warehouses' => $u->warehouses->pluck('name'),
            'locked_until' => $u->locked_until?->isFuture() ? $u->locked_until->format('Y-m-d H:i') : null,
            'last_login_at' => $u->last_login_at?->format('Y-m-d H:i'),
        ];
    }
}
