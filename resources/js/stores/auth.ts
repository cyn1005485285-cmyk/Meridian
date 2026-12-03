import { defineStore } from 'pinia';
import http from '@/api/http';
import { MENU } from '@/menu';
import type { Profile } from '@/types';

export const ADMIN_ROLE = '系统管理员';

export const useAuth = defineStore('auth', {
    state: () => ({
        user: null as Profile | null,
        loaded: false,
    }),
    getters: {
        isAdmin: (s) => s.user?.roles.includes(ADMIN_ROLE) ?? false,
    },
    actions: {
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
        async login(username: string, password: string): Promise<Profile> {
            const { data } = await http.post<Profile>('/auth/login', { username, password });
            this.user = data;
            this.loaded = true;
            return data;
        },
        async logout(): Promise<void> {
            try {
                await http.post('/auth/logout');
            } finally {
                this.user = null;
            }
        },
        setUser(user: Profile) {
            this.user = user;
        },
    },
});
