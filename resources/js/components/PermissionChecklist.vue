<template>
    <div class="groups">
        <div v-for="g in groups" :key="g.name" class="group">
            <el-checkbox :model-value="allIn(g)" :indeterminate="someIn(g) && !allIn(g)" @change="(v: boolean | string | number) => toggleGroup(g, !!v)">
                <b>{{ g.name }}</b>
            </el-checkbox>
            <el-checkbox-group :model-value="modelValue" class="items" @update:model-value="(v) => emit('update:modelValue', v as string[])">
                <el-checkbox v-for="i in g.items" :key="i.key" :value="i.key">{{ i.label }}</el-checkbox>
            </el-checkbox-group>
        </div>
    </div>
</template>

<script setup lang="ts">
import type { PermissionGroup } from '@/types';

const props = defineProps<{ modelValue: string[]; groups: PermissionGroup[] }>();
const emit = defineEmits<{ 'update:modelValue': [value: string[]] }>();

const allIn = (g: PermissionGroup) => g.items.every((i) => props.modelValue.includes(i.key));
const someIn = (g: PermissionGroup) => g.items.some((i) => props.modelValue.includes(i.key));

function toggleGroup(g: PermissionGroup, on: boolean) {
    const keys = g.items.map((i) => i.key);
    const rest = props.modelValue.filter((k) => !keys.includes(k));
    emit('update:modelValue', on ? [...rest, ...keys] : rest);
}
</script>

<style scoped>
.groups { display: flex; flex-direction: column; gap: 12px; width: 100%; }
.group { border: 1px solid #ebeef5; border-radius: 6px; padding: 8px 12px; }
.items { display: flex; flex-direction: column; align-items: flex-start; padding-left: 24px; }
</style>
