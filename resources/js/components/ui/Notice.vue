<template>
    <div class="notice" :class="type"><Icon :name="ICONS[type]" /><div><slot /></div></div>
</template>

<script setup lang="ts">
import Icon from './Icon.vue';

export type NoticeType = '' | 'good' | 'warn' | 'bad' | 'blue';
const ICONS: Record<NoticeType, string> = { '': 'info', good: 'check-circle', warn: 'alert', bad: 'error', blue: 'info' };
/** 提示条：灰（口径说明）、绿（规则、成功）、黄（风险）、红（拦截、错误）、蓝（公式） */
withDefaults(defineProps<{ type?: NoticeType }>(), { type: '' });
</script>
