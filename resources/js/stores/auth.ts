import { defineStore } from 'pinia';
import http from '@/api/http';
import type { Profile } from '@/types';

export const useAuth = defineStore('auth', {
    state: () => ({
        user: null as Profile | null,
        loaded: false,
    }),
    getters: {
        isAdmin: (s) => s.user?.roles.includes('系统管理员') ?? false,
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
