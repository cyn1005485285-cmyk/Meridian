<template>
    <div class="mini-kpis auto">
        <div v-for="k in items" :key="k.key" class="mini-kpi" :class="[k.cls, { click: k.clickable, on: k.on }]"
            :role="k.clickable ? 'button' : undefined" @click="k.clickable && emit('pick', k.key)">
            <small>{{ k.label }}</small>
            <strong>{{ typeof k.value === 'number' ? k.value.toLocaleString('en-US') : k.value }}</strong>
            <span v-if="k.unit">{{ k.unit }}</span>
        </div>
    </div>
</template>

<script setup lang="ts">
/**
 * 一排小统计卡（规划包 mini-kpi，原型 kpis()）。cls 是颜色（good / info / warn / bad / mute）；
 * clickable 的卡片可以点（如商品清单的「资料不全」「缺上架日期」、导入预览按状态筛选），on 表示当前选中。
 */
export interface KpiItem {
    key: string;
    label: string;
    value: number | string;
    unit?: string;
    cls?: string;
    clickable?: boolean;
    on?: boolean;
}

defineProps<{ items: KpiItem[] }>();
const emit = defineEmits<{ pick: [key: string] }>();
</script>
