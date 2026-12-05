<template>
    <PageHead eyebrow="IMPORT · INVENTORY" title="导入库存表" :sub="['只认统一模板「可用库存表」', '按 SKU 覆盖当前库存', `库存日期：${today}（上传当天）`]">
        <template #actions>
            <RouterLink v-if="auth.can('inventory.view')" class="btn" :to="{ name: 'stock' }"><Icon name="warehouse" />查看库存</RouterLink>
            <RouterLink class="btn" :to="{ name: 'import-records' }"><Icon name="list" />导入记录</RouterLink>
        </template>
    </PageHead>
    <QueueNotice />

    <!-- 第 1 步：上传文件 -->
    <div v-if="step === 1" class="import-panel">
        <div class="card">
            <div class="card-head"><div><h3 class="card-title">上传可用库存表</h3><p class="card-sub">一模一样的文件不能重复上传</p></div></div>
            <div class="card-body">
                <StepBar :labels="STEPS" :cur="1" />
                <Notice type="good">{{ RULE_TEXT }}</Notice>
                <div v-if="error" style="margin-bottom: 12px"><Notice type="bad">{{ error }}</Notice></div>
                <div v-if="partialText" style="margin-bottom: 12px"><Notice type="warn">{{ partialText }}</Notice></div>
                <div class="dropzone" :class="{ dragging }" role="button" tabindex="0" @click="pick" @keydown.enter="pick"
                    @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="onDrop">
                    <Icon name="upload" />
                    <strong>{{ busy ? '正在上传和解析…' : '点击或拖拽「可用库存表」到这里' }}</strong>
                    <p>只支持 .xlsx，单个文件不超过 50MB；表尾合计行自动跳过</p>
                    <input ref="fileInput" type="file" accept=".xlsx" @change="onPick">
                </div>
                <div v-if="batch && processing" style="margin-top: 12px">
                    <p class="card-sub">正在解析 {{ batch.original_name }} … {{ batch.progress }}%</p>
                    <div class="breakdown-bar"><i :style="{ width: `${batch.progress}%`, background: 'var(--accent)' }" /></div>
                    <p class="muted tiny" style="margin-top: 8px">文件较大，在后台处理（批次 {{ batch.batch_no }}）。可以离开这个页面，处理完后到「导入记录」打开这个批次继续确认。</p>
                </div>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><div><h3 class="card-title">识别规则</h3><p class="card-sub">系统自动处理，不需要改表</p></div></div>
            <div class="card-body">
                <div class="template-list">
                    <div v-for="r in RULES" :key="r[1]" class="template-row"><Icon :name="r[0]" /><div><strong>{{ r[1] }}</strong><small>{{ r[2] }}</small></div></div>
                </div>
            </div>
        </div>
    </div>

    <!-- 第 2 步：校验预览 -->
    <template v-else-if="step === 2 && batch">
        <div class="card">
            <div class="card-body" style="padding-bottom: 6px">
                <StepBar :labels="STEPS" :cur="2" />
                <Notice type="good">{{ RULE_TEXT }}</Notice>
                <Notice v-if="processing">{{ batch.status === 'committing' ? '正在入库' : '正在校验' }}「{{ batch.original_name }}」… {{ batch.progress }}%。文件较大时在后台处理，可以先离开这个页面。</Notice>
                <template v-else>
                    <Notice v-if="summary.changed_on_commit" type="warn">预览后数据有变化，已按最新数据重新校验，请核对后再确认</Notice>
                    <Notice v-if="batch.error" type="bad">{{ batch.error }}</Notice>
                    <Notice>{{ fileText }}</Notice>
                    <Notice v-if="ignored.length" type="warn">你只有部分仓库的权限：{{ ignored.join('、') }} 这几列没有权限，已忽略，只覆盖你有权限的仓库列。</Notice>
                    <Notice v-if="missingWh.length" type="warn">文件里没有这些仓库列：{{ missingWh.join('、') }}，这些仓库保留原值</Notice>
                </template>
            </div>
        </div>
        <template v-if="batch.status === 'previewed'">
            <div class="mt-15"><MiniKpis :items="kpis" @pick="pickStatus" /></div>
            <Notice v-if="missingSkus.length" type="warn">
                未建档 SKU：<template v-for="(m, i) in missingSkus" :key="m">{{ i ? '、' : '' }}<b>{{ m }}</b></template>。
                <template v-if="auth.can('products.manage')"><RouterLink :to="{ name: 'products' }">去商品清单建档</RouterLink>，</template><template v-else>请联系管理员建档，</template>建档后用失败文件重新上传。
            </Notice>
            <div class="card table-card">
                <div class="table-head">
                    <div>
                        <h3 class="card-title">逐行校验结果</h3>
                        <p class="card-sub">表里的合计列和系统相加不一致时只在说明里提示，不判失败</p>
                    </div>
                    <div class="page-actions">
                        <label class="search-field" style="min-width: 150px"><Icon name="search" /><input v-model="filter.q" placeholder="SKU" @input="search"></label>
                        <label class="check-chip"><input v-model="filter.onlyChanged" type="checkbox" @change="onOnlyChanged">只看新增和有变化</label>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data">
                        <thead>
                            <tr><th>状态</th><th class="num">行号</th><th>SKU</th><th>所属主 SKU</th><th>变化（原值 → 新值）</th><th class="num">海外仓合计</th><th class="num">全渠道合计</th><th>说明</th></tr>
                        </thead>
                        <tbody>
                            <tr v-if="!rows.length" class="empty-row"><td colspan="8">{{ rowsLoading ? '正在加载…' : '没有符合条件的行' }}</td></tr>
                            <tr v-for="r in rows" :key="r.id">
                                <td><Pill :type="STATUS[r.status]?.[1]">{{ STATUS[r.status]?.[0] ?? r.status }}</Pill></td>
                                <td class="num">{{ r.row_no }}</td>
                                <td><span v-if="r.status === 'fail' && r.field === 'SKU'" class="hl">{{ r.ref }}</span><template v-else>{{ r.ref }}</template></td>
                                <td>{{ r.data?.main ?? '' }}</td>
                                <td class="wrap">
                                    <template v-if="r.status === 'new'">
                                        <template v-for="(c, i) in r.data?.changes ?? []" :key="c.w">{{ i ? '；' : '' }}{{ c.name }} <span class="up">{{ n(c.to) }}</span></template>
                                        <span v-if="!r.data?.changes?.length" class="muted">各仓都是 0</span>
                                    </template>
                                    <template v-else-if="r.status === 'update'">
                                        <template v-for="(c, i) in r.data?.changes ?? []" :key="c.w">{{ i ? '；' : '' }}{{ c.name }} {{ n(c.from) }} → <span class="up">{{ n(c.to) }}</span></template>
                                    </template>
                                    <span v-else-if="r.status === 'same'" class="muted">—</span>
                                </td>
                                <td class="num">{{ r.status === 'fail' ? '' : n(r.data?.overseas) }}</td>
                                <td class="num">{{ r.status === 'fail' ? '' : n(r.data?.all) }}</td>
                                <td class="wrap">{{ r.message }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <TablePager :total="rowsTotal" :page="rowsPage" :size="ROWS_SIZE" @go="loadRows" />
            </div>
        </template>
        <div class="toolbar" style="margin-top: 15px">
            <button v-if="batch.status === 'previewed'" class="btn primary" type="button" :disabled="busy || !toImport" @click="commit">
                <Icon name="check" />确认入库（新增 {{ n(counts.new) }} 个、有变化 {{ n(counts.update) }} 个 SKU）
            </button>
            <button class="btn" type="button" :disabled="busy || processing" @click="reselect">重新选择文件</button>
            <span class="muted tiny">失败的 SKU 不计，其余照常覆盖</span>
        </div>
    </template>

    <!-- 第 3 步：完成 -->
    <div v-else-if="step === 3 && batch" class="card">
        <div class="card-body">
            <StepBar :labels="STEPS" :cur="3" />
            <Notice type="good">
                已入库。批次 <b>{{ batch.batch_no }}</b>：新增 {{ n(counts.new) }} 个、有变化 {{ n(counts.update) }} 个 SKU 已覆盖；无变化 {{ n(counts.same) }} 个；失败 {{ n(counts.fail) }} 个未入库。
            </Notice>
            <div class="toolbar">
                <RouterLink v-if="auth.can('inventory.view')" class="btn primary" :to="{ name: 'stock' }"><Icon name="warehouse" />查看库存</RouterLink>
                <RouterLink class="btn" :to="{ name: 'import-batch', params: { id: batch.id } }"><Icon name="list" />查看导入记录</RouterLink>
                <a v-if="counts.fail && batch.can_download_failures" class="btn" :href="`/api/imports/${batch.id}/failures`" download><Icon name="download" />下载失败文件</a>
                <button class="btn" type="button" @click="resetLocal">继续导入</button>
            </div>
            <div class="note-box">失败的 SKU 建档后，把失败文件改好另存上传即可：按 SKU 覆盖，不影响其他 SKU。库存导入不做撤销，传错了重新上传覆盖。</div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { AxiosError } from 'axios';
import PageHead from '@/components/ui/PageHead.vue';
import Icon from '@/components/ui/Icon.vue';
import Notice from '@/components/ui/Notice.vue';
import Pill from '@/components/ui/Pill.vue';
import StepBar from '@/components/ui/StepBar.vue';
import MiniKpis, { type KpiItem } from '@/components/ui/MiniKpis.vue';
import TablePager from '@/components/ui/TablePager.vue';
import QueueNotice from '@/components/QueueNotice.vue';
import http, { errorText } from '@/api/http';
import { toast } from '@/composables/toast';
import { confirmDialog } from '@/composables/confirm';
import { useAuth } from '@/stores/auth';
import { PROCESSING, fileSize } from './shared';
import type { ImportBatch, ImportRowItem } from '@/types';

/**
 * 导入库存表（需求说明 v1.14 3.3，原型「导入库存表」）：上传文件 → 校验预览 → 完成。
 * - 上传：只认「可用库存表」，系统自动找主表（前 10 行有 sku 列和至少 3 个已登记仓库列的页）；一模一样的文件已入库、
 *   或已上传还没入库的，后端拦截（K-同文件）；大文件放后台处理，页面显示进度；
 * - 校验预览：统计卡片（SKU 总数、新增、有变化、无变化、失败，可点击筛选；表尾合计 / 系统相加的海外仓合计、全渠道合计），
 *   逐行结果（状态、行号、SKU、所属主 SKU、有变化的仓库「原值 → 新值」、合计、说明），SKU 搜索、只看新增和有变化；
 *   只有部分仓库权限时提示只覆盖有权限的仓库列；确认时后端按当时的库重新校验，和预览不同就刷新预览并黄色提示（v1.10）；
 * - 按 SKU 覆盖（D-库存覆盖）：文件里没有的 SKU 保留原值；不做撤销（D-无撤销）；
 * - 「重新选择文件」放弃这次上传：本人刚传的不弹窗，从导入记录打开的先确认（3.5）。
 * 从导入记录「打开预览，继续确认」进来时带 ?batch=批次 ID，直接到校验预览。
 */
const STEPS = ['上传文件', '校验预览', '完成'];
const ROWS_SIZE = 50;
/** 行状态 → [中文名, 标签颜色]；库存表的「更新」叫「有变化」（3.3 行状态规则）。 */
const STATUS: Record<string, [string, string]> = { fail: ['失败', 'bad'], new: ['新增', 'good'], update: ['有变化', 'info'], same: ['无变化', 'mute'] };
/** 按 SKU 覆盖的规则（原型提示条原文）。 */
const RULE_TEXT = '按 SKU 覆盖：文件里出现的 SKU，用这一行覆盖它在各仓库的可售数（空格按 0）；文件里没有的 SKU 保留原值，不会自动清零。'
    + '合计一律由系统相加，不用表里的合计值。库存导入不做撤销，传错了重新上传覆盖。';
/** 第 1 步右边「识别规则」卡片（原型 ruleList）。 */
const RULES: [string, string, string][] = [
    ['layers', '自动找主表', '有「sku」列和至少 3 个已登记仓库列的页（如 12.1 可用库存的「1」页）'],
    ['warehouse', '只取 11 个仓的可售数', '8 个海外仓 + FBA -breezary、FBA- ZYD、CG；在途、原始sku 等列忽略'],
    ['alert', '这些行会失败', 'SKU 未建档；仓库格不是整数或为负；同一个 SKU 出现两行'],
    ['download', '失败文件', '建档后把失败文件改好另存上传，只覆盖这些 SKU'],
];

const auth = useAuth();
const route = useRoute();
const router = useRouter();
/** 今天（北京时间），库存日期就是上传当天。 */
const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Asia/Shanghai' });
/** 只有部分仓库权限时的提示（第 1 步）。 */
const partialText = computed(() => (auth.user && !auth.user.all_warehouses
    ? `你只有这些仓库的权限：${auth.user.warehouses.join('、') || '无'}。只会覆盖这些仓库列，其他仓库列忽略。` : ''));

/** 当前步骤、本次批次、是不是本页刚上传的（放弃时不弹窗）、是否正在上传或提交、拖拽状态、第 1 步的错误提示、文件选择框。 */
const step = ref(1);
const batch = ref<ImportBatch | null>(null);
const fresh = ref(false);
const busy = ref(false);
const dragging = ref(false);
const error = ref('');
const fileInput = ref<HTMLInputElement | null>(null);

/** 预览表格：当前页的行、总数、页码、是否正在加载、筛选（状态、SKU 搜索、只看新增和有变化）。 */
const rows = ref<ImportRowItem[]>([]);
const rowsTotal = ref(0);
const rowsPage = ref(1);
const rowsLoading = ref(false);
const filter = reactive({ status: '', q: '', onlyChanged: false });

/** 预览统计、各状态 SKU 数、是否在处理中、要覆盖的 SKU 数（新增 + 有变化 + 无变化，无变化的也刷新库存更新日期）。 */
const summary = computed(() => (batch.value?.summary ?? {}) as Record<string, unknown>);
const counts = computed(() => (summary.value.counts ?? batch.value?.counts ?? {}) as Record<string, number>);
const processing = computed(() => PROCESSING.includes(batch.value?.status ?? ''));
const toImport = computed(() => (counts.value.new ?? 0) + (counts.value.update ?? 0) + (counts.value.same ?? 0));
/** 没权限而忽略的仓库列、文件里没有的仓库列、未建档的 SKU。 */
const ignored = computed(() => (summary.value.ignored_warehouses ?? []) as string[]);
const missingWh = computed(() => (summary.value.missing_warehouses ?? []) as string[]);
const missingSkus = computed(() => ((summary.value.missing_skus ?? []) as { value: string }[]).map((m) => m.value));

/** 提示条：文件、主表和表头行、跳过的页（列出页名，知识库 03 #64）、表尾合计行、只取可售列。 */
const fileText = computed(() => {
    const b = batch.value;
    if (!b) return '';
    const skipped = (summary.value.skipped_sheets ?? []) as { name: string }[];
    const footer = summary.value.footer as { row: number } | null;
    return `文件：${b.original_name}（${fileSize(b.file_size)}）。主表「${summary.value.sheet ?? ''}」（第 ${summary.value.header_row ?? 1} 行是表头）`
        + `${skipped.length ? `，其他 ${skipped.length} 页跳过（${skipped.map((x) => x.name).join('、')}）` : ''}；${footer ? `表尾合计行（第 ${footer.row} 行）只用于核对` : '没有表尾合计行'}。`
        + '只取各仓可售数，在途等其他列忽略。';
});

/** 统计卡片：SKU 总数 + 四种状态（可点击筛选）+ 海外仓、全渠道的「表尾 / 系统」对照。 */
const kpis = computed<KpiItem[]>(() => {
    const footer = summary.value.footer as { overseas: number | null; all: number | null } | null;
    const sys = (summary.value.system ?? { overseas: 0, all: 0 }) as { overseas: number; all: number };
    // 系统相加不含失败的行（原型同此），有失败行时表尾合计可能对不上，单位里写明
    const pair = (f: number | null | undefined, s: number) => ({
        value: `${f == null ? '—' : n(f)} / ${n(s)}`,
        unit: f == null ? '表尾没有合计' : f === s ? '一致' : (counts.value.fail ? '不一致（失败的行不计入系统相加）' : '不一致'),
    });
    return [
        { key: 'all', label: 'SKU 总数', value: Number(summary.value.rows ?? 0), unit: '个' },
        ...(['new', 'update', 'same', 'fail'] as const).map((k) => ({
            key: k, label: STATUS[k][0], value: counts.value[k] ?? 0, cls: STATUS[k][1], clickable: true, on: filter.status === k,
        })),
        { key: 'ov', label: '海外仓合计 · 表尾 / 系统', ...pair(footer?.overseas, sys.overseas) },
        { key: 'al', label: '全渠道合计 · 表尾 / 系统', ...pair(footer?.all, sys.all) },
    ];
});

/** 数字加千分位，空值按 0。 */
function n(v: number | undefined | null) {
    return (v ?? 0).toLocaleString('en-US');
}

/** 点统计卡片：按这个状态筛选（再点取消），取消「只看新增和有变化」。 */
function pickStatus(k: string) {
    if (!(k in STATUS)) return;
    filter.status = filter.status === k ? '' : k;
    filter.onlyChanged = false;
    loadRows(1);
}

/** 勾「只看新增和有变化」：清掉单个状态的筛选。 */
function onOnlyChanged() {
    filter.status = '';
    loadRows(1);
}

/** SKU 搜索：输入停 300 毫秒后再查。 */
let searchTimer: ReturnType<typeof setTimeout> | undefined;
function search() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadRows(1), 300);
}

