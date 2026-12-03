<template>
    <div class="toast-root">
        <div v-for="t in toasts" :key="t.id" class="toast" :class="[t.type, { out: t.out }]">
            <Icon :name="t.type === 'error' ? 'error' : t.type === 'warn' ? 'alert' : 'check-circle'" />
            <div>{{ t.message }}</div>
        </div>
    </div>
</template>

<script setup lang="ts">
import Icon from './Icon.vue';
import { toasts } from '@/composables/toast';
</script>
