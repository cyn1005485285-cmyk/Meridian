/** 前后端共用的数据结构（和接口返回的字段一一对应）。 */

/** 当前登录用户（/api/auth/me、登录、改密码接口返回）。 */
export interface Profile {
    id: number;
    username: string;
    name: string;
    branch: string | null;
    must_change_password: boolean;
    roles: string[];
    permissions: string[];
    all_stores: boolean;
    all_warehouses: boolean;
    store_count: number;
    warehouse_count: number;
    /** 可见店铺代码、仓库名称；全部可见时为空 */
    stores: string[];
    warehouses: string[];
}

/** 用户管理列表里的一行（/api/admin/users）。locked_until 有值表示锁定中。 */
export interface UserRow {
    id: number;
    username: string;
    name: string;
    branch: string | null;
    is_active: boolean;
    must_change_password: boolean;
    all_stores: boolean;
    all_warehouses: boolean;
    roles: string[];
    store_ids: number[];
    stores: string[];
    warehouse_ids: number[];
    warehouses: string[];
    locked_until: string | null;
    last_login_at: string | null;
}

/** 用户表单里的店铺选项。 */
export interface StoreOption {
    id: number;
    code: string;
    name: string;
    platform: string | null;
    is_active: boolean;
}

/** 用户表单里的仓库选项；kind：overseas 海外仓、platform 平台仓。 */
export interface WarehouseOption {
    id: number;
    name: string;
    kind: 'overseas' | 'platform';
    is_active: boolean;
}

/** 角色与权限页的一个角色；builtin 是内置角色（不能改名、删除），is_admin 是系统管理员（固定拥有全部权限）。 */
export interface RoleRow {
    id: number;
    name: string;
    builtin: boolean;
    is_admin: boolean;
    users_count: number;
    permissions: string[];
}

/** 权限点分组（看板、订单、动销……），页面按组显示勾选框。 */
export interface PermissionGroup {
    name: string;
    items: { key: string; label: string }[];
}
