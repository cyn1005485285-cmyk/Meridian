/** 登录状态（Pinia）：当前用户、权限判断、登录后进哪个页面。页面和路由守卫都从这里判断权限。 */
import { defineStore } from 'pinia';
import http from '@/api/http';
import { MENU } from '@/menu';
import type { Profile } from '@/types';

/** 「系统管理员」角色名，和后端 Permissions::ROLE_ADMIN 一致。 */
export const ADMIN_ROLE = '系统管理员';

/** 用法：const auth = useAuth(); auth.user、auth.isAdmin、auth.can('admin.users')。 */
export const useAuth = defineStore('auth', {
    state: () => ({
        user: null as Profile | null,
        loaded: false,
    }),
    getters: {
        isAdmin: (s) => s.user?.roles.includes(ADMIN_ROLE) ?? false,
    },
    actions: {
        /** 有没有某个权限点；传数组时有其中任一个即可。系统管理员的权限列表由后端给全。 */
        can(permission: string | string[]): boolean {
            const list = Array.isArray(permission) ? permission : [permission];
            return !!this.user && list.some((p) => this.user!.permissions.includes(p));
        },
        /** 页面能不能进：meta.adminOnly 只看是否系统管理员；meta.perm 有其中任一权限即可 */
        canOpen(meta: Record<string | number | symbol, unknown> | undefined): boolean {
            if (meta?.adminOnly) return this.isAdmin;
            const perm = meta?.perm as string | string[] | undefined;
            return !perm || this.can(perm);
        },
        /** 登录后进入的页面：菜单里第一个有权限的页面；一个都没有时返回 null */
        firstPage(): string | null {
            for (const g of MENU) {
                const item = g.items.find((i) => this.canOpen({ perm: i.perm, adminOnly: i.adminOnly }));
                if (item) return item.name;
            }
            return null;
        },
        /** 向后端取当前登录用户；没登录（401）时 user 为空。路由守卫在第一次导航时调用。 */
        async fetchMe(): Promise<Profile | null> {
            try {
                const { data } = await http.get<Profile>('/auth/me');
                this.user = data;
            } catch {
                this.user = null;
            }
            this.loaded = true;
            return this.user;
        },
        /** 账号密码登录，成功后保存当前用户。 */
        async login(username: string, password: string): Promise<Profile> {
            const { data } = await http.post<Profile>('/auth/login', { username, password });
            this.user = data;
            this.loaded = true;
            return data;
        },
        /** 退出登录；接口失败也清掉本地的登录状态。 */
        async logout(): Promise<void> {
            try {
                await http.post('/auth/logout');
            } finally {
                this.user = null;
            }
        },
        /** 改密码等接口返回新的用户信息后，更新本地保存的。 */
        setUser(user: Profile) {
            this.user = user;
        },
    },
});
