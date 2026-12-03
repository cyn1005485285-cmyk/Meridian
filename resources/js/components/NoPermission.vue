<template>
    <div class="error-panel">
        <Icon name="lock" />
        <h2>没有这个页面的权限</h2>
        <p>当前账号：{{ auth.user?.name }}（{{ auth.user?.roles.join('、') || '无角色' }}）。需要使用的话，请联系管理员调整角色。</p>
    </div>
</template>

<script setup lang="ts">
import Icon from './ui/Icon.vue';
import { useAuth } from '@/stores/auth';

const auth = useAuth();
</script>
