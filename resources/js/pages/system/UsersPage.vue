<template>
    <div class="page">
        <div class="page-head">
            <div>
                <h2>用户管理</h2>
                <div class="hint">给每个人分配角色（能用哪些功能）和数据范围（能看哪些店铺的订单、哪些仓库的库存）</div>
            </div>
            <div class="toolbar">
                <el-input v-model="keyword" placeholder="搜索账号或姓名" clearable prefix-icon="Search" style="width: 200px" />
                <el-select v-model="filterBranch" placeholder="分公司" clearable style="width: 120px">
                    <el-option v-for="b in options.branches" :key="b" :label="b" :value="b" />
                </el-select>
                <el-button type="primary" icon="Plus" @click="openCreate">新建用户</el-button>
            </div>
        </div>

        <el-table v-loading="loading" :data="filtered" border stripe>
            <el-table-column prop="username" label="账号" min-width="110" />
            <el-table-column prop="name" label="姓名" min-width="90" />
            <el-table-column prop="branch" label="分公司" width="90">
                <template #default="{ row }">{{ row.branch || '—' }}</template>
            </el-table-column>
            <el-table-column label="角色" min-width="150">
                <template #default="{ row }">
                    <el-tag v-for="r in row.roles" :key="r" size="small" class="tag" :type="r === '系统管理员' ? 'danger' : undefined">{{ r }}</el-tag>
                    <span v-if="!row.roles.length" class="muted">未分配</span>
                </template>
            </el-table-column>
            <el-table-column label="可见店铺" min-width="150">
                <template #default="{ row }">
                    <span v-if="row.all_stores">全部店铺</span>
                    <el-tooltip v-else-if="row.stores.length" :content="row.stores.join('、')" placement="top">
                        <span>{{ row.stores.slice(0, 3).join('、') }}{{ row.stores.length > 3 ? ` 等 ${row.stores.length} 个` : '' }}</span>
                    </el-tooltip>
                    <span v-else class="muted">无</span>
                </template>
            </el-table-column>
            <el-table-column label="可见仓库" min-width="150">
                <template #default="{ row }">
                    <span v-if="row.all_warehouses">全部仓库</span>
                    <el-tooltip v-else-if="row.warehouses.length" :content="row.warehouses.join('、')" placement="top">
                        <span>{{ row.warehouses.slice(0, 3).join('、') }}{{ row.warehouses.length > 3 ? ` 等 ${row.warehouses.length} 个` : '' }}</span>
                    </el-tooltip>
                    <span v-else class="muted">无</span>
                </template>
            </el-table-column>
            <el-table-column label="状态" width="130">
                <template #default="{ row }">
                    <el-tag v-if="!row.is_active" type="info" size="small">已停用</el-tag>
                    <el-tag v-else-if="row.locked_until" type="warning" size="small">锁定至 {{ row.locked_until.slice(11) }}</el-tag>
                    <el-tag v-else-if="row.must_change_password" type="warning" size="small">待改初始密码</el-tag>
                    <el-tag v-else type="success" size="small">正常</el-tag>
                </template>
            </el-table-column>
            <el-table-column prop="last_login_at" label="最后登录" width="140">
                <template #default="{ row }">{{ row.last_login_at || '—' }}</template>
            </el-table-column>
            <el-table-column label="操作" width="220" fixed="right">
                <template #default="{ row }">
                    <template v-if="manageable(row.id)">
                        <el-button link type="primary" @click="openEdit(row.id)">编辑</el-button>
                        <el-button link type="primary" @click="resetPassword(row.id)">重置密码</el-button>
                        <el-button v-if="row.id !== auth.user?.id" link :type="row.is_active ? 'danger' : 'success'" @click="toggleActive(row.id)">
                            {{ row.is_active ? '停用' : '启用' }}
                        </el-button>
                    </template>
                    <span v-else class="muted">仅系统管理员可操作</span>
                </template>
            </el-table-column>
        </el-table>

        <el-dialog v-model="dialog" :title="editing ? `编辑用户：${editing.username}` : '新建用户'" width="640px" :close-on-click-modal="false">
            <el-alert v-if="isSelf" type="info" :closable="false" show-icon class="self-note"
                title="这是你自己的账号：可以改姓名和分公司；角色、可见店铺、可见仓库要请其他有权限的人修改。" />
            <el-form ref="formRef" :model="form" :rules="rules" label-width="96px">
                <el-form-item label="账号" prop="username">
                    <el-input v-model="form.username" :disabled="!!editing" placeholder="登录用，字母、数字和 _ . -" />
                </el-form-item>
                <el-form-item label="姓名" prop="name">
                    <el-input v-model="form.name" />
                </el-form-item>
                <el-form-item label="分公司">
                    <el-select v-model="form.branch" filterable allow-create clearable placeholder="选择或输入，如 武汉、深圳" style="width: 100%">
                        <el-option v-for="b in branchOptions" :key="b" :label="b" :value="b" />
                    </el-select>
                </el-form-item>
                <el-form-item label="角色" prop="roles">
                    <el-select v-model="form.roles" multiple :disabled="isSelf" placeholder="可以选多个，权限取并集" style="width: 100%">
                        <el-option v-for="r in options.roles" :key="r" :label="r" :value="r" />
                    </el-select>
                </el-form-item>
                <el-form-item label="可见店铺">
                    <div class="scope">
                        <el-radio-group v-model="form.all_stores" :disabled="isSelf">
                            <el-radio :value="true">全部店铺（含以后新增的）</el-radio>
                            <el-radio :value="false">指定店铺</el-radio>
                        </el-radio-group>
                        <el-select v-if="!form.all_stores" v-model="form.store_ids" :disabled="isSelf" multiple filterable collapse-tags
                            collapse-tags-tooltip :max-collapse-tags="6" placeholder="选择店铺" style="width: 100%">
                            <el-option-group v-for="g in storeGroups" :key="g.label" :label="g.label">
                                <el-option v-for="s in g.items" :key="s.id" :label="s.code" :value="s.id">
                                    <span>{{ s.code }}</span><span class="muted opt-sub">{{ s.name }}</span>
                                </el-option>
                            </el-option-group>
                        </el-select>
                    </div>
                </el-form-item>
                <el-form-item label="可见仓库">
                    <div class="scope">
                        <el-radio-group v-model="form.all_warehouses" :disabled="isSelf">
                            <el-radio :value="true">全部仓库（含以后新增的）</el-radio>
                            <el-radio :value="false">指定仓库</el-radio>
                        </el-radio-group>
                        <el-select v-if="!form.all_warehouses" v-model="form.warehouse_ids" :disabled="isSelf" multiple filterable collapse-tags
                            collapse-tags-tooltip :max-collapse-tags="6" placeholder="选择仓库" style="width: 100%">
                            <el-option-group label="海外仓">
                                <el-option v-for="w in options.warehouses.filter((x) => x.kind === 'overseas')" :key="w.id" :label="w.name" :value="w.id" />
                            </el-option-group>
                            <el-option-group label="平台仓">
                                <el-option v-for="w in options.warehouses.filter((x) => x.kind === 'platform')" :key="w.id" :label="w.name" :value="w.id" />
                            </el-option-group>
                        </el-select>
                    </div>
                </el-form-item>
                <el-form-item label="启用">
                    <el-switch v-model="form.is_active" :disabled="isSelf" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="dialog = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="save">保存</el-button>
            </template>
        </el-dialog>

        <PasswordOnceDialog :password="oncePassword" :who="onceWho" @close="oncePassword = ''" />
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus';
import http, { errorText } from '@/api/http';
import { useAuth } from '@/stores/auth';
import PasswordOnceDialog from '@/components/PasswordOnceDialog.vue';
import type { StoreOption, UserRow, WarehouseOption } from '@/types';

