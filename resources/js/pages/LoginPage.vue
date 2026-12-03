<template>
    <div class="login-wrap">
        <el-card class="login-card" shadow="always">
            <div class="title">
                <span class="logo">M</span>
                <div>
                    <h1>Meridian 运营系统</h1>
                    <p class="muted">武汉 · 深圳 共用</p>
                </div>
            </div>
            <el-form ref="formRef" :model="form" :rules="rules" label-position="top" @submit.prevent="submit">
                <el-form-item label="账号" prop="username">
                    <el-input v-model="form.username" autocomplete="username" placeholder="请输入账号" size="large" prefix-icon="User" />
                </el-form-item>
                <el-form-item label="密码" prop="password">
                    <el-input v-model="form.password" type="password" autocomplete="current-password" show-password
                        placeholder="请输入密码" size="large" prefix-icon="Lock" @keyup.enter="submit" />
                </el-form-item>
                <el-alert v-if="error" :title="error" type="error" show-icon :closable="false" class="err" />
                <el-button type="primary" size="large" :loading="loading" class="btn" native-type="submit">登录</el-button>
            </el-form>
            <p class="muted foot">忘记密码请联系系统管理员重置</p>
        </el-card>
    </div>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { FormInstance, FormRules } from 'element-plus';
import { errorText } from '@/api/http';
import { useAuth } from '@/stores/auth';

const auth = useAuth();
const router = useRouter();
const route = useRoute();
const formRef = ref<FormInstance>();
const form = reactive({ username: '', password: '' });
const rules: FormRules = {
    username: [{ required: true, message: '请输入账号', trigger: 'blur' }],
    password: [{ required: true, message: '请输入密码', trigger: 'blur' }],
};
const loading = ref(false);
const error = ref('');

async function submit() {
    if (!(await formRef.value?.validate().catch(() => false))) return;
    loading.value = true;
    error.value = '';
    try {
        const user = await auth.login(form.username.trim(), form.password);
        if (user.must_change_password) {
            router.replace({ name: 'change-password' });
        } else {
            const redirect = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/';
            router.replace(redirect);
        }
    } catch (e) {
        error.value = errorText(e);
    } finally {
        loading.value = false;
    }
}
</script>

<style scoped>
.login-wrap { min-height: 100vh; display: grid; place-items: center; background: linear-gradient(135deg, #1f2d3d 0%, #2b4a6f 100%); padding: 16px; }
.login-card { width: 100%; max-width: 380px; }
.title { display: flex; align-items: center; gap: 12px; margin-bottom: 20px; }
.title h1 { margin: 0; font-size: 20px; }
.title p { margin: 2px 0 0; font-size: 13px; }
.logo { width: 40px; height: 40px; border-radius: 8px; background: #409eff; color: #fff; display: grid; place-items: center; font-weight: 700; font-size: 20px; }
.btn { width: 100%; margin-top: 4px; }
.err { margin-bottom: 12px; }
.foot { text-align: center; font-size: 12px; margin: 16px 0 0; }
</style>
