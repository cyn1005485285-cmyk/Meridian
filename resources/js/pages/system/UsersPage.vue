<template>
    <PageHead eyebrow="USERS & DATA SCOPE" title="用户管理" :sub="[`${users.length} 个账号`, `启用 ${users.filter((u) => u.is_active).length} 个`, '订单按店铺授权，库存按仓库授权']">
        <template #actions>
            <button class="btn primary" type="button" @click="openEdit(null)"><Icon name="plus" />新建用户</button>
        </template>
    </PageHead>

    <Notice v-if="!auth.isAdmin" type="warn">
        你不是系统管理员：系统管理员账号只能由系统管理员编辑、停用、重置密码；你也不能分配「系统管理员」角色，不能修改自己的角色、数据授权和分公司；「角色与权限」只有系统管理员能进。
    </Notice>

    <div class="toolbar">
        <label class="search-field" style="min-width: 200px"><Icon name="search" /><input v-model="filter.q" placeholder="账号或姓名"></label>
        <select v-model="filter.branch" class="select">
            <option value="">全部分公司</option>
            <option v-for="b in branches" :key="b" :value="b">{{ b }}</option>
        </select>
        <select v-model="filter.role" class="select">
            <option value="">全部角色</option>
            <option v-for="r in filterRoles" :key="r" :value="r">{{ r }}</option>
        </select>
        <select v-model="filter.status" class="select">
            <option value="">全部状态</option>
            <option v-for="s in STATUSES" :key="s" :value="s">{{ s }}</option>
        </select>
    </div>

    <div class="card table-card">
        <div class="table-head">
            <div>
                <h3 class="card-title">用户列表</h3>
                <p class="card-sub">新建或重置密码后，初始密码只显示一次；连续输错 5 次密码锁定 15 分钟，重置密码同时解除锁定</p>
            </div>
            <div class="page-actions" />
        </div>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr><th>用户</th><th>分公司</th><th>角色</th><th>可见店铺</th><th>可见仓库</th><th>状态</th><th>最近登录</th><th>操作</th></tr>
                </thead>
                <tbody>
                    <tr v-if="loading" class="empty-row"><td colspan="8">正在加载…</td></tr>
                    <tr v-else-if="!list.length" class="empty-row"><td colspan="8">没有符合条件的用户</td></tr>
                    <tr v-for="u in list" v-else :key="u.id">
                        <td>
                            <div class="product-cell" style="min-width: 150px">
                                <span class="avatar" style="width: 29px; height: 29px; display: grid; place-items: center; font-size: 10px">{{ u.name.slice(0, 1) }}</span>
                                <div class="product-main">
                                    <div class="product-name">{{ u.name }}<template v-if="u.id === auth.user?.id"> <span class="tag">我</span></template></div>
                                    <div class="product-sku">{{ u.username }}</div>
                                </div>
                            </div>
                        </td>
                        <td><template v-if="u.branch">{{ u.branch }}</template><span v-else class="muted">—</span></td>
                        <td>
                            <template v-if="u.roles.length">
                                <template v-for="(r, i) in u.roles" :key="r"><template v-if="i">{{ ' ' }}</template><Pill :type="r === ADMIN_ROLE ? 'info' : ''" no-dot>{{ r }}</Pill></template>
                            </template>
                            <span v-else class="muted">无角色</span>
                        </td>
                        <td><ScopeCell :all="u.all_stores" :list="u.stores" label="店铺" /></td>
                        <td><ScopeCell :all="u.all_warehouses" :list="u.warehouses" label="仓库" /></td>
                        <td><Pill :type="status(u).type">{{ status(u).text }}</Pill></td>
                        <td class="nowrap muted">{{ u.last_login_at || '从未登录' }}</td>
                        <td>
                            <span v-if="canTouch(u)" class="row-actions">
                                <span class="link" @click="openEdit(u.id)">编辑</span>
                                <template v-if="u.id !== auth.user?.id">
                                    <span class="link" @click="resetPassword(u.id)">重置密码</span>
                                    <span class="link" :class="{ danger: u.is_active }" @click="toggleActive(u.id)">{{ u.is_active ? '停用' : '启用' }}</span>
                                </template>
                            </span>
                            <span v-else class="muted tiny">仅系统管理员可操作</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <OverlayPanel v-if="drawer" wide :eyebrow="editing ? 'EDIT USER' : 'NEW USER'" :title="editing ? '编辑用户' : '新建用户'"
        :sub="editing ? `${editing.name}（${editing.username}）` : '保存后系统生成初始密码，只显示一次'" @close="drawer = false">
        <div class="section-title" style="margin-top: 0">基本信息</div>
        <div class="form-grid">
            <div class="field">
                <label for="uf-username">账号<em>*</em></label>
                <input id="uf-username" v-model="form.username" class="input" :disabled="!!editing" placeholder="字母、数字和 _ . - @，可用邮箱">
                <small>{{ editing ? '账号建好后不能修改' : '登录用，建好后不能修改；武汉员工用企业邮箱' }}</small>
            </div>
            <div class="field">
                <label for="uf-name">姓名<em>*</em></label>
                <input id="uf-name" v-model="form.name" class="input">
            </div>
            <div class="field">
                <label for="uf-branch">分公司</label>
                <select id="uf-branch" v-model="form.branch" class="select" style="width: 100%" :disabled="isSelf">
                    <option value="" />
                    <option v-for="b in branches" :key="b" :value="b">{{ b }}</option>
                </select>
            </div>
            <div v-if="editing" class="field">
                <label>状态</label>
                <div><Pill :type="status(editing).type">{{ status(editing).text }}</Pill></div>
                <small>在列表里停用或启用</small>
            </div>
        </div>

        <div class="section-title">角色 <small>可以选多个，权限取并集</small></div>
        <Notice v-if="isSelf" type="warn">不能修改自己的角色、数据授权和分公司，只能改姓名；请让其他管理员操作。</Notice>
        <div class="check-grid">
            <label v-for="r in assignableRoles" :key="r" class="check-chip" :class="{ off: isSelf }" :title="isSelf ? '不能修改自己的角色' : ''">
                <input v-model="form.roles" type="checkbox" :value="r" :aria-label="r" :disabled="isSelf">{{ r }}
            </label>
        </div>

        <div class="section-title">数据授权 <small>订单类数据按可见店铺过滤，库存类数据按可见仓库过滤</small></div>
        <div class="scope-box">
            <div class="scope-head">
                <span>可见店铺</span>
                <div class="segmented">
                    <button type="button" :class="{ on: form.all_stores }" :disabled="isSelf" @click="form.all_stores = true">全部店铺</button>
                    <button type="button" :class="{ on: !form.all_stores }" :disabled="isSelf" @click="form.all_stores = false">指定店铺</button>
                </div>
            </div>
            <div v-if="form.all_stores" class="note-box">可以看到全部店铺，以后新增的店铺也自动可见。</div>
            <div v-else class="check-grid">
                <label v-for="s in storeChoices" :key="s.id" class="check-chip" :class="{ off: isSelf }">
                    <input v-model="form.store_ids" type="checkbox" :value="s.id" :aria-label="s.code" :disabled="isSelf">{{ s.code }}
                </label>
            </div>
        </div>
        <div class="scope-box">
            <div class="scope-head">
                <span>可见仓库</span>
                <div class="segmented">
                    <button type="button" :class="{ on: form.all_warehouses }" :disabled="isSelf" @click="form.all_warehouses = true">全部仓库</button>
                    <button type="button" :class="{ on: !form.all_warehouses }" :disabled="isSelf" @click="form.all_warehouses = false">指定仓库</button>
                </div>
            </div>
            <div v-if="form.all_warehouses" class="note-box">可以看到全部仓库，以后新增的仓库也自动可见。</div>
            <div v-else class="check-grid">
                <label v-for="w in warehouseChoices" :key="w.id" class="check-chip" :class="{ off: isSelf }">
                    <input v-model="form.warehouse_ids" type="checkbox" :value="w.id" :aria-label="w.name" :disabled="isSelf">{{ w.name }}
                </label>
            </div>
        </div>
        <div style="margin-top: 12px"><Notice v-if="formError" type="bad">{{ formError }}</Notice></div>

        <template #foot>
            <button class="btn" type="button" @click="drawer = false">取消</button>
            <button class="btn primary" type="button" :disabled="saving" @click="save"><Icon name="check" />{{ editing ? '保存' : '保存并生成初始密码' }}</button>
        </template>
    </OverlayPanel>

    <OncePasswordModal v-if="once" :password="once.password" :who="once.who" :title="once.title" @close="once = null" />
