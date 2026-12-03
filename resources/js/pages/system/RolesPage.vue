<template>
    <PageHead eyebrow="ROLES & PERMISSIONS" title="角色与权限" :sub="[`${roles.length} 个角色`, `${permCount} 个权限点`, '本页只有系统管理员能查看和修改，不是可分配的权限点']">
        <template #actions>
            <button class="btn primary" type="button" @click="openNew"><Icon name="plus" />新建角色</button>
        </template>
    </PageHead>

    <div class="tabs-line" style="padding: 0; margin-bottom: 15px">
        <button type="button" :class="{ on: tab === 'role' }" @click="setTab('role')">按角色设置</button>
        <button type="button" :class="{ on: tab === 'matrix' }" @click="setTab('matrix')">权限总览</button>
    </div>

    <div v-if="tab === 'matrix'" class="card table-card">
        <div class="table-head">
            <div>
                <h3 class="card-title">权限总览</h3>
                <p class="card-sub">每个权限点在各角色的当前分配</p>
            </div>
            <div class="page-actions" />
        </div>
        <div class="table-wrap">
            <table class="data matrix">
                <thead>
                    <tr><th>分组</th><th>权限点</th><th>说明</th><th v-for="r in roles" :key="r.id" class="c">{{ r.name }}</th></tr>
                </thead>
                <tbody>
                    <template v-for="g in groups" :key="g.name">
                        <tr v-for="(it, i) in g.items" :key="it.key">
                            <td><b v-if="!i">{{ g.name }}</b></td>
                            <td class="mono">{{ it.key }}</td>
                            <td>{{ it.label }}</td>
                            <td v-for="r in roles" :key="r.id" class="c">
                                <span v-if="r.is_admin || r.permissions.includes(it.key)" class="yes">✓</span><span v-else class="no">—</span>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

    <div v-else-if="current" class="role-grid">
        <div class="card">
            <div class="card-head">
                <div>
                    <h3 class="card-title">角色</h3>
                    <p class="card-sub">内置角色不能删除、不能改名，可以改权限</p>
                </div>
            </div>
            <div class="role-list">
                <div v-for="r in roles" :key="r.id" class="role-item" :class="{ on: r.id === current.id }" @click="pick(r.id)">
                    <span class="ico"><Icon :name="r.is_admin ? 'shield' : 'users'" /></span>
                    <div class="main-t">
                        <b>{{ r.name }}</b>
                        <small>{{ r.builtin ? '内置' : '自定义' }} · {{ r.users_count }} 个用户 · {{ r.is_admin ? '全部' : r.permissions.length }} 项权限</small>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div>
                    <h3 class="card-title">{{ current.name }} <Pill :type="current.builtin ? 'mute' : 'info'" no-dot>{{ current.builtin ? '内置' : '自定义' }}</Pill></h3>
                    <p class="card-sub">{{ current.users_count }} 个用户使用这个角色</p>
                </div>
                <div class="page-actions">
                    <template v-if="!current.builtin">
                        <button class="btn sm" type="button" @click="openRename"><Icon name="edit" />改名</button>
                        <button class="btn sm danger" type="button" @click="removeRole"><Icon name="trash" />删除角色</button>
                    </template>
                </div>
            </div>
            <div class="card-body">
                <Notice v-if="current.is_admin" type="good">系统管理员固定拥有全部权限，不能修改。只有系统管理员能把这个角色分配给别人。</Notice>
                <div v-for="g in groups" :key="g.name" class="perm-group">
                    <h4>
                        <span>{{ g.name }}</span>
                        <small>{{ g.items.filter((it) => has(it.key)).length }} / {{ g.items.length }}
                            <template v-if="!current.is_admin"> · <a class="link" @click="setGroup(g, true)">全选</a> · <a class="link" @click="setGroup(g, false)">清空</a></template>
                        </small>
                    </h4>
                    <div class="check-grid">
                        <label v-for="it in g.items" :key="it.key" class="check-chip" :class="{ off: current.is_admin }" :title="it.key">
                            <input type="checkbox" :checked="has(it.key)" :aria-label="it.label" :disabled="current.is_admin" @change="toggle(it.key)">{{ it.label }}
                        </label>
                    </div>
                </div>
                <div v-if="!current.is_admin" class="toolbar" style="margin: 6px 0 0">
                    <button class="btn primary" type="button" :disabled="!dirty || saving" @click="savePerms"><Icon name="check" />保存权限</button>
                    <button class="btn" type="button" :disabled="!dirty" @click="undo">撤回修改</button>
                    <span class="muted tiny">{{ dirty ? '有未保存的修改' : '修改后点保存生效，并记操作日志' }}</span>
                </div>
            </div>
        </div>
    </div>

    <OverlayPanel v-if="nameDialog" mode="modal" :eyebrow="nameDialog.mode === 'new' ? 'NEW ROLE' : 'RENAME ROLE'"
        :title="nameDialog.mode === 'new' ? '新建角色' : '角色改名'" :sub="nameDialog.mode === 'new' ? '新角色先没有任何权限，建好后勾选' : current?.name"
        @close="nameDialog = null">
        <div class="field">
            <label for="role-name">{{ nameDialog.mode === 'new' ? '角色名称' : '新名称' }}<em>*</em></label>
            <input id="role-name" v-model="nameDialog.value" class="input" placeholder="最多 30 个字" maxlength="30" @keydown.enter.prevent="saveName">
        </div>
        <div v-if="nameDialog.error" style="margin-top: 10px"><Notice type="bad">{{ nameDialog.error }}</Notice></div>
        <template #foot>
            <button class="btn" type="button" @click="nameDialog = null">取消</button>
            <button class="btn primary" type="button" :disabled="saving" @click="saveName">{{ nameDialog.mode === 'new' ? '创建' : '保存' }}</button>
        </template>
    </OverlayPanel>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router';