/** 打开文件选择框。 */
function pick() {
    if (!busy.value) fileInput.value?.click();
}

/** 选好文件后上传。 */
function onPick() {
    const f = fileInput.value?.files?.[0];
    if (f) upload(f);
    if (fileInput.value) fileInput.value.value = '';
}

/** 拖进来的文件直接上传。 */
function onDrop(e: DragEvent) {
    dragging.value = false;
    const f = e.dataTransfer?.files?.[0];
    if (f) upload(f);
}

/** 上传文件，后端找主表并出预览（大文件转后台，页面查进度）。被拦截时在上传卡片里显示原因。 */
async function upload(file: File) {
    error.value = '';
    busy.value = true;
    try {
        const body = new FormData();
        body.append('kind', 'inventory');
        body.append('file', file);
        const { data } = await http.post<ImportBatch>('/imports', body);
        fresh.value = true;
        show(data);
    } catch (e) {
        error.value = errorText(e);
    } finally {
        busy.value = false;
    }
}

/** 按批次状态显示：处理中继续查进度；解析失败、已放弃回到第 1 步显示原因；待确认到预览；已入库到「完成」。 */
function show(b: ImportBatch) {
    batch.value = b;
    if (PROCESSING.includes(b.status)) {
        poll();
        return;
    }
    if (b.status === 'discarded' || b.status === 'failed') {
        const msg = b.error || '这次上传已放弃';
        resetLocal();
        error.value = msg;
        return;
    }
    if (b.status === 'committed') {
        step.value = 3;
        return;
    }
    step.value = 2;
    loadRows(1);
}

