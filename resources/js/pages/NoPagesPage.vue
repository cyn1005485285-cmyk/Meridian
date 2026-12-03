<template>
    <div class="error-panel">
        <Icon name="info" />
        <h2>还没有可以打开的页面</h2>
        <p>当前账号：{{ auth.user?.name }}（{{ auth.user?.roles.join('、') || '无角色' }}）。你需要的功能上线后会出现在左侧菜单；如果需要开通，请联系管理员分配角色。</p>
    </div>
</template>

<script setup lang="ts">
import Icon from '@/components/ui/Icon.vue';
import { useAuth } from '@/stores/auth';

/** 登录后菜单里一个能打开的页面都没有时显示（例如只有业务权限、而业务页面还没上线） */
const auth = useAuth();
</script>