</template>

<script setup lang="ts">
import { computed, defineComponent, h, onMounted, reactive, ref } from 'vue';
import PageHead from '@/components/ui/PageHead.vue';
import Notice from '@/components/ui/Notice.vue';
import Pill from '@/components/ui/Pill.vue';
import Icon from '@/components/ui/Icon.vue';
import OverlayPanel from '@/components/ui/OverlayPanel.vue';
import OncePasswordModal from '@/components/OncePasswordModal.vue';
import http, { errorText } from '@/api/http';
import { confirmDialog } from '@/composables/confirm';
import { toast } from '@/composables/toast';
import { ADMIN_ROLE, useAuth } from '@/stores/auth';
import type { StoreOption, UserRow, WarehouseOption } from '@/types';

/** 用户管理（需求说明「已确认 v1」3.12，原型「用户管理」） */
const auth = useAuth();
const STATUSES = ['启用', '停用', '已锁定', '待改初始密码'];

/** 可见店铺、可见仓库：「全部」或前两个 +「等 N 个」 */
const ScopeCell = defineComponent({
    props: { all: { type: Boolean, required: true }, list: { type: Array as () => string[], required: true }, label: { type: String, required: true } },
    setup(p) {
        return () => {
            if (p.all) return h(Pill, { type: 'good', noDot: true }, () => `全部${p.label}`);
            if (!p.list.length) return h('span', { class: 'muted' }, '无');
            return [p.list.slice(0, 2).join('、'), p.list.length > 2 ? [' ', h('span', { class: 'muted' }, `等 ${p.list.length} 个`)] : null];
        };
    },
});

