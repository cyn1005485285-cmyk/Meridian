<template>
    <router-view />
    <ConfirmHost />
    <ToastHost />
</template>

<script setup lang="ts">
/** 根组件：页面由路由决定；确认弹窗（ConfirmHost）和右下角提示（ToastHost）全局只放一份。 */
import ConfirmHost from '@/components/ui/ConfirmHost.vue';
import ToastHost from '@/components/ui/ToastHost.vue';
</script>
