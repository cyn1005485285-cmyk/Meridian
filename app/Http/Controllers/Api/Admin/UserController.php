<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Audit;
use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * 用户与数据授权：角色、可见店铺、可见仓库。
 * 保护规则（用户 2026-12-03 确认）：
 * - 只有系统管理员能分配或去掉「系统管理员」角色，能编辑、停用、重置系统管理员账号；
 * - 任何人都不能修改自己的角色、数据授权和分公司，自己只能改姓名。
 */
class UserController extends Controller
{
    /** 用户列表（权限点 admin.users），可按账号或姓名搜索，带角色、授权店铺和仓库。 */
    public function index(Request $request): JsonResponse
    {
        $q = User::query()->with(['roles:id,name', 'stores:id,code', 'warehouses:id,name'])->orderBy('id');
        if ($kw = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('username', 'like', "%{$kw}%")->orWhere('name', 'like', "%{$kw}%"));
        }

        return response()->json($q->get()->map(fn (User $u) => $this->present($u)));
    }

    /**
     * 新建、编辑用户用的选项：可分配的角色、店铺、仓库、分公司。
     * 非系统管理员拿不到「系统管理员」角色（需求说明 v1.1 3.12、2.4「没有权限的不显示，接口也不返回」），提交时接口同样拦截。
     */
    public function options(Request $request): JsonResponse
    {
        $roles = Role::query()->orderBy('id')->pluck('name');
        if (! $this->isAdmin($request->user())) {
            $roles = $roles->reject(fn (string $r) => $r === Permissions::ROLE_ADMIN)->values();
        }

        return response()->json([
            'roles' => $roles,
            'stores' => Store::query()->orderBy('sort')->orderBy('id')->get(['id', 'code', 'name', 'platform', 'is_active']),
            'warehouses' => Warehouse::query()->orderBy('sort')->orderBy('id')->get(['id', 'name', 'kind', 'is_active']),
            'branches' => User::query()->whereNotNull('branch')->distinct()->orderBy('branch')->pluck('branch'),
        ]);
    }

    /**
     * 新建用户：校验后检查能否分配所选角色，生成 12 位随机初始密码（首次登录必须修改），
     * 在一个事务里建账号并写角色和数据授权，记操作日志。初始密码只在这次返回里出现一次。
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $this->assertMayAssignRoles($request->user(), $data);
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

    /**
     * 修改用户：先按保护规则检查（管理员账号只有管理员能改；不能停用自己；不能改自己的角色、授权和分公司；
     * 至少留一个启用的系统管理员），再在一个事务里保存，记操作日志（内容是改后的角色和授权）。
     */
    public function update(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        $this->assertMayManageAccount($actor, $user, '修改系统管理员的账号');
        $data = $this->validated($request, $user);
        $this->assertMayAssignRoles($actor, $data);
        if ($user->id === $actor->id) {
            if (isset($data['is_active']) && ! $data['is_active']) {
                throw ValidationException::withMessages(['is_active' => '不能停用自己的账号']);
            }
            $this->assertNotChangingOwnScope($user, $data);
        }
        $this->assertKeepsAnActiveAdmin($user, $data);
        DB::transaction(function () use ($user, $data) {
            $user->forceFill(array_intersect_key($data, array_flip(['name', 'branch', 'is_active', 'all_stores', 'all_warehouses'])))->save();
            $this->syncScopes($user, $data);
        });
        Audit::log('修改用户授权', $user->username, $this->scopeText($user->fresh(['roles', 'stores', 'warehouses'])));

        return response()->json($this->present($user->fresh(['roles', 'stores', 'warehouses'])));
    }

    /** 是否持有「系统管理员」角色。 */
    private function isAdmin(User $user): bool
    {
        return $user->hasRole(Permissions::ROLE_ADMIN);
    }

    /** 系统管理员的账号只有系统管理员能编辑、停用、重置密码 */
    private function assertMayManageAccount(User $actor, User $target, string $what): void
    {
        if ($this->isAdmin($target) && ! $this->isAdmin($actor)) {
            throw new AuthorizationException("只有系统管理员才能{$what}");
        }
    }

    /**
     * 只有系统管理员能分配「系统管理员」角色（去掉这个角色属于编辑管理员账号，已由 assertMayManageAccount 拦下）。
     *
     * @param  array<string, mixed>  $data
     */
    private function assertMayAssignRoles(User $actor, array $data): void
    {
        if (in_array(Permissions::ROLE_ADMIN, $data['roles'] ?? [], true) && ! $this->isAdmin($actor)) {
            throw new AuthorizationException('只有系统管理员才能分配「系统管理员」角色');
        }
    }

    /**
     * 任何人都不能修改自己的分公司、角色和数据授权，自己只能改姓名。
     * 提交的值和现在一样不算修改（编辑自己的姓名时表单可能原样带上这些字段）。
     *
     * @param  array<string, mixed>  $data
     */
    private function assertNotChangingOwnScope(User $self, array $data): void
    {
        $current = [
            'branch' => (string) $self->branch,
            'roles' => $self->getRoleNames()->all(),
            'all_stores' => $self->all_stores,
            'store_ids' => $self->stores()->pluck('stores.id')->all(),
            'all_warehouses' => $self->all_warehouses,
            'warehouse_ids' => $self->warehouses()->pluck('warehouses.id')->all(),
        ];
        foreach ($current as $field => $now) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $same = match (true) {
                is_array($now) => $this->sameSet($now, $data[$field]),
                is_bool($now) => $now === (bool) $data[$field],
                default => $now === (string) $data[$field],
            };
            if (! $same) {
                throw ValidationException::withMessages([$field => '不能修改自己的角色、数据授权和分公司，只能改姓名；请让其他管理员操作']);
            }
        }
    }

    /**
     * 两个 ID 或名称列表是否是同一组值（不计顺序和重复）。
     *
     * @param  array<int, int|string>  $a
     * @param  array<int, int|string>  $b
     */
    private function sameSet(array $a, array $b): bool
    {
        $norm = function (array $x): array {
            $x = array_values(array_unique(array_map('strval', $x)));
            sort($x, SORT_STRING);

            return $x;
        };

        return $norm($a) === $norm($b);
    }

    /**
     * 目标当前是「启用的系统管理员」，而这次操作后不再是（停用，或去掉管理员角色）时，
     * 除他以外必须还有至少一个启用的系统管理员。没有提交的字段按原值算。
     * 现在只有系统管理员能改管理员账号、且不能停用或改自己，正常走不到这里；留作兜底。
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

    /** 重置密码：生成新的 12 位随机初始密码，要求下次登录修改，同时解除锁定。系统管理员的密码只有系统管理员能重置。 */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $this->assertMayManageAccount($request->user(), $user, '重置系统管理员的密码');
        $password = Str::password(12, symbols: false);
        $user->forceFill(['password' => $password, 'must_change_password' => true, 'failed_logins' => 0, 'locked_until' => null])->save();
        Audit::log('重置密码', $user->username);

        return response()->json(['initial_password' => $password]);
    }

    /**
     * 校验新建、编辑用户的表单。账号只能新建时填（之后不能改），只能用字母、数字和 _ . - @，最多 50 字，
     * 不能重复（库的排序规则不区分大小写，只差大小写也算重复）。
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?User $user): array
    {
        return $request->validate([
            'username' => [$user ? 'prohibited' : 'required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_.@\-]+$/', Rule::unique('users', 'username')],
            'name' => [$user ? 'sometimes' : 'required', 'string', 'max:50'],
            'branch' => 'nullable|string|max:20',
            'is_active' => 'sometimes|boolean',
            'all_stores' => 'sometimes|boolean',
            'all_warehouses' => 'sometimes|boolean',
            'roles' => 'sometimes|array', 'roles.*' => 'string|exists:roles,name',
            'store_ids' => 'sometimes|array', 'store_ids.*' => 'integer|exists:stores,id',
            'warehouse_ids' => 'sometimes|array', 'warehouse_ids.*' => 'integer|exists:warehouses,id',
        ], ['username.regex' => '账号只能用字母、数字和 _ . - @'], ['username' => '账号', 'name' => '姓名']);
    }

    /**
     * 按提交的内容同步角色、授权店铺和授权仓库；没提交的项不动。
     *
     * @param  array<string, mixed>  $data
     */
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

    /** 把角色和数据授权拼成一行文字，写进操作日志。 */
    private function scopeText(User $u): string
    {
        return '角色：'.$u->getRoleNames()->implode('、')
            .'；店铺：'.($u->all_stores ? '全部' : $u->stores->pluck('code')->implode('、'))
            .'；仓库：'.($u->all_warehouses ? '全部' : $u->warehouses->pluck('name')->implode('、'));
    }

    /**
     * 用户在接口里的返回格式（列表、新建、编辑共用）。锁定已过期的不显示锁定时间。
     *
     * @return array<string, mixed>
     */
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
