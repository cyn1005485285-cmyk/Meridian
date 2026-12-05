<template>
    <div v-if="queue && !queue.alive" style="margin-bottom: 14px">
        <Notice type="warn">后台任务没有在运行：超过 {{ queue.sync_max_mb }}MB 的文件会一直排队（处理中），请联系管理员启动后台任务。</Notice>
    </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue';
import Notice from '@/components/ui/Notice.vue';
import http from '@/api/http';

/**
 * 导入页面顶部的提示（需求说明 v1.13 3.2「后台任务没在运行时页面顶部提示」，规划）：
 * 大文件放后台任务处理，后台任务没在运行时，大文件会一直停在「处理中」。小文件当场处理，不受影响。
 */
const queue = ref<{ alive: boolean; pending: number; sync_max_mb: number } | null>(null);

/** 打开页面时查一次后台任务是否在运行（/api/meta 的 queue）。查不到就不提示。 */
onMounted(async () => {
    try {
        const { data } = await http.get<{ queue: { alive: boolean; pending: number; sync_max_mb: number } }>('/meta');
        queue.value = data.queue;
    } catch {
        queue.value = null;
    }
});
</script>
