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
}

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

export interface StoreOption {
    id: number;
    code: string;
    name: string;
    platform: string | null;
    is_active: boolean;
}

export interface WarehouseOption {
    id: number;
    name: string;
    kind: 'overseas' | 'platform';
    is_active: boolean;
}

export interface RoleRow {
    id: number;
    name: string;
    builtin: boolean;
    is_admin: boolean;
    users_count: number;
    permissions: string[];
}

export interface PermissionGroup {
    name: string;
    items: { key: string; label: string }[];
}
