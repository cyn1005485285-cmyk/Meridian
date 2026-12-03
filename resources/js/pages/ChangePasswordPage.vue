<template>
    <div class="wrap">
        <el-card class="card">
            <template #header>
                <div class="head">
                    <span>修改密码</span>
                    <el-button v-if="!forced" text @click="router.back()">返回</el-button>
                </div>
            </template>
            <el-alert v-if="forced" type="warning" show-icon :closable="false" class="tip"
                title="首次登录或密码已被管理员重置，请先设置自己的新密码" />
            <el-form ref="formRef" :model="form" :rules="rules" label-width="96px" @submit.prevent="submit">
                <el-form-item label="当前密码" prop="current_password">
                    <el-input v-model="form.current_password" type="password" show-password autocomplete="current-password" />
                </el-form-item>
                <el-form-item label="新密码" prop="password">
                    <el-input v-model="form.password" type="password" show-password autocomplete="new-password" />
                </el-form-item>
                <el-form-item label="确认新密码" prop="password_confirmation">
                    <el-input v-model="form.password_confirmation" type="password" show-password autocomplete="new-password" />
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" :loading="loading" native-type="submit">保存新密码</el-button>
                    <el-button v-if="forced" @click="logout">退出登录</el-button>
                </el-form-item>
            </el-form>
            <p class="muted rule">新密码至少 8 位，需同时包含字母和数字，且不能与当前密码相同。</p>
        </el-card>
    </div>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage, type FormInstance, type FormRules } from 'element-plus';
import http, { errorText } from '@/api/http';
import { useAuth } from '@/stores/auth';
import type { Profile } from '@/types';

const auth = useAuth();
const router = useRouter();
const forced = computed(() => !!auth.user?.must_change_password);
const formRef = ref<FormInstance>();
const form = reactive({ current_password: '', password: '', password_confirmation: '' });
const loading = ref(false);

const rules: FormRules = {
    current_password: [{ required: true, message: '请输入当前密码', trigger: 'blur' }],
    password: [
        { required: true, message: '请输入新密码', trigger: 'blur' },
        {
            validator: (_r, v: string, cb) => (v.length >= 8 && /[A-Za-z]/.test(v) && /\d/.test(v) ? cb() : cb(new Error('至少 8 位，需同时包含字母和数字'))),
            trigger: 'blur',
        },
    ],
    password_confirmation: [
        { required: true, message: '请再次输入新密码', trigger: 'blur' },
        { validator: (_r, v: string, cb) => (v === form.password ? cb() : cb(new Error('两次输入的新密码不一致'))), trigger: 'blur' },
    ],
};

async function submit() {
    if (!(await formRef.value?.validate().catch(() => false))) return;
    loading.value = true;
    try {
        const { data } = await http.post<Profile>('/auth/password', form);
        auth.setUser(data);
        ElMessage.success('密码已修改');
        router.replace({ name: 'home' });
    } catch (e) {
        ElMessage.error(errorText(e));
    } finally {
        loading.value = false;
    }
}

async function logout() {
    await auth.logout();
    router.replace({ name: 'login' });
}
</script>

<style scoped>
.wrap { min-height: 100vh; display: grid; place-items: center; padding: 16px; }
.card { width: 100%; max-width: 460px; }
.head { display: flex; justify-content: space-between; align-items: center; }
.tip { margin-bottom: 16px; }
.rule { font-size: 12px; margin: 0; }
</style>
