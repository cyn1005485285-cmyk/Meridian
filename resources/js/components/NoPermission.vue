<template>
    <div class="error-panel">
        <Icon name="lock" />
        <h2>没有这个页面的权限</h2>
        <p>当前账号：{{ auth.user?.name }}（{{ auth.user?.roles.join('、') || '无角色' }}）。需要使用的话，请联系管理员调整角色。</p>
    </div>
</template>

<script setup lang="ts">
/** 没有页面权限时，在框架内容区显示的提示（不跳走，需求说明 v1 3.11）。 */
import Icon from './ui/Icon.vue';
import { useAuth } from '@/stores/auth';

const auth = useAuth();
</script>
