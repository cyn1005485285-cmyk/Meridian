<template>
    <el-container class="shell">
        <el-aside :width="collapsed ? '64px' : '208px'" class="aside">
            <div class="brand" @click="router.push({ name: 'home' })">
                <span class="logo">M</span>
                <span v-show="!collapsed" class="brand-name">Meridian 运营系统</span>
            </div>
            <el-menu :default-active="String(route.name)" :collapse="collapsed" router background-color="#1f2d3d"
                text-color="#bfcbd9" active-text-color="#ffffff" class="menu">
                <template v-for="item in menu" :key="item.key">
                    <el-sub-menu v-if="item.children" :index="item.key">
                        <template #title>
                            <el-icon><component :is="item.icon" /></el-icon>
                            <span>{{ item.title }}</span>
                        </template>
                        <el-menu-item v-for="c in item.children" :key="c.key" :index="c.key" :route="{ name: c.key }">
                            <el-icon><component :is="c.icon" /></el-icon>
                            <span>{{ c.title }}</span>
                        </el-menu-item>
                    </el-sub-menu>
                    <el-menu-item v-else :index="item.key" :route="{ name: item.key }">
                        <el-icon><component :is="item.icon" /></el-icon>
                        <template #title>{{ item.title }}</template>
                    </el-menu-item>
                </template>
            </el-menu>
        </el-aside>
        <el-container>
            <el-header class="header">
                <el-button text :icon="collapsed ? 'Expand' : 'Fold'" @click="collapsed = !collapsed" />
                <span class="crumb">{{ route.meta.group ? `${route.meta.group} / ` : '' }}{{ route.meta.title }}</span>
                <div class="spacer" />
                <el-dropdown trigger="click" @command="onCommand">
                    <span class="user">
                        <el-icon><UserFilled /></el-icon>
                        {{ auth.user?.name }}
                        <span class="muted">（{{ auth.user?.roles.join('、') || '未分配角色' }}{{ auth.user?.branch ? ` · ${auth.user.branch}` : '' }}）</span>
                        <el-icon><ArrowDown /></el-icon>
                    </span>
                    <template #dropdown>
                        <el-dropdown-menu>
                            <el-dropdown-item command="password" icon="Key">修改密码</el-dropdown-item>
                            <el-dropdown-item command="logout" icon="SwitchButton" divided>退出登录</el-dropdown-item>
                        </el-dropdown-menu>
                    </template>
                </el-dropdown>
            </el-header>
            <el-main class="main">
                <router-view />
            </el-main>
        </el-container>
    </el-container>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { appRoutes } from '@/router';
import { useAuth } from '@/stores/auth';

interface MenuItem {
    key: string;
    title: string;
    icon: string;
    children?: MenuItem[];
}

const route = useRoute();
const router = useRouter();
const auth = useAuth();
const collapsed = ref(false);

/** 菜单按权限生成：没有权限的页面不显示；同一分组的页面收进子菜单 */
const menu = computed<MenuItem[]>(() => {
    const out: MenuItem[] = [];
    const groups = new Map<string, MenuItem>();
    for (const r of appRoutes) {
        const perm = r.meta?.perm as string | string[] | undefined;
        if (perm && !auth.can(perm)) continue;
        const item: MenuItem = { key: String(r.name), title: String(r.meta?.title), icon: String(r.meta?.icon ?? 'Document') };
        const group = r.meta?.group as string | undefined;
        if (!group) {
            out.push(item);
            continue;
        }
        let g = groups.get(group);
        if (!g) {
            g = { key: `group:${group}`, title: group, icon: 'Setting', children: [] };
            groups.set(group, g);
            out.push(g);
        }
        g.children!.push(item);
    }
    return out;
});

async function onCommand(cmd: string) {
    if (cmd === 'password') {
        router.push({ name: 'change-password' });
    } else if (cmd === 'logout') {
        await auth.logout();
        router.replace({ name: 'login' });
    }
}
</script>

<style scoped>
.shell { height: 100vh; }
.aside { background: var(--mx-aside); transition: width 0.2s; overflow-x: hidden; }
.brand { height: 56px; display: flex; align-items: center; gap: 10px; padding: 0 16px; color: #fff; cursor: pointer; white-space: nowrap; }
.logo { width: 30px; height: 30px; border-radius: 6px; background: #409eff; display: grid; place-items: center; font-weight: 700; flex: none; }
.brand-name { font-weight: 600; }
.menu { border-right: none; }
.header { display: flex; align-items: center; gap: 8px; background: #fff; border-bottom: 1px solid #e4e7ed; height: 56px; }
.crumb { font-size: 14px; color: #606266; }
.spacer { flex: 1; }
.user { display: inline-flex; align-items: center; gap: 4px; cursor: pointer; font-size: 14px; }
.main { padding: 0; overflow: auto; }
</style>
