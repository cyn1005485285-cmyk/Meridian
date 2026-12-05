<template>
    <span class="missing" :title="tip">缺项</span>
</template>

<script setup lang="ts">
/** 缺项：灰色虚线框，鼠标悬停说明缺什么（需求说明 2.3）。 */
defineProps<{ tip: string }>();
</script>