/** 后台处理时每 1.5 秒查一次批次状态和进度。 */
let timer: ReturnType<typeof setTimeout> | undefined;
function poll() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        if (!batch.value) return;
        try {
            const { data } = await http.get<ImportBatch>(`/imports/${batch.value.id}`);
            show(data);
        } catch (e) {
            toast(errorText(e), 'error');
        }
    }, 1500);
}

/** 取预览表格的一页（失败的排在前面），可以按状态、SKU、只看新增和有变化筛选。 */
async function loadRows(p: number) {
    if (!batch.value) return;
    rowsLoading.value = true;
    rowsPage.value = p;
    try {
        const status = filter.onlyChanged ? ['new', 'update'] : (filter.status || undefined);
        const params = { page: p, per_page: ROWS_SIZE, problems_first: 1, status, q: filter.q.trim() || undefined };
        const { data } = await http.get<{ data: ImportRowItem[]; total: number }>(`/imports/${batch.value.id}/rows`, { params });
        rows.value = data.data;
        rowsTotal.value = data.total;
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        rowsLoading.value = false;
    }
}

/**
 * 确认入库：后端重新校验，和预览一样就按 SKU 覆盖（到「完成」）；不一样就刷新预览，留在这一步并黄色提示。
 * 同一个文件已被别人先入库时，这一份自动放弃，回到第 1 步显示 K-同文件 的提示。
 */
