<template>
    <div class="page">
        <div class="page-head">
            <div>
                <h2>权限管理</h2>
                <div class="hint">按功能看每个角色有没有权限，勾选后点「保存修改」。系统管理员固定拥有全部权限。</div>
            </div>
            <div class="toolbar">
                <span class="muted" :style="{ visibility: dirtyCount ? 'visible' : 'hidden' }">{{ dirtyCount || 0 }} 个角色有改动</span>
                <el-button :disabled="!dirtyCount" @click="reset">撤销改动</el-button>
                <el-button type="primary" :disabled="!dirtyCount" :loading="saving" @click="save">保存修改</el-button>
            </div>
        </div>

        <el-table v-loading="loading" :data="rows" border :span-method="span" :row-class-name="rowClass" max-height="calc(100vh - 190px)">
            <el-table-column label="功能" min-width="260" fixed>
                <template #default="{ row }">
                    <b v-if="row.isGroup">{{ row.label }}</b>
                    <span v-else>{{ row.label }} <span class="muted key mono">{{ row.key }}</span></span>
                </template>
            </el-table-column>
            <el-table-column v-for="r in roles" :key="r.id" :label="r.name" min-width="96" align="center">
                <template #header>
                    <div>{{ r.name }}</div>
                    <div class="muted small">{{ r.users_count }} 人</div>
                </template>
                <template #default="{ row }">
                    <el-checkbox v-if="!row.isGroup" :model-value="r.is_admin || has(r.id, row.key)" :disabled="r.is_admin"
                        @change="(v: boolean | string | number) => set(r.id, row.key, !!v)" />
                </template>
            </el-table-column>
        </el-table>
    </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import http, { errorText } from '@/api/http';
import { useAuth } from '@/stores/auth';
import type { PermissionGroup, RoleRow } from '@/types';

interface MatrixRow {
    isGroup: boolean;
    key: string;
    label: string;
}

const auth = useAuth();
const roles = ref<RoleRow[]>([]);
const groups = ref<PermissionGroup[]>([]);
const draft = ref<Record<number, Set<string>>>({});
const loading = ref(false);
const saving = ref(false);

const rows = computed<MatrixRow[]>(() => groups.value.flatMap((g) => [
    { isGroup: true, key: `g:${g.name}`, label: g.name },
    ...g.items.map((i) => ({ isGroup: false, key: i.key, label: i.label })),
]));

const dirtyIds = computed(() => roles.value.filter((r) => !r.is_admin && !sameSet(draft.value[r.id], r.permissions)).map((r) => r.id));
const dirtyCount = computed(() => dirtyIds.value.length);

function sameSet(a: Set<string> | undefined, b: string[]) {
    return !!a && a.size === b.length && b.every((x) => a.has(x));
}

function has(roleId: number, key: string) {
    return draft.value[roleId]?.has(key) ?? false;
}

function set(roleId: number, key: string, on: boolean) {
    const s = new Set(draft.value[roleId]);
    if (on) s.add(key);
    else s.delete(key);
    draft.value = { ...draft.value, [roleId]: s };
}

function reset() {
    draft.value = Object.fromEntries(roles.value.map((r) => [r.id, new Set(r.permissions)]));
}

function span({ row, columnIndex }: { row: MatrixRow; columnIndex: number }) {
    if (!row.isGroup) return [1, 1];
    return columnIndex === 0 ? [1, roles.value.length + 1] : [0, 0];
}

function rowClass({ row }: { row: MatrixRow }) {
    return row.isGroup ? 'group-row' : '';
}

async function load() {
    loading.value = true;
    try {
        const { data } = await http.get('/admin/roles');
        roles.value = data.roles;
        groups.value = data.permission_groups;
        reset();
    } catch (e) {
        ElMessage.error(errorText(e));
    } finally {
        loading.value = false;
    }
}
onMounted(load);

async function save() {
    saving.value = true;
    try {
        for (const id of dirtyIds.value) {
            await http.put(`/admin/roles/${id}`, { permissions: Array.from(draft.value[id]) });
        }
        ElMessage.success('已保存，相关用户刷新页面后生效');
        await load();
        await auth.fetchMe();
    } catch (e) {
        ElMessage.error(errorText(e));
    } finally {
        saving.value = false;
    }
}

// 刷新或关闭标签页时，有未保存的改动由浏览器提示
function onBeforeUnload(e: BeforeUnloadEvent) {
    if (dirtyCount.value) {
        e.preventDefault();
        e.returnValue = '';
    }
}
window.addEventListener('beforeunload', onBeforeUnload);
onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload));

onBeforeRouteLeave(async () => {
    if (!dirtyCount.value) return true;
    try {
        await ElMessageBox.confirm('有未保存的权限改动，确定离开吗？', '提示', { type: 'warning' });
        return true;
    } catch {
        return false;
    }
});
</script>

<style scoped>
.key { font-size: 11px; margin-left: 6px; }
.small { font-size: 11px; font-weight: normal; }
:deep(.group-row) td { background: #f5f7fa !important; }
</style>
