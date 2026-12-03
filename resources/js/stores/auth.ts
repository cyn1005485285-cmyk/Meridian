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
