<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** 角色与权限点：管理员可以随时调整各角色拥有的功能 */
class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        $groups = [];
        foreach (Permissions::ALL as $key => [$group, $label]) {
            $groups[$group][] = ['key' => $key, 'label' => $label];
        }

        return response()->json([
            'roles' => Role::query()->with('permissions:id,name')->withCount('users')->orderBy('id')->get()
                ->map(fn (Role $r) => [
                    'id' => $r->id, 'name' => $r->name, 'builtin' => array_key_exists($r->name, Permissions::ROLES),
                    'is_admin' => $r->name === Permissions::ROLE_ADMIN, 'users_count' => $r->users_count,
                    'permissions' => $r->name === Permissions::ROLE_ADMIN ? Permissions::keys() : $r->permissions->pluck('name'),
                ]),
            'permission_groups' => collect($groups)->map(fn ($items, $name) => ['name' => $name, 'items' => $items])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);
        $role->syncPermissions($data['permissions'] ?? []);
        $this->flush();
        Audit::log('新建角色', $role->name, implode('、', $data['permissions'] ?? []));

        return response()->json(['id' => $role->id], 201);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        if ($role->name === Permissions::ROLE_ADMIN) {
            throw ValidationException::withMessages(['name' => '系统管理员固定拥有全部权限，不能修改']);
        }
        $data = $this->validated($request, $role);
        $changes = [];
        if (isset($data['name']) && $data['name'] !== $role->name) {
            if (array_key_exists($role->name, Permissions::ROLES)) {
                throw ValidationException::withMessages(['name' => '内置角色不能改名']);
            }
            $changes[] = "改名：{$role->name} → {$data['name']}";
            $role->name = $data['name'];
            $role->save();
        }
        if (array_key_exists('permissions', $data)) {
            $role->syncPermissions($data['permissions']);
            $changes[] = '权限：'.implode('、', $data['permissions']);
        }
        $this->flush();
        Audit::log('修改角色', $role->name, implode('；', $changes) ?: '无变化');

        return response()->json(['ok' => true]);
    }

    public function destroy(Role $role): JsonResponse
    {
        if (array_key_exists($role->name, Permissions::ROLES)) {
            throw ValidationException::withMessages(['name' => '内置角色不能删除，可以修改它的权限']);
        }
        $inUse = $role->users()->count();
        if ($inUse > 0) {
            throw ValidationException::withMessages(['name' => "还有 {$inUse} 个用户使用这个角色，请先调整这些用户"]);
        }
        Audit::log('删除角色', $role->name);
        $role->delete();
        $this->flush();

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Role $role): array
    {
        return $request->validate([
            'name' => [$role ? 'sometimes' : 'required', 'string', 'max:30', Rule::unique('roles', 'name')->ignore($role?->id)],
            'permissions' => 'sometimes|array',
            'permissions.*' => ['string', Rule::in(Permissions::keys())],
        ], [
            // 「角色与权限」(admin.roles) 已不是权限点，提交它也走这条提示
            'permissions.*.in' => '「:input」不是可以分配给角色的权限点（「角色与权限」只有系统管理员能用，不能分配）',
        ], ['name' => '角色名称']);
    }

    private function flush(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
