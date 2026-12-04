<template>
    <div class="login-shell">
        <LoginBrand />
        <div class="login-panel">
            <form class="login-card" novalidate @submit.prevent="submit">
                <p class="eyebrow">SIGN IN</p>
                <h1>登录 Meridian</h1>
                <p class="sub">用管理员给你的账号登录；首次登录需要先修改初始密码</p>
                <Notice v-if="error" type="bad">{{ error }}</Notice>
                <div class="field">
                    <label for="lg-user">账号</label>
                    <input id="lg-user" v-model="username" class="input" placeholder="账号" autocomplete="username" autofocus>
                </div>
                <div class="field">
                    <label for="lg-pwd">密码</label>
                    <input id="lg-pwd" v-model="password" class="input" type="password" placeholder="密码" autocomplete="current-password">
                </div>
                <button class="btn primary" type="submit" :disabled="loading"><Icon name="arrow-right" />登录</button>
                <div class="login-foot">连续输错 5 次密码，账号锁定 15 分钟；12 小时不操作自动退出。忘记密码请联系管理员重置。</div>
            </form>
        </div>
    </div>
</template>

<script setup lang="ts">
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import LoginBrand from '@/components/LoginBrand.vue';
import Notice from '@/components/ui/Notice.vue';
import Icon from '@/components/ui/Icon.vue';
import { errorText } from '@/api/http';
import { useAuth } from '@/stores/auth';

/** 登录（需求说明「已确认 v1」3.9） */
const auth = useAuth();
const route = useRoute();
const router = useRouter();
/** 表单：账号、密码，错误提示，是否正在提交。 */
const username = ref('');
const password = ref('');
const error = ref('');
const loading = ref(false);

/**
 * 登录：账号或密码没填时直接提示；成功后需要改初始密码的先去改密码页，
 * 否则回到登录前要去的页面（只认站内路径、且有权限），没有就进菜单里第一个有权限的页面。
 */
async function submit() {
    if (!username.value.trim() || !password.value) {
        error.value = '请输入账号和密码';
        return;
    }
    loading.value = true;
    error.value = '';
    try {
        const user = await auth.login(username.value.trim(), password.value);
        if (user.must_change_password) {
            await router.replace({ name: 'change-password' });
            return;
        }
        // 回到登录前要去的页面；没有或没有权限时进菜单里第一个有权限的页面
        const redirect = typeof route.query.redirect === 'string' ? route.query.redirect : '';
        const target = redirect.startsWith('/') && !redirect.startsWith('//') ? router.resolve(redirect) : null;
        if (target && target.name && auth.canOpen(target.meta)) await router.replace(target.fullPath);
        else await router.replace({ name: 'home' });
    } catch (e) {
        error.value = errorText(e);
    } finally {
        loading.value = false;
    }
}
</script>
