<template>
    <div class="toast-root">
        <div v-for="t in toasts" :key="t.id" class="toast" :class="[t.type, { out: t.out }]">
            <Icon :name="t.type === 'error' ? 'error' : t.type === 'warn' ? 'alert' : 'check-circle'" />
            <div>{{ t.message }}</div>
        </div>
    </div>
</template>

<script setup lang="ts">
/** 右下角提示的显示位置（App.vue 里放一份）。页面里调用 toast() 弹出，见 composables/toast.ts。 */
import Icon from './Icon.vue';
import { toasts } from '@/composables/toast';
</script>
