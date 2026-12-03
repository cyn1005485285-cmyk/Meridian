<template>
    <div class="page">
        <div class="page-head">
            <div>
                <h2>角色管理</h2>
                <div class="hint">角色决定能用哪些功能；数据范围（店铺、仓库）在「用户管理」里按人设置</div>
            </div>
            <el-button type="primary" icon="Plus" @click="openCreate">新建角色</el-button>
        </div>

        <el-table v-loading="loading" :data="roles" border stripe>
            <el-table-column prop="name" label="角色" min-width="120">
                <template #default="{ row }">
                    <b>{{ row.name }}</b>
                    <el-tag v-if="row.is_admin" size="small" type="danger" class="ml">全部权限</el-tag>
                    <el-tag v-else-if="row.builtin" size="small" type="info" class="ml">内置</el-tag>
                </template>
            </el-table-column>
            <el-table-column label="拥有的功能" min-width="360">
                <template #default="{ row }">
                    <span v-if="row.is_admin" class="muted">全部功能（固定，不能修改），包括以后新增的功能</span>
                    <template v-else>
                        <el-tag v-for="p in ordered(row.permissions)" :key="p" size="small" effect="plain" class="tag">{{ labelOf(p) }}</el-tag>
                        <span v-if="!row.permissions.length" class="muted">未分配功能</span>
                    </template>
                </template>
            </el-table-column>
            <el-table-column prop="users_count" label="用户数" width="80" align="center" />
            <el-table-column label="操作" width="200" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" :disabled="row.is_admin" @click="openEdit(row.id)">设置权限</el-button>
                    <el-button link type="primary" :disabled="row.builtin" @click="rename(row.id)">改名</el-button>
                    <el-button link type="danger" :disabled="row.builtin || row.users_count > 0" @click="remove(row.id)">删除</el-button>
                </template>
            </el-table-column>
        </el-table>
        <p class="muted note">内置角色不能删除或改名，但可以调整权限；还有用户使用的角色不能删除。</p>

        <el-drawer v-model="drawer" :title="editing ? `设置权限：${editing.name}` : '新建角色'" size="520px" :close-on-click-modal="false">
            <el-form label-position="top">
                <el-form-item v-if="!editing" label="角色名称" required>
                    <el-input v-model="form.name" maxlength="30" placeholder="如：深圳物流主管" />
                </el-form-item>
                <el-form-item label="功能权限">
                    <PermissionChecklist v-model="form.permissions" :groups="groups" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="drawer = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="save">保存</el-button>
            </template>
        </el-drawer>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import http, { errorText } from '@/api/http';
import { useAuth } from '@/stores/auth';
import PermissionChecklist from '@/components/PermissionChecklist.vue';
import type { PermissionGroup, RoleRow } from '@/types';

const auth = useAuth();
const roles = ref<RoleRow[]>([]);
const groups = ref<PermissionGroup[]>([]);
const loading = ref(false);
const labels = new Map<string, string>();
const order = new Map<string, number>();

function labelOf(key: string) {
    return labels.get(key) ?? key;
}

/** 按权限清单的分组顺序显示 */
function ordered(keys: string[]) {
    return [...keys].sort((a, b) => (order.get(a) ?? 999) - (order.get(b) ?? 999));
}

async function load() {
    loading.value = true;
    try {
        const { data } = await http.get('/admin/roles');
        roles.value = data.roles;
        groups.value = data.permission_groups;
        for (const g of groups.value) {
            for (const i of g.items) {
                labels.set(i.key, `${g.name}·${i.label}`);
                order.set(i.key, order.size);
            }
        }
    } catch (e) {
        ElMessage.error(errorText(e));
    } finally {
        loading.value = false;
    }
}
onMounted(load);

const drawer = ref(false);
const editing = ref<RoleRow | null>(null);
const saving = ref(false);
const form = reactive({ name: '', permissions: [] as string[] });

function openCreate() {
    editing.value = null;
    form.name = '';
    form.permissions = [];
    drawer.value = true;
}

function byId(id: number): RoleRow | undefined {
    return roles.value.find((r) => r.id === id);
}

function openEdit(id: number) {
    const row = byId(id);
    if (!row) return;
    editing.value = row;
    form.name = row.name;
    form.permissions = [...row.permissions];
    drawer.value = true;
}

async function save() {
    if (!editing.value && !form.name.trim()) {
        ElMessage.warning('请输入角色名称');
        return;
    }
    saving.value = true;
    try {
        if (editing.value) {
            await http.put(`/admin/roles/${editing.value.id}`, { permissions: form.permissions });
        } else {
            await http.post('/admin/roles', { name: form.name.trim(), permissions: form.permissions });
        }
        ElMessage.success('已保存，相关用户刷新页面后生效');
        drawer.value = false;
        await load();
        await auth.fetchMe();
    } catch (e) {
        ElMessage.error(errorText(e));
    } finally {
        saving.value = false;
    }
}

async function rename(id: number) {
    const row = byId(id);
    if (!row) return;
    try {
        const { value } = await ElMessageBox.prompt('新的角色名称', `改名：${row.name}`, { inputValue: row.name, inputPattern: /^.{1,30}$/, inputErrorMessage: '1 到 30 个字' });
        await http.put(`/admin/roles/${row.id}`, { name: value.trim(), permissions: row.permissions });
        ElMessage.success('已改名');
        await load();
    } catch (e) {
        if (e !== 'cancel' && e !== 'close') ElMessage.error(errorText(e));
    }
}

async function remove(id: number) {
    const row = byId(id);
    if (!row) return;
    try {
        await ElMessageBox.confirm(`删除角色「${row.name}」？`, '删除角色', { type: 'warning' });
        await http.delete(`/admin/roles/${row.id}`);
        ElMessage.success('已删除');
        await load();
    } catch (e) {
        if (e !== 'cancel' && e !== 'close') ElMessage.error(errorText(e));
    }
}
</script>

<style scoped>
.ml { margin-left: 6px; }
.tag { margin: 2px 4px 2px 0; }
.note { font-size: 12px; margin-top: 8px; }
</style>
