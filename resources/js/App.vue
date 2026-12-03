<template>
    <router-view />
    <ConfirmHost />
    <ToastHost />
</template>

<script setup lang="ts">
import ConfirmHost from '@/components/ui/ConfirmHost.vue';
import ToastHost from '@/components/ui/ToastHost.vue';
</script>
