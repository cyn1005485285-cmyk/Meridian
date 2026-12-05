<template>
    <div class="app-shell">
        <aside class="sidebar" :class="{ open: navOpen }">
            <BrandMark />
            <div class="org">
                <span class="org-avatar">{{ user?.branch ? user.branch.slice(0, 1) : 'M' }}</span>
                <div class="org-copy">
                    <strong>{{ user?.branch || '总部' }} · {{ user?.roles.join('、') || '无角色' }}</strong>
                    <small><span class="live-dot" />店铺 {{ scopeText(user?.all_stores, user?.store_count) }} · 仓库 {{ scopeText(user?.all_warehouses, user?.warehouse_count) }}</small>
                </div>
            </div>
            <nav class="nav">
                <template v-for="g in menu" :key="g.label">
                    <div class="nav-label">{{ g.label }}</div>
                    <router-link v-for="i in g.items" :key="i.name" class="nav-item" :class="{ active: route.name === i.name || route.meta.menu === i.name }" :to="{ name: i.name }">
                        <Icon :name="i.icon" /><span>{{ i.title }}</span>
                    </router-link>
                </template>
            </nav>
        </aside>

        <div class="workspace" @click="navOpen && (navOpen = false)">
            <header class="topbar">
                <button class="mobile-menu" type="button" aria-label="打开菜单" @click.stop="navOpen = !navOpen"><Icon name="menu" /></button>
                <div class="crumb">
                    <span class="crumb-root">工作台</span><span class="crumb-sep">/</span><span>{{ route.meta.title }}</span>
                </div>
                <div class="top-actions">
                    <div ref="chip" class="user-chip" @click="userMenu = !userMenu">
                        <span class="avatar">{{ user?.name.slice(0, 1) }}</span>
                        <span class="who"><b>{{ user?.name }}</b><small>{{ user?.username }}</small></span>
                        <div v-if="userMenu" class="menu-pop" @click.stop>
                            <button type="button" @click="goPassword"><Icon name="key" />修改密码</button>
                            <div class="sep" />
                            <button type="button" @click="logout"><Icon name="logout" />退出登录</button>
                        </div>
                    </div>
                </div>
            </header>
            <main class="main">
                <div :key="route.path" class="page">
                    <router-view v-if="auth.canOpen(route.meta)" />
                    <NoPermission v-else />
                </div>
            </main>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import BrandMark from '@/components/BrandMark.vue';
import NoPermission from '@/components/NoPermission.vue';
import Icon from '@/components/ui/Icon.vue';
import { MENU } from '@/menu';
import { useAuth } from '@/stores/auth';

/** 整体框架（需求说明「已确认 v1」3.11、2.4）：深绿侧栏 + 顶栏 + 内容区 */
const auth = useAuth();
const route = useRoute();
const router = useRouter();
/** 当前登录用户。 */
const user = computed(() => auth.user);

/** 侧栏菜单：只显示有权限的页面，整组都没有权限的分组不显示。 */
const menu = computed(() => MENU
    .map((g) => ({ label: g.label, items: g.items.filter((i) => auth.canOpen({ perm: i.perm, adminOnly: i.adminOnly })) }))
    .filter((g) => g.items.length > 0));

/** 侧栏机构卡片里的店铺、仓库范围：「全部」或「N 个」。 */
function scopeText(all: boolean | undefined, count: number | undefined): string {
    return all ? '全部' : `${count ?? 0} 个`;
}

// 窄屏时侧栏收起，点顶栏左侧按钮展开；切换页面后收起
const navOpen = ref(false);
watch(() => route.fullPath, () => { navOpen.value = false; });

// 右上角用户菜单：点别处收起
const userMenu = ref(false);
/** 右上角用户头像区域，用来判断点击是不是落在它外面。 */
const chip = ref<HTMLElement>();
/** 点用户菜单以外的地方时收起菜单。 */
function onDocClick(e: MouseEvent) {
    if (userMenu.value && chip.value && !chip.value.contains(e.target as Node)) userMenu.value = false;
}
onMounted(() => document.addEventListener('click', onDocClick));
onBeforeUnmount(() => document.removeEventListener('click', onDocClick));

/** 用户菜单「修改密码」。 */
function goPassword() {
    userMenu.value = false;
    router.push({ name: 'change-password' });
}

/** 用户菜单「退出登录」：退出后回到登录页。 */
async function logout() {
    userMenu.value = false;
    await auth.logout();
    router.replace({ name: 'login' });
}
</script>
