<template>
    <OverlayPanel mode="modal" eyebrow="LAUNCH DATE" title="改上架日期" :sub="product.sku" @close="emit('close')">
        <Notice type="blue">只能改上架日期。可以填未来日期（计划上架），未到日期不判断无动销；清空表示没填。</Notice>
        <div class="field" style="margin-top: 12px">
            <label for="ld-v">上架日期</label>
            <input id="ld-v" v-model="value" class="input" type="date">
        </div>
        <div v-if="error" style="margin-top: 12px"><Notice type="bad">{{ error }}</Notice></div>
        <template #foot>
            <button class="btn" type="button" @click="emit('close')">取消</button>
            <button class="btn primary" type="button" :disabled="saving" @click="save"><Icon name="check" />保存</button>
        </template>
    </OverlayPanel>
</template>

<script setup lang="ts">
import { ref } from 'vue';
import OverlayPanel from '@/components/ui/OverlayPanel.vue';
import Notice from '@/components/ui/Notice.vue';
import Icon from '@/components/ui/Icon.vue';
import http, { errorText } from '@/api/http';
import type { ProductRow } from '@/types';

/**
 * 改上架日期弹窗（需求说明 v1.12 3.1、D-上架日期，原型 editLaunch）：给只有 products.launch_date、没有 products.manage 的人用，
 * 只有一个日期框，可以清空、可以填未来日期；后端记操作日志「上架日期 旧值 → 新值」。
 */
const props = defineProps<{ product: Pick<ProductRow, 'id' | 'sku' | 'launch_date'> }>();
const emit = defineEmits<{ close: []; saved: [p: ProductRow, before: string | null] }>();

/** 日期框的值（YYYY-MM-DD，空字符串表示清空）、保存出错的提示、是否正在保存。 */
const value = ref(props.product.launch_date ?? '');
const error = ref('');
const saving = ref(false);

/** 保存：成功后把新的商品数据和原来的日期交给列表页（列表页提示「旧值 → 新值」）。 */
async function save() {
    saving.value = true;
    error.value = '';
    try {
        const { data } = await http.put<ProductRow>(`/products/${props.product.id}/launch-date`, { launch_date: value.value || null });
        emit('saved', data, props.product.launch_date);
    } catch (e) {
        error.value = errorText(e);
    } finally {
        saving.value = false;
    }
}
</script>