async function commit() {
    if (!batch.value) return;
    busy.value = true;
    try {
        const { data } = await http.post<ImportBatch>(`/imports/${batch.value.id}/commit`);
        Object.assign(filter, { status: '', onlyChanged: false });
        show(data);
        if (data.status === 'previewed' && (data.summary as Record<string, unknown> | null)?.changed_on_commit) {
            toast('预览后数据有变化，已重新校验，请核对后再确认', 'warn');
        }
    } catch (e) {
        if ((e as AxiosError<{ reason?: string }>).response?.data?.reason === 'duplicate_file') {
            const msg = errorText(e);
            resetLocal();
            error.value = msg;
        } else {
            toast(errorText(e), 'error');
        }
    } finally {
        busy.value = false;
    }
}

/** 「重新选择文件」：放弃这次上传（后端删文件和预览结果、记操作日志），回到第 1 步。本页刚上传的不弹窗；从导入记录打开的先确认。 */
async function reselect() {
    const b = batch.value;
    if (b && b.status === 'previewed') {
        if (!fresh.value) {
            const ok = await confirmDialog({
                eyebrow: 'DISCARD', title: '放弃这次上传？', sub: `${b.batch_no} · ${b.original_name}`,
                message: '会删掉批次和上传的文件，不能恢复；放弃后同一个文件可以重新上传', noticeType: 'warn', okText: '放弃这次上传', danger: true,
            });
            if (!ok) return;
        }
        try {
            await http.delete(`/imports/${b.id}`);
        } catch (e) {
            toast(errorText(e), 'error');
            return;
        }
    }
    resetLocal();
}

/** 回到第 1 步，清掉页面上的批次和预览（地址栏里的 ?batch 也去掉）。 */
function resetLocal() {
    clearTimeout(timer);
    batch.value = null;
    fresh.value = false;
    rows.value = [];
    error.value = '';
    Object.assign(filter, { status: '', q: '', onlyChanged: false });
    step.value = 1;
    if (route.query.batch) router.replace({ query: {} });
}

/** 从导入记录「打开预览，继续确认」进来（?batch=ID）：取这个批次，直接到校验预览。 */
onMounted(async () => {
    const id = Number(route.query.batch);
    if (!id) return;
    try {
        const { data } = await http.get<ImportBatch>(`/imports/${id}`);
        show(data);
    } catch (e) {
        error.value = errorText(e);
    }
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    clearTimeout(searchTimer);
});
</script>