const ADMIN_ROLE = '系统管理员';
const auth = useAuth();
const users = ref<UserRow[]>([]);
const loading = ref(false);
const keyword = ref('');
const filterBranch = ref('');
const options = reactive({ roles: [] as string[], stores: [] as StoreOption[], warehouses: [] as WarehouseOption[], branches: [] as string[] });

const filtered = computed(() => {
    const k = keyword.value.trim().toLowerCase();
    return users.value.filter((u) => (!k || u.username.toLowerCase().includes(k) || u.name.toLowerCase().includes(k))
        && (!filterBranch.value || u.branch === filterBranch.value));
});
const branchOptions = computed(() => Array.from(new Set(['武汉', '深圳', ...options.branches])));
const storeGroups = computed(() => {
    const map = new Map<string, StoreOption[]>();
    for (const s of options.stores) {
        const key = s.platform || '其他';
        map.set(key, [...(map.get(key) ?? []), s]);
    }
    return Array.from(map, ([label, items]) => ({ label, items }));
});

async function load() {
    loading.value = true;
    try {
        const [u, o] = await Promise.all([http.get<UserRow[]>('/admin/users'), http.get('/admin/users/options')]);
        users.value = u.data;
        Object.assign(options, o.data);
    } catch (e) {
        ElMessage.error(errorText(e));
    } finally {
        loading.value = false;
    }
}
onMounted(load);

// ---------- 新建 / 编辑 ----------
const dialog = ref(false);
const editing = ref<UserRow | null>(null);
const saving = ref(false);
const formRef = ref<FormInstance>();
const blank = () => ({ username: '', name: '', branch: '' as string | null, roles: [] as string[], all_stores: false, store_ids: [] as number[],
    all_warehouses: false, warehouse_ids: [] as number[], is_active: true });