/** 用户列表和表单选项（角色、店铺、仓库、分公司），以及是否正在加载、列表上方的筛选条件。 */
const users = ref<UserRow[]>([]);
const options = reactive({ roles: [] as string[], stores: [] as StoreOption[], warehouses: [] as WarehouseOption[], branches: [] as string[] });
const loading = ref(true);
const filter = reactive({ q: '', branch: '', role: '', status: '' });

/** 分公司选项：武汉、深圳，加上已有用户里出现过的。 */
const branches = computed(() => Array.from(new Set(['武汉', '深圳', ...options.branches])));

/** 用户状态标签：停用、已锁定到几点、待改初始密码、启用（按这个顺序判断）。 */
function status(u: UserRow): { text: string; type: string } {
    if (!u.is_active) return { text: '停用', type: 'mute' };
    if (u.locked_until) return { text: `已锁定至 ${u.locked_until.slice(11)}`, type: 'bad' };
    if (u.must_change_password) return { text: '待改初始密码', type: 'warn' };
    return { text: '启用', type: 'good' };
}

/** 按筛选条件过滤后的列表（在页面里过滤，不再请求接口）。 */
const list = computed(() => {
    const kw = filter.q.trim().toLowerCase();
    return users.value.filter((u) => (!kw || u.username.toLowerCase().includes(kw) || u.name.toLowerCase().includes(kw))
        && (!filter.branch || u.branch === filter.branch)
        && (!filter.role || u.roles.includes(filter.role))
        && (!filter.status
            || (filter.status === '启用' && u.is_active && !u.locked_until)
            || (filter.status === '停用' && !u.is_active)
            || (filter.status === '已锁定' && !!u.locked_until)
            || (filter.status === '待改初始密码' && u.must_change_password)));
});

/** 这个用户是不是系统管理员。 */
const isAdminUser = (u: UserRow) => u.roles.includes(ADMIN_ROLE);
/** 系统管理员的账号只有系统管理员能编辑、停用、重置密码（接口也会拦） */
const canTouch = (u: UserRow) => !isAdminUser(u) || auth.isAdmin;
/** 按 ID 找用户。 */
const byId = (id: number) => users.value.find((u) => u.id === id);

/** 读用户列表和表单选项。 */
async function load() {
    try {
        const [u, o] = await Promise.all([http.get<UserRow[]>('/admin/users'), http.get('/admin/users/options')]);
        users.value = u.data;
        Object.assign(options, o.data);
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        loading.value = false;
    }
}
onMounted(load);

// ---------- 新建 / 编辑（右侧抽屉） ----------
const drawer = ref(false);
const editing = ref<UserRow | null>(null);
const saving = ref(false);
const formError = ref('');
/** 空表单（新建用户用）。 */
const blank = () => ({
    username: '', name: '', branch: '', roles: [] as string[],
    all_stores: false, store_ids: [] as number[], all_warehouses: false, warehouse_ids: [] as number[],
});
const form = reactive(blank());

/** 编辑自己：只能改姓名，分公司、角色、数据授权都不能改 */
const isSelf = computed(() => !!editing.value && editing.value.id === auth.user?.id);
/** 可分配的角色：接口对非系统管理员不返回「系统管理员」（需求说明 v1.1 3.12） */
const assignableRoles = computed(() => options.roles.filter((r) => r !== ADMIN_ROLE || auth.isAdmin));
/** 列表上方的「角色」筛选：可分配的角色，加上列表里用户已有的角色（原型里非管理员也能按「系统管理员」筛选） */
const filterRoles = computed(() => Array.from(new Set([...options.roles, ...users.value.flatMap((u) => u.roles)])));

