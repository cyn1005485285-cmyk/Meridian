<template>
    <div class="steps">
        <template v-for="(t, i) in labels" :key="t">
            <svg v-if="i" class="pipe-arrow"><use href="#i-chevron-right" /></svg>
            <span class="step" :class="i + 1 < cur ? 'done' : i + 1 === cur ? 'on' : ''"><b>{{ i + 1 < cur ? '✓' : i + 1 }}</b>{{ t }}</span>
        </template>
    </div>
</template>

<script setup lang="ts">
/** 步骤条（规划包 steps，原型 steps()）：导入流程「上传文件 →（选择业务页）→ 校验预览 → 完成」，cur 从 1 开始。 */
defineProps<{ labels: string[]; cur: number }>();
</script>