import PageHead from '@/components/ui/PageHead.vue';
import Notice from '@/components/ui/Notice.vue';
import Pill from '@/components/ui/Pill.vue';
import Icon from '@/components/ui/Icon.vue';
import OverlayPanel from '@/components/ui/OverlayPanel.vue';
import http, { errorText } from '@/api/http';
import { confirmDialog } from '@/composables/confirm';
import { toast } from '@/composables/toast';
import type { PermissionGroup, RoleRow } from '@/types';

/** 角色与权限（需求说明「已确认 v1」3.13）：只有系统管理员能进；按角色设置 + 权限总览两个页签 */
const route = useRoute();
const router = useRouter();

const roles = ref<RoleRow[]>([]);
const groups = ref<PermissionGroup[]>([]);
const permCount = computed(() => groups.value.reduce((n, g) => n + g.items.length, 0));
const tab = computed(() => (route.query.tab === 'matrix' ? 'matrix' : 'role'));
function setTab(t: 'role' | 'matrix') {
    router.replace({ query: t === 'matrix' ? { tab: 'matrix' } : {} });
}

const currentId = ref<number | null>(null);
const current = computed(() => roles.value.find((r) => r.id === currentId.value) ?? roles.value[0] ?? null);
const draft = ref<Set<string>>(new Set());
const saving = ref(false);

const dirty = computed(() => {
    const r = current.value;
    if (!r || r.is_admin) return false;
    return draft.value.size !== r.permissions.length || r.permissions.some((p) => !draft.value.has(p));
});

const has = (key: string) => !!current.value && (current.value.is_admin || draft.value.has(key));
function resetDraft() {
    draft.value = new Set(current.value?.permissions ?? []);
}
watch(current, resetDraft);

function toggle(key: string) {
    const s = new Set(draft.value);
    if (s.has(key)) s.delete(key);
    else s.add(key);
    draft.value = s;
}
function setGroup(g: PermissionGroup, on: boolean) {
    const s = new Set(draft.value);
    g.items.forEach((it) => (on ? s.add(it.key) : s.delete(it.key)));
    draft.value = s;
}
function undo() {
    resetDraft();
}

