<template>
    <div class="login-shell">
        <LoginBrand />
        <div class="login-panel">
            <form class="login-card" novalidate @submit.prevent="save">
                <p class="eyebrow">{{ forced ? 'FIRST SIGN-IN' : 'CHANGE PASSWORD' }}</p>
                <h1>{{ forced ? '先修改初始密码' : '修改密码' }}</h1>
                <p class="sub">{{ auth.user?.name }}（{{ auth.user?.username }}）{{ forced ? ' · 修改前不能使用其他功能' : '' }}</p>
                <Notice v-if="error" type="bad">{{ error }}</Notice>
                <div class="field">
                    <label for="cp-cur">当前密码<em>*</em></label>
                    <input id="cp-cur" v-model="current" class="input" type="password" autocomplete="current-password" :placeholder="forced ? '管理员给你的初始密码' : ''">
                </div>
                <div class="field">
                    <label for="cp-p1">新密码<em>*</em></label>
                    <input id="cp-p1" v-model="next" class="input" type="password" autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="cp-p2">确认新密码<em>*</em></label>
                    <input id="cp-p2" v-model="confirm" class="input" type="password" autocomplete="new-password">
                </div>
                <div class="pwd-rules">
                    <span v-for="r in rules" :key="r.text" :class="{ ok: r.ok }"><i />{{ r.text }}</span>
                </div>
                <button class="btn primary" type="submit" :disabled="!ready || loading"><Icon name="check" />保存新密码</button>
                <div class="login-foot">
                    <span v-if="forced" class="link" @click="logout">退出登录</span>
                    <router-link v-else class="link" :to="{ name: 'home' }">返回</router-link>
                </div>
            </form>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import LoginBrand from '@/components/LoginBrand.vue';
import Notice from '@/components/ui/Notice.vue';
import Icon from '@/components/ui/Icon.vue';
import http, { errorText } from '@/api/http';
import { toast } from '@/composables/toast';
import { useAuth } from '@/stores/auth';
import type { Profile } from '@/types';

/**
 * 首次改密码 / 修改密码（需求说明「已确认 v1」3.10）。规则和接口一致：
 * 至少 8 位、包含字母、包含数字、和当前密码不同、两次一致；全部满足才能保存。
 */
const auth = useAuth();
const router = useRouter();
/** 是不是首次登录、被要求必须改密码（这时只能改密码或退出）。 */
const forced = computed(() => !!auth.user?.must_change_password);
/** 表单：当前密码、新密码、确认新密码，错误提示，是否正在提交。 */
const current = ref('');
const next = ref('');
const confirm = ref('');
const error = ref('');
const loading = ref(false);

/** 新密码规则逐条检查，页面上实时打勾。 */
const rules = computed(() => [
    { text: '至少 8 位', ok: next.value.length >= 8 },
    { text: '包含字母', ok: /[A-Za-z]/.test(next.value) },
    { text: '包含数字', ok: /\d/.test(next.value) },
    { text: '和当前密码不同', ok: !!next.value && next.value !== current.value },
    { text: '两次输入一致', ok: !!next.value && next.value === confirm.value },
]);
/** 当前密码填了、且规则全部满足时才能保存。 */
const ready = computed(() => !!current.value && rules.value.every((r) => r.ok));

/** 提交修改：成功后更新本地用户信息（去掉必须改密标记），进入首页。 */
async function save() {
    if (!ready.value) return;
    loading.value = true;
    error.value = '';
    try {
        const { data } = await http.post<Profile>('/auth/password', {
            current_password: current.value, password: next.value, password_confirmation: confirm.value,
        });
        auth.setUser(data);
        toast('密码已修改');
        await router.replace({ name: 'home' });
    } catch (e) {
        error.value = errorText(e);
    } finally {
        loading.value = false;
    }
}

/** 首次改密时不想改，可以退出登录。 */
async function logout() {
    await auth.logout();
    await router.replace({ name: 'login' });
}
</script>
