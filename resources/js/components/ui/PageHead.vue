<template>
    <div class="page-head">
        <div>
            <p class="eyebrow">{{ eyebrow }}</p>
            <h1>{{ title }}</h1>
            <p v-if="sub.length" class="sub">
                <template v-for="(s, i) in sub" :key="i"><span v-if="i" class="dot-sep" />{{ s }}</template>
            </p>
        </div>
        <div class="page-actions"><slot name="actions" /></div>
    </div>
</template>

<script setup lang="ts">
/** 页头：绿色英文小字 + 大标题 + 用圆点分隔的说明，右侧放页面操作 */
withDefaults(defineProps<{ eyebrow: string; title: string; sub?: string[] }>(), { sub: () => [] });
</script>
