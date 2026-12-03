<template>
    <svg aria-hidden="true"><use :href="`#i-${name}`" /></svg>
</template>

<script setup lang="ts">
/** 规划包的线性图标（resources/svg/icons.svg，在 app.blade.php 里内嵌） */
defineProps<{ name: string }>();
</script>
