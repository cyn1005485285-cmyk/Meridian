<template>
    <Teleport to="#overlay-root">
        <div class="overlay" :class="{ 'modal-mode': mode === 'modal', open }" @click.self="emit('close')">
            <div :class="mode === 'modal' ? ['modal', { lg }] : ['drawer', { wide }]" role="dialog" aria-modal="true">
                <div class="overlay-head">
                    <div class="overlay-head-main">
                        <div v-if="eyebrow" class="overlay-eyebrow">{{ eyebrow }}</div>
                        <h2>{{ title }}</h2>
                        <p v-if="sub">{{ sub }}</p>
                    </div>
                    <button class="overlay-close" type="button" aria-label="关闭" @click="emit('close')"><Icon name="close" /></button>
                </div>
                <div class="overlay-body"><slot /></div>
                <div v-if="$slots.foot" class="overlay-foot"><slot name="foot" /></div>
            </div>
        </div>
    </Teleport>
</template>

<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import Icon from './Icon.vue';
import { overlayStack as stack } from '@/composables/overlay';

/**
 * 抽屉和弹窗（规划包 overlay）：新增、编辑、详情用右侧抽屉（580px，wide 为 680px）；
 * 确认、一次性密码等用居中弹窗（520px，lg 为 680px）。点遮罩或按 Esc 关闭。
 */
withDefaults(defineProps<{
    mode?: 'drawer' | 'modal';
    title: string;
    eyebrow?: string;
    sub?: string;
    wide?: boolean;
    lg?: boolean;
}>(), { mode: 'drawer', eyebrow: '', sub: '', wide: false, lg: false });
const emit = defineEmits<{ close: [] }>();

/** 打开动画用：挂载后下一帧再加 open 类，让抽屉滑入。 */
const open = ref(false);
const id = Symbol('overlay');

/** 按 Esc 时，只有最上面一层抽屉或弹窗关闭。 */
function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape' && stack[stack.length - 1] === id) emit('close');
}

onMounted(() => {
    stack.push(id);
    document.addEventListener('keydown', onKey);
    requestAnimationFrame(() => { open.value = true; });
});
onBeforeUnmount(() => {
    stack.splice(stack.indexOf(id), 1);
    document.removeEventListener('keydown', onKey);
});
</script>
