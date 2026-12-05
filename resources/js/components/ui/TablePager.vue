<template>
    <div class="table-foot">
        <span>共 {{ total.toLocaleString('en-US') }} 条<template v-if="extra"> · {{ extra }}</template></span>
        <div class="pager">
            <button type="button" :disabled="page <= 1" aria-label="上一页" @click="emit('go', page - 1)">‹</button>
            <span>{{ page }} / {{ pages }}</span>
            <button type="button" :disabled="page >= pages" aria-label="下一页" @click="emit('go', page + 1)">›</button>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

/** 表格卡片底部：总条数和翻页（原型 pagerFoot()）。 */
const props = defineProps<{ total: number; page: number; size: number; extra?: string }>();
const emit = defineEmits<{ go: [page: number] }>();

/** 总页数，至少 1 页。 */
const pages = computed(() => Math.max(1, Math.ceil(props.total / props.size)));
</script>