async function load(keepId?: number) {
    try {
        const { data } = await http.get('/admin/roles');
        roles.value = data.roles;
        groups.value = data.permission_groups;
        currentId.value = keepId ?? currentId.value ?? roles.value[0]?.id ?? null;
        resetDraft();
    } catch (e) {
        toast(errorText(e), 'error');
    }
}
onMounted(() => load());

/** 有没保存的权限修改时，换角色、离开页面、刷新都先确认（需求说明 2.5，原型「放弃未保存的修改？」） */
async function confirmDiscard(action: '切换' | '离开' = '离开'): Promise<boolean> {
    const name = current.value?.name ?? '';
    if (!dirty.value) return true;
    return confirmDialog({
        eyebrow: 'UNSAVED', title: '放弃未保存的修改？', sub: name,
        message: `「${name}」的权限有修改还没保存，${action}后这些修改会丢失。`,
        cancelText: '继续编辑', okText: '放弃修改', danger: true,
    });
}
async function pick(id: number) {
    if (id === current.value?.id || !(await confirmDiscard('切换'))) return;
    currentId.value = id;
}
onBeforeRouteLeave(() => confirmDiscard());
function onBeforeUnload(e: BeforeUnloadEvent) {
    if (dirty.value) e.preventDefault();
}
onMounted(() => window.addEventListener('beforeunload', onBeforeUnload));
onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload));

async function savePerms() {
    const r = current.value;
    if (!r) return;
    saving.value = true;
    try {
        await http.put(`/admin/roles/${r.id}`, { permissions: Array.from(draft.value) });
        toast(`已保存「${r.name}」的权限，操作日志已记录`);
        await load(r.id);
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        saving.value = false;
    }
}

// ---------- 新建、改名、删除 ----------
const nameDialog = ref<{ mode: 'new' | 'rename'; value: string; error: string } | null>(null);

async function openNew() {
    if (await confirmDiscard('切换')) nameDialog.value = { mode: 'new', value: '', error: '' };
}
function openRename() {
    nameDialog.value = { mode: 'rename', value: current.value?.name ?? '', error: '' };
}

async function saveName() {
    const d = nameDialog.value;
    if (!d) return;
    const name = d.value.trim();
    if (!name) {
        d.error = d.mode === 'new' ? '角色名称必填' : '名称必填';
        return;
    }
    saving.value = true;
    try {
        if (d.mode === 'new') {
            const { data } = await http.post('/admin/roles', { name, permissions: [] });
            nameDialog.value = null;
            toast(`已创建角色「${name}」`);
            if (tab.value !== 'role') setTab('role');
            await load(data.id);
        } else if (current.value) {
            if (name !== current.value.name) await http.put(`/admin/roles/${current.value.id}`, { name });
            nameDialog.value = null;
            toast('已改名，操作日志已记录');
            await load(current.value.id);
        }
    } catch (e) {
        d.error = errorText(e);
    } finally {
        saving.value = false;
    }
}

async function removeRole() {
    const r = current.value;
    if (!r) return;
    if (r.users_count > 0) {
        await confirmDialog({
            eyebrow: 'DELETE ROLE', title: '不能删除', sub: r.name, noticeType: 'bad', okText: '知道了', cancelText: null,
            message: `还有 ${r.users_count} 个用户使用这个角色，请先在用户管理里调整这些用户。`,
        });
        return;
    }
    const ok = await confirmDialog({
        eyebrow: 'DELETE ROLE', title: '删除角色', sub: r.name, danger: true, okText: '确认删除', message: '删除后不能恢复。',
    });
    if (!ok) return;
    try {
        await http.delete(`/admin/roles/${r.id}`);
        toast('已删除');
        currentId.value = null;
        await load();
    } catch (e) {
        toast(errorText(e), 'error');
    }
}
</script>
