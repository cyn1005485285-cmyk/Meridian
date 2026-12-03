import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import { useAuth } from '@/stores/auth';

/** 菜单与路由共用：meta.perm 为进入页面需要的权限（任一即可） */
export const appRoutes: RouteRecordRaw[] = [
    { path: '', name: 'home', component: () => import('@/pages/HomePage.vue'), meta: { title: '首页', icon: 'HomeFilled' } },
    {
        path: 'system/users', name: 'users', component: () => import('@/pages/system/UsersPage.vue'),
        meta: { title: '用户管理', group: '系统管理', icon: 'User', perm: 'admin.users' },
    },
    {
        path: 'system/roles', name: 'roles', component: () => import('@/pages/system/RolesPage.vue'),
        meta: { title: '角色管理', group: '系统管理', icon: 'Avatar', perm: 'admin.roles' },
    },
    {
        path: 'system/permissions', name: 'permissions', component: () => import('@/pages/system/PermissionsPage.vue'),
        meta: { title: '权限管理', group: '系统管理', icon: 'Lock', perm: 'admin.roles' },
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/login', name: 'login', component: () => import('@/pages/LoginPage.vue'), meta: { public: true, title: '登录' } },
        { path: '/change-password', name: 'change-password', component: () => import('@/pages/ChangePasswordPage.vue'), meta: { title: '修改密码', bare: true } },
        { path: '/', component: () => import('@/layouts/MainLayout.vue'), children: appRoutes },
        { path: '/:pathMatch(.*)*', name: 'not-found', component: () => import('@/pages/NotFoundPage.vue'), meta: { public: true, title: '页面不存在' } },
    ],
});

router.beforeEach(async (to) => {
    const auth = useAuth();
    if (!auth.loaded) await auth.fetchMe();
    if (to.meta.public) {
        if (to.name === 'login' && auth.user) return { name: 'home' };
        return true;
    }
    if (!auth.user) return { name: 'login', query: { redirect: to.fullPath } };
    if (auth.user.must_change_password && to.name !== 'change-password') return { name: 'change-password' };
    const perm = to.meta.perm as string | string[] | undefined;
    if (perm && !auth.can(perm)) return { name: 'home', query: { denied: String(to.meta.title ?? '') } };
    return true;
});

router.afterEach((to, _from, failure) => {
    if (failure) return; // 导航被取消（如有未保存的改动时选了「取消」），标题不变
    document.title = `${to.meta.title ? `${String(to.meta.title)} - ` : ''}Meridian 运营系统`;
});

export default router;
