/** 前端路由：登录、改密码两个独立页面，其余页面都在框架（MainLayout）里。 */
import { createRouter, createWebHistory, type RouteLocationRaw } from 'vue-router';
import { useAuth } from '@/stores/auth';

/** 「导入记录」的入口权限：有任一导入权限或 batches.view_all 就能进（需求说明 v1.13 3.5）。 */
const IMPORT_RECORDS_PERMS = ['import.shipping', 'import.inventory', 'products.manage', 'batches.view_all'];

/**
 * meta.title：页面标题（浏览器标签和顶栏面包屑）；meta.perm / meta.adminOnly：进入页面需要的权限，
 * 和 menu.ts 保持一致。没有权限时不跳走，框架里显示「没有这个页面的权限」（需求说明 v1 3.11）。
 */
const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/login', name: 'login', component: () => import('@/pages/LoginPage.vue'), meta: { public: true, title: '登录' } },
        { path: '/change-password', name: 'change-password', component: () => import('@/pages/ChangePasswordPage.vue'), meta: { title: '修改密码' } },
        {
            path: '/',
            component: () => import('@/layouts/MainLayout.vue'),
            children: [
                // 首页不是页面：守卫里转到菜单里第一个有权限的页面，一个都没有时进欢迎页（需求说明 v1.1 3.11，D-欢迎页）
                { path: '', name: 'home', component: () => import('@/pages/WelcomePage.vue'), meta: { title: '欢迎' } },
                { path: 'welcome', name: 'welcome', component: () => import('@/pages/WelcomePage.vue'), meta: { title: '欢迎' } },
                {
                    path: 'products', name: 'products', component: () => import('@/pages/products/ProductsPage.vue'),
                    meta: { title: '商品清单', perm: 'products.view' },
                },
                {
                    path: 'imports/shipping', name: 'import-shipping', component: () => import('@/pages/imports/ShippingImportPage.vue'),
                    meta: { title: '导入发货表', perm: 'import.shipping' },
                },
                {
                    path: 'imports/inventory', name: 'import-inventory', component: () => import('@/pages/imports/InventoryImportPage.vue'),
                    meta: { title: '导入库存表', perm: 'import.inventory' },
                },
                {
                    path: 'stock', name: 'stock', component: () => import('@/pages/stock/StockPage.vue'),
                    meta: { title: '库存', perm: 'inventory.view' },
                },
                {
                    path: 'imports/products', name: 'import-products', component: () => import('@/pages/imports/ProductImportPage.vue'),
                    meta: { title: '导入商品清单', perm: 'products.manage' },
                },
                {
                    path: 'imports/records', name: 'import-records', component: () => import('@/pages/imports/ImportRecordsPage.vue'),
                    meta: { title: '导入记录', perm: IMPORT_RECORDS_PERMS },
                },
                {
                    path: 'imports/records/:id', name: 'import-batch', component: () => import('@/pages/imports/ImportBatchPage.vue'),
                    // menu：侧栏高亮「导入记录」
                    meta: { title: '导入记录 / 批次详情', perm: IMPORT_RECORDS_PERMS, menu: 'import-records' },
                },
                {
                    path: 'system/users', name: 'users', component: () => import('@/pages/system/UsersPage.vue'),
                    meta: { title: '用户管理', perm: 'admin.users' },
                },
                {
                    path: 'system/roles', name: 'roles', component: () => import('@/pages/system/RolesPage.vue'),
                    meta: { title: '角色与权限', adminOnly: true },
                },
                // 原来的「权限管理」并进了「角色与权限」的「权限总览」页签
                { path: 'system/permissions', redirect: { name: 'roles', query: { tab: 'matrix' } } },
            ],
        },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

router.beforeEach(async (to): Promise<boolean | RouteLocationRaw> => {
    const auth = useAuth();
    if (!auth.loaded) await auth.fetchMe();
    if (to.meta.public) {
        if (to.name === 'login' && auth.user) return { name: 'home' };
        return true;
    }
    if (!auth.user) return { name: 'login', query: to.fullPath === '/' ? {} : { redirect: to.fullPath } };
    if (auth.user.must_change_password && to.name !== 'change-password') return { name: 'change-password' };
    if (to.name === 'home') return { name: auth.firstPage() ?? 'welcome', replace: true };
    return true;
});

router.afterEach((to, _from, failure) => {
    if (failure) return; // 导航被取消（如有未保存的改动时选了「取消」），标题不变
    document.title = `${to.meta.title ? `${String(to.meta.title)} · ` : ''}Meridian`;
});

export default router;