const form = reactive(blank());
const rules: FormRules = {
    username: [{ required: true, message: '请输入账号', trigger: 'blur' },
        { pattern: /^[A-Za-z0-9_.-]+$/, message: '只能用字母、数字和 _ . -', trigger: 'blur' }],
    name: [{ required: true, message: '请输入姓名', trigger: 'blur' }],
};

function openCreate() {
    editing.value = null;
    Object.assign(form, blank());
    dialog.value = true;
    formRef.value?.clearValidate();
}

function byId(id: number): UserRow | undefined {
    return users.value.find((u) => u.id === id);
}

/** 系统管理员的账号只有系统管理员能编辑、停用、重置密码（接口也会拦） */
function manageable(id: number): boolean {
    const row = byId(id);
    return !!row && (auth.isAdmin || !row.roles.includes(ADMIN_ROLE));
}

/** 正在编辑自己：角色和数据授权不能改 */
const isSelf = computed(() => !!editing.value && editing.value.id === auth.user?.id);

function openEdit(id: number) {
    const row = byId(id);
    if (!row) return;
    editing.value = row;
    Object.assign(form, {
        username: row.username, name: row.name, branch: row.branch, roles: [...row.roles], all_stores: row.all_stores,
        store_ids: [...row.store_ids], all_warehouses: row.all_warehouses, warehouse_ids: [...row.warehouse_ids], is_active: row.is_active,
    });
    dialog.value = true;
    formRef.value?.clearValidate();
}

async function save() {
    if (!(await formRef.value?.validate().catch(() => false))) return;
    const warnings: string[] = [];
    // 编辑自己时角色和授权不提交，也就不提示
    if (!isSelf.value) {
        if (!form.roles.length) warnings.push('没有分配任何角色，登录后只能看到首页');
        if (!form.all_stores && !form.store_ids.length) warnings.push('没有指定任何店铺，看不到任何订单和销量');
        if (!form.all_warehouses && !form.warehouse_ids.length) warnings.push('没有指定任何仓库，看不到任何库存');
    }
    if (warnings.length) {
        try {
            await ElMessageBox.confirm(`${warnings.join('；')}。确定保存吗？`, '提示', { type: 'warning' });
        } catch {
            return;
        }
    }
    saving.value = true;
    const payload = isSelf.value
        ? { name: form.name, branch: form.branch || null }
        : {
            name: form.name, branch: form.branch || null, roles: form.roles, is_active: form.is_active,
            all_stores: form.all_stores, store_ids: form.all_stores ? [] : form.store_ids,
            all_warehouses: form.all_warehouses, warehouse_ids: form.all_warehouses ? [] : form.warehouse_ids,
        };
    try {
        if (editing.value) {
            await http.put(`/admin/users/${editing.value.id}`, payload);
            ElMessage.success('已保存');
        } else {
            const { data } = await http.post('/admin/users', { ...payload, username: form.username.trim() });
            onceWho.value = `${data.name}（${data.username}）`;
            oncePassword.value = data.initial_password;
        }
        dialog.value = false;
        await load();
    } catch (e) {
        ElMessage.error(errorText(e));
    } finally {
        saving.value = false;
    }
}

// ---------- 重置密码 / 启停 ----------
const oncePassword = ref('');
const onceWho = ref('');

async function resetPassword(id: number) {
    const row = byId(id);
    if (!row) return;
    try {
        await ElMessageBox.confirm(`给 ${row.name}（${row.username}）生成新的初始密码？对方下次登录必须修改密码，账号锁定也会解除。`, '重置密码', { type: 'warning' });
    } catch {
        return;
    }
    try {
        const { data } = await http.post(`/admin/users/${row.id}/reset-password`);
        onceWho.value = `${row.name}（${row.username}）`;
        oncePassword.value = data.initial_password;
        await load();
    } catch (e) {
        ElMessage.error(errorText(e));
    }
}

async function toggleActive(id: number) {
    const row = byId(id);
    if (!row) return;
    const action = row.is_active ? '停用' : '启用';
    try {
        await ElMessageBox.confirm(`${action} ${row.name}（${row.username}）？${row.is_active ? '停用后对方立即无法登录。' : ''}`, action, { type: 'warning' });
        await http.put(`/admin/users/${row.id}`, { is_active: !row.is_active });
        ElMessage.success(`已${action}`);
        await load();
    } catch (e) {
        if (e !== 'cancel') ElMessage.error(errorText(e));
    }
}
</script>

<style scoped>
.tag { margin-right: 4px; }
.self-note { margin-bottom: 16px; }
.scope { display: flex; flex-direction: column; gap: 8px; width: 100%; }
.opt-sub { margin-left: 8px; font-size: 12px; }
</style>
