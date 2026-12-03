<template>
    <OverlayPanel v-if="state" mode="modal" :eyebrow="state.eyebrow" :title="state.title" :sub="state.sub" @close="closeConfirm(false)">
        <Notice :type="state.noticeType ?? 'warn'">{{ state.message }}</Notice>
        <template #foot>
            <button v-if="state.cancelText !== null" class="btn" type="button" @click="closeConfirm(false)">{{ state.cancelText ?? '取消' }}</button>
            <button class="btn" :class="state.danger ? 'danger' : 'primary'" type="button" @click="closeConfirm(true)">{{ state.okText ?? '确定' }}</button>
        </template>
    </OverlayPanel>
</template>

<script setup lang="ts">
import { computed } from 'vue';
import OverlayPanel from './OverlayPanel.vue';
import Notice from './Notice.vue';
import { closeConfirm, confirmState } from '@/composables/confirm';

const state = computed(() => confirmState.value);
</script>
