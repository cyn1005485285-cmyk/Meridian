<template>
    <span class="pill" :class="[type, { 'no-dot': noDot }]"><slot /></span>
</template>

<script setup lang="ts">
/** 状态标签：good / info / warn / bad / mute */
withDefaults(defineProps<{ type?: string; noDot?: boolean }>(), { type: '', noDot: false });
</script>
