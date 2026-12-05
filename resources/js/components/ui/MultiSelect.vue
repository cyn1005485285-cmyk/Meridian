<template>
    <div ref="root" class="ms">
        <button class="select" type="button" @click="open = !open">{{ text }}</button>
        <div v-if="open" class="ms-pop">
            <label class="search-field"><Icon name="search" /><input v-model="kw" :placeholder="`搜索${label}`"></label>
            <div class="opts">
                <label v-for="o in shown" :key="o.value">
                    <input type="checkbox" :checked="draft.includes(o.value)" @change="toggle(o.value)">{{ o.label }}
                </label>
                <div v-if="!shown.length" class="empty-mini">没有匹配项</div>
            </div>
            <div class="ms-foot">
                <span><a @click="draft = options.map((o) => o.value)">全选</a> · <a @click="draft = []">清空</a></span>
                <button class="btn sm primary" type="button" @click="apply">确定</button>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Icon from '@/components/ui/Icon.vue';

/**
 * 可搜索多选（原型 ms()，样式在 meridian-proto.css 的 .ms / .ms-pop）。
 * 按钮上显示「全部X（N）」「未选X」、选了 1～2 个时列出名称、更多时「已选 N 个X」；
 * 弹层里勾选、全选、清空，点「确定」才生效（emit update:modelValue），点弹层外面关闭且不生效。
 * 用在库存页的仓库筛选（需求说明 v1.14 3.7「仓库（可搜索多选，默认全部授权仓库）」）。
 */
const props = defineProps<{ label: string; options: { value: number; label: string }[]; modelValue: number[] }>();
const emit = defineEmits<{ 'update:modelValue': [value: number[]] }>();

/** 弹层是否打开、搜索词、弹层里还没点「确定」的勾选、根元素（判断点击是否在外面）。 */
const open = ref(false);
const kw = ref('');
const draft = ref<number[]>([]);
const root = ref<HTMLElement | null>(null);

/** 打开时用当前选中项初始化勾选，清空搜索词。 */
watch(open, (v) => {
    if (v) {
        draft.value = [...props.modelValue];
        kw.value = '';
    }
});

/** 按钮上的文字。 */
const text = computed(() => {
    const n = props.modelValue.length;
    if (n === props.options.length) return `全部${props.label}（${n}）`;
    if (n === 0) return `未选${props.label}`;
    if (n <= 2) return props.options.filter((o) => props.modelValue.includes(o.value)).map((o) => o.label).join('、');
    return `已选 ${n} 个${props.label}`;
});

/** 按搜索词过滤后的选项（不区分大小写）。 */
const shown = computed(() => props.options.filter((o) => o.label.toLowerCase().includes(kw.value.trim().toLowerCase())));

/** 勾选或取消一项（只改弹层里的草稿）。 */
function toggle(v: number) {
    draft.value = draft.value.includes(v) ? draft.value.filter((x) => x !== v) : [...draft.value, v];
}

/** 「确定」：按选项顺序提交勾选结果，关闭弹层。 */
function apply() {
    emit('update:modelValue', props.options.map((o) => o.value).filter((v) => draft.value.includes(v)));
    open.value = false;
}

/** 点弹层外面关闭（不生效）。 */
function onDoc(e: MouseEvent) {
    if (open.value && root.value && !root.value.contains(e.target as Node)) open.value = false;
}
onMounted(() => document.addEventListener('mousedown', onDoc));
onBeforeUnmount(() => document.removeEventListener('mousedown', onDoc));
</script>