// 停用的店铺、仓库不再列出，已经授权的照常显示
const storeChoices = computed(() => options.stores.filter((s) => s.is_active || form.store_ids.includes(s.id)));
const warehouseChoices = computed(() => options.warehouses.filter((w) => w.is_active || form.warehouse_ids.includes(w.id)));

/** 打开抽屉：传 ID 是编辑，传 null 是新建。 */
function openEdit(id: number | null) {
    const u = id ? byId(id) : null;
    editing.value = u ?? null;
    Object.assign(form, u ? {
        username: u.username, name: u.name, branch: u.branch ?? '', roles: [...u.roles],
        all_stores: u.all_stores, store_ids: [...u.store_ids], all_warehouses: u.all_warehouses, warehouse_ids: [...u.warehouse_ids],
    } : blank());
    formError.value = '';
    drawer.value = true;
}

/**
 * 保存：先在页面上检查账号和姓名；编辑自己时只提交姓名；
 * 新建成功后弹出一次性初始密码。接口的报错显示在抽屉里。
 */
async function save() {
    formError.value = '';
    const username = form.username.trim();
    if (!editing.value) {
        if (!username) return void (formError.value = '账号必填');
        if (!/^[A-Za-z0-9_.@-]+$/.test(username)) return void (formError.value = '账号只能用字母、数字和 _ . - @');
        if (username.length > 50) return void (formError.value = '账号最多 50 个字');
    }
    if (!form.name.trim()) return void (formError.value = '姓名必填');

    const payload = isSelf.value
        ? { name: form.name.trim() }
        : {
            name: form.name.trim(), branch: form.branch || null, roles: form.roles,
            all_stores: form.all_stores, store_ids: form.all_stores ? [] : form.store_ids,
            all_warehouses: form.all_warehouses, warehouse_ids: form.all_warehouses ? [] : form.warehouse_ids,
        };
    saving.value = true;
    try {
        if (editing.value) {
            await http.put(`/admin/users/${editing.value.id}`, payload);
            drawer.value = false;
            toast('已保存，操作日志已记录');
        } else {
            const { data } = await http.post('/admin/users', { ...payload, username });
            drawer.value = false;
            once.value = { title: '初始密码', who: `${data.name}（${data.username}）`, password: data.initial_password };
        }
        await load();
    } catch (e) {
        formError.value = errorText(e);
    } finally {
        saving.value = false;
    }
}

// ---------- 重置密码 / 停用 / 启用 ----------
const once = ref<{ title: string; who: string; password: string } | null>(null);

/** 重置密码：确认后生成新的初始密码并弹出显示。 */
async function resetPassword(id: number) {
    const u = byId(id);
    if (!u) return;
    const ok = await confirmDialog({
        eyebrow: 'RESET PASSWORD', title: '重置密码', sub: `${u.name}（${u.username}）`, okText: '确认重置',
        message: '重置后旧密码立即失效，同时解除锁定；系统生成新的初始密码，只显示一次，本人登录后必须修改。',
    });
    if (!ok) return;
    try {
        const { data } = await http.post(`/admin/users/${u.id}/reset-password`);
        once.value = { title: '新的初始密码', who: `${u.name}（${u.username}）`, password: data.initial_password };
        await load();
    } catch (e) {
        toast(errorText(e), 'error');
    }
}

/** 停用或启用账号：停用最后一个启用的系统管理员时直接提示不行；其他情况确认后提交。 */
async function toggleActive(id: number) {
    const u = byId(id);
    if (!u) return;
    if (u.is_active && isAdminUser(u) && !users.value.some((x) => x.id !== u.id && x.is_active && isAdminUser(x))) {
        toast('至少要保留一个启用的系统管理员', 'error');
        return;
    }
    const ok = await confirmDialog({
        eyebrow: u.is_active ? 'DISABLE' : 'ENABLE', title: u.is_active ? '停用账号' : '启用账号', sub: `${u.name}（${u.username}）`,
        noticeType: u.is_active ? 'warn' : '', danger: u.is_active, okText: u.is_active ? '确认停用' : '确认启用',
        message: u.is_active ? '停用后这个账号不能登录；历史数据和操作记录保留，可以随时重新启用。' : '启用后这个账号可以登录，角色和数据授权保持不变。',
    });
    if (!ok) return;
    try {
        await http.put(`/admin/users/${u.id}`, { is_active: !u.is_active });
        toast(u.is_active ? '已停用' : '已启用');
        await load();
    } catch (e) {
        toast(errorText(e), 'error');
    }
}
</script>
