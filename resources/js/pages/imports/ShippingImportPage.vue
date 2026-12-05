<template>
    <PageHead eyebrow="IMPORT · SHIPPING" title="导入发货表" :sub="['只认统一模板「发货情况表」', '发货表不扣库存，只写订单和出库记录', storesText]">
        <template #actions>
            <RouterLink class="btn" :to="{ name: 'import-records' }"><Icon name="list" />导入记录</RouterLink>
        </template>
    </PageHead>
    <QueueNotice />

    <!-- 第 1 步：上传文件 -->
    <div v-if="step === 1" class="import-panel">
        <div class="card">
            <div class="card-head"><div><h3 class="card-title">上传发货情况表</h3><p class="card-sub">一模一样的文件不能重复上传；改过内容请另存后再传</p></div></div>
            <div class="card-body">
                <StepBar :labels="STEPS" :cur="1" />
                <div v-if="error" style="margin-bottom: 12px"><Notice type="bad">{{ error }}</Notice></div>
                <div class="dropzone" :class="{ dragging }" role="button" tabindex="0" @click="pick" @keydown.enter="pick"
                    @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="onDrop">
                    <Icon name="upload" />
                    <strong>{{ busy ? '正在上传和解析…' : '点击或拖拽「发货情况表」到这里' }}</strong>
                    <p>只支持 .xlsx，单个文件不超过 50MB</p>
                    <input ref="fileInput" type="file" accept=".xlsx" @change="onPick">
                </div>
                <div v-if="batch && processing" style="margin-top: 12px">
                    <p class="card-sub">正在解析 {{ batch.original_name }} … {{ batch.progress }}%</p>
                    <div class="breakdown-bar"><i :style="{ width: `${batch.progress}%`, background: 'var(--accent)' }" /></div>
                    <p class="muted tiny" style="margin-top: 8px">文件较大，在后台处理（批次 {{ batch.batch_no }}）。可以离开这个页面，处理完后到「导入记录」打开这个批次继续确认；也可以接着上传下一个文件。</p>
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

    <!-- 第 2 步：选择业务页 -->
    <div v-else-if="step === 2 && batch" class="card">
        <div class="card-body">
            <StepBar :labels="STEPS" :cur="2" />
            <Notice type="good">文件：{{ batch.original_name }}（{{ fileSize(batch.file_size) }}）。识别到 {{ businessSheets.length }} 个业务页，默认全选。</Notice>
            <div class="table-wrap" style="border: 1px solid #eef3f0; border-radius: 10px">
                <table class="data">
                    <thead><tr><th style="width: 40px" /><th>工作表</th><th class="num">数据行</th><th>订单日期范围</th><th>说明</th></tr></thead>
                    <tbody>
                        <tr v-for="s in batch.sheets ?? []" :key="s.name">
                            <td><input v-if="s.business && !s.skip" v-model="picked[s.name]" type="checkbox" style="accent-color: var(--accent)"></td>
                            <td>{{ s.name }}</td>
                            <td class="num">{{ s.business && !s.skip ? s.rows.toLocaleString('en-US') : '—' }}</td>
                            <td>{{ s.from ? `${s.from} ~ ${s.to}` : '' }}</td>
                            <td class="muted">{{ s.skip ?? '' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="toolbar" style="margin: 14px 0 0">
                <button class="btn primary" type="button" :disabled="busy || !pickedNames.length" @click="validate"><Icon name="arrow-right" />开始校验</button>
                <button class="btn" type="button" :disabled="busy" @click="reselect">重新选择文件</button>
            </div>
        </div>
    </div>

    <!-- 第 3 步：校验预览 -->
    <template v-else-if="step === 3 && batch">
        <div class="card">
            <div class="card-body" style="padding-bottom: 6px">
                <StepBar :labels="STEPS" :cur="3" />
                <Notice v-if="processing">{{ batch.status === 'committing' ? '正在入库' : '正在校验' }}「{{ batch.original_name }}」… {{ batch.progress }}%。文件较大时在后台处理，可以先离开这个页面。</Notice>
                <template v-else>
                    <Notice v-if="summary.changed_on_commit" type="warn">预览后数据有变化，已按最新数据重新校验，请核对后再确认</Notice>
                    <Notice v-if="batch.error" type="bad">{{ batch.error }}</Notice>
                </template>
            </div>
        </div>
        <template v-if="batch.status === 'previewed'">
            <div class="mt-15"><MiniKpis :items="kpis" @pick="pickStatus" /></div>
            <Notice>其中不计入统计、只保留记录：{{ categoryText }}。订单日期 {{ dateRangeText }}，涉及 {{ stores.length }} 个店铺。非真实发货的识别：仓库列含「缺货」「延迟」「延期」「刷单」「空包」，或等于 other、/，或 C 列标「待确认订单」。</Notice>
            <Notice v-if="missingSkus.length" type="warn">
                未建档 SKU：<template v-for="(m, i) in missingSkus" :key="m.value">{{ i ? '、' : '' }}<b>{{ m.value }}</b>（{{ m.rows }} 行）</template>。
                <template v-if="auth.can('products.manage')"><RouterLink :to="{ name: 'products' }">去商品清单建档</RouterLink>，</template><template v-else>请联系物流或管理员建档，</template>建档后用失败文件重新上传。
            </Notice>
            <div class="card table-card">
                <div class="table-head">
                    <div>
                        <h3 class="card-title">逐行校验结果</h3>
                        <p class="card-sub">默认先显示失败、冲突、无权限的行。预览不显示地址、电话{{ canAmount ? '' : '；当前身份看不到成本、单价' }}</p>
                    </div>
                    <div class="page-actions">
                        <select v-model="filter.status" class="select" @change="loadRows(1)">
                            <option value="">全部状态</option>
                            <option v-for="k in STATUS_ORDER" :key="k" :value="k">{{ ROW_STATUS[k][0] }}</option>
                        </select>
                        <select v-model="filter.sheet" class="select" @change="loadRows(1)">
                            <option value="">全部页</option>
                            <option v-for="s in selectedSheets" :key="s" :value="s">{{ s }}</option>
                        </select>
                        <select v-model="filter.store" class="select" @change="loadRows(1)">
                            <option value="">全部店铺</option>
                            <option v-for="s in stores" :key="s" :value="s">{{ s }}</option>
                        </select>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data">
                        <thead>
                            <tr>
                                <th>状态</th><th>页</th><th class="num">行号</th><th>平台 → 店铺</th><th>订单日期</th><th>订单号</th><th>客户名称</th>
                                <th>公司 SKU</th><th class="num">数量</th><th>仓库（原文）</th><th>行类别</th>
                                <template v-if="canAmount"><th class="num">成本</th><th class="num">单价</th></template><th>说明</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!rows.length" class="empty-row"><td :colspan="canAmount ? 14 : 12">{{ rowsLoading ? '正在加载…' : '没有符合条件的行' }}</td></tr>
                            <tr v-for="r in rows" :key="r.id">
                                <td><Pill :type="ROW_STATUS[r.status]?.[1]">{{ ROW_STATUS[r.status]?.[0] ?? r.status }}</Pill></td>
                                <td>{{ r.sheet }}</td>
                                <td class="num">{{ r.row_no }}</td>
                                <td>{{ r.data?.label }}<div v-if="r.store && r.store !== r.data?.label" class="table-sub">→ {{ r.store }}</div></td>
                                <td class="nowrap">{{ r.data?.date ?? '' }}<div v-if="r.data?.date_raw" class="table-sub" :class="{ hl: !r.data?.date }">{{ r.data.date_raw }}</div></td>
                                <td class="mono">{{ r.data?.order }}</td>
                                <td>{{ r.data?.cust }}</td>
                                <td><span v-if="isField(r, '公司sku')" class="hl">{{ r.data?.sku }}</span><template v-else-if="r.data?.sku">{{ r.data.sku }}</template><span v-else class="muted">（空）</span></td>
                                <td class="num"><span v-if="isField(r, '数量')" class="hl">{{ r.data?.qty || '（空）' }}</span><template v-else-if="r.data?.qty">{{ r.data.qty }}</template><span v-else class="muted">（空）</span></td>
                                <td>{{ r.data?.wh }}</td>
                                <td>
                                    <template v-if="r.data?.cats?.length"><Pill v-for="c in r.data.cats" :key="c" type="warn" no-dot style="margin-right: 4px">{{ CATEGORY_NAMES[c] ?? c }}</Pill></template>
                                    <span v-else class="muted">正常</span>
                                </td>
                                <template v-if="canAmount">
                                    <td class="num">{{ r.data?.cost || '' }}<span v-if="!r.data?.cost" class="muted">（空）</span></td>
                                    <td class="num">{{ r.data?.price || '' }}<span v-if="!r.data?.price" class="muted">（空）</span></td>
                                </template>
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
                <Icon name="check" />确认入库（新增 {{ (counts.new ?? 0).toLocaleString('en-US') }} 行、更新 {{ (counts.update ?? 0).toLocaleString('en-US') }} 行）
            </button>
            <button class="btn" type="button" :disabled="busy || processing" @click="reselect">重新选择文件</button>
            <span class="muted tiny">失败、无权限、冲突的行不入库，记入本批问题行，可下载失败文件改好后重新上传</span>
        </div>
    </template>

    <!-- 第 4 步：完成 -->
    <div v-else-if="step === 4 && batch" class="card">
        <div class="card-body">
            <StepBar :labels="STEPS" :cur="4" />
            <Notice type="good">
                已入库。批次 <b>{{ batch.batch_no }}</b>：新增 {{ n(counts.new) }} 行，更新 {{ n(counts.update) }} 行，无变化 {{ n(counts.same) }} 行；
                失败 {{ n(counts.fail) }} 行、无权限 {{ n(counts.denied) }} 行、冲突 {{ n(counts.conflict) }} 行未入库，已记入本批问题行。
            </Notice>
            <div class="toolbar">
                <RouterLink class="btn primary" :to="{ name: 'import-batch', params: { id: batch.id } }"><Icon name="list" />查看导入记录</RouterLink>
                <a v-if="batch.can_download_failures" class="btn" :href="`/api/imports/${batch.id}/failures`" download><Icon name="download" />下载失败文件</a>
                <button class="btn" type="button" @click="resetLocal">继续导入</button>
            </div>
            <div class="note-box">失败文件是原表格式，只含失败、无权限、冲突的行，最后一列是失败原因。改好后另存为新文件上传；一模一样的文件不支持二次上传。发货表不做撤销：传错的行重传覆盖，覆盖不了的由管理员在「订单与出库明细」里逐行删除。</div>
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
import { CATEGORY_NAMES, PROCESSING, ROW_STATUS, fileSize } from './shared';
import type { ImportBatch, ImportRowItem } from '@/types';

/**
 * 导入发货表（需求说明 v1.13 3.2，原型「导入发货表」）：上传文件 → 选择业务页 → 校验预览 → 完成。
 * - 上传：一模一样的文件已入库、或已上传还没入库的，后端拦截并给出提示（K-同文件）；大文件放后台处理，页面显示进度，可以接着上传下一个；
 * - 选择业务页：列出识别到的业务页（数据行数、订单日期范围），默认全选；跳过的页写明原因；
 * - 校验预览：统计卡片（可点击筛选）、只保留记录的类别行数、未建档 SKU、逐行结果（默认先显示失败、冲突、无权限的行，不显示地址电话）；
 *   确认时后端按当时的库重新校验，和预览不同就不入库、刷新预览并黄色提示（v1.10）；
 * - 「重新选择文件」放弃这次上传：本人刚传的不弹窗，从导入记录打开的先确认（3.5）；后端记操作日志。
 * 从导入记录「打开预览，继续确认」进来时带 ?batch=批次 ID，直接到校验预览。
 */
const STEPS = ['上传文件', '选择业务页', '校验预览', '完成'];
const STATUS_ORDER = ['fail', 'conflict', 'denied', 'update', 'new', 'same'];
const ROWS_SIZE = 50;
/** 第 1 步右边「识别规则」卡片（原型 ruleList）。 */
const RULES: [string, string, string][] = [
    ['layers', '自动找业务页', '前 10 行有「平台、订单日期、订单号、公司sku、数量」表头的页；Sheet2、汇总页自动跳过'],
    ['filter', '非真实发货', '仓库列含「缺货」「延迟」「延期」「刷单」「空包」，或等于 other、/，或 C 列标「待确认订单」'],
    ['shield', '店铺授权', '只入库你被授权店铺的行，其他店铺的行标「无权限」'],
    ['check-circle', '同一行的判断', '店铺 + 完整订单号 + 客户名称相同就是同一行，以最新上传为准'],
    ['download', '失败文件', '失败、无权限、冲突的行可下载，改好后另存为新文件上传'],
];

const auth = useAuth();
const route = useRoute();
const router = useRouter();
/** 能不能看成本、单价（orders.amount）。 */
const canAmount = computed(() => auth.can('orders.amount'));
/** 页头的「可导入店铺」：全部店铺，或授权店铺的代码。 */
const storesText = computed(() => `可导入店铺：${auth.user?.all_stores ? '全部' : (auth.user?.stores.join('、') || '无')}`);

/** 当前步骤；处理完后要去的步骤（上传后到「选择业务页」，其他到「校验预览」）；本次批次；是不是本页刚上传的（放弃时不弹窗）。 */
const step = ref(1);
const nextStep = ref(3);
const batch = ref<ImportBatch | null>(null);
const fresh = ref(false);
/** 是否正在上传或提交、拖拽状态、第 1 步的错误提示、隐藏的文件选择框。 */
const busy = ref(false);
const dragging = ref(false);
const error = ref('');
const fileInput = ref<HTMLInputElement | null>(null);
/** 第 2 步勾选的业务页。 */
const picked = reactive<Record<string, boolean>>({});

/** 预览表格：当前页的行、总数、页码、筛选（状态、所在页、店铺）、是否正在加载。 */
const rows = ref<ImportRowItem[]>([]);
const rowsTotal = ref(0);
const rowsPage = ref(1);
const rowsLoading = ref(false);
const filter = reactive({ status: '', sheet: '', store: '' });

/** 预览统计（summary）、各状态行数、是否在处理中、要入库的行数（新增 + 更新）。 */
const summary = computed(() => (batch.value?.summary ?? {}) as Record<string, unknown>);
const counts = computed(() => (summary.value.counts ?? batch.value?.counts ?? {}) as Record<string, number>);
const processing = computed(() => PROCESSING.includes(batch.value?.status ?? ''));
const toImport = computed(() => (counts.value.new ?? 0) + (counts.value.update ?? 0));
/** 能选的业务页（有数据行的），勾选了哪些，这次预览的是哪些页，涉及的店铺。 */
const businessSheets = computed(() => (batch.value?.sheets ?? []).filter((s) => s.business && !s.skip));
const pickedNames = computed(() => businessSheets.value.filter((s) => picked[s.name]).map((s) => s.name));
const selectedSheets = computed(() => (summary.value.sheets_selected ?? []) as string[]);
const stores = computed(() => (summary.value.stores ?? []) as string[]);
/** 未建档的公司 SKU 和行数。 */
const missingSkus = computed(() => (summary.value.missing_skus ?? []) as { value: string; rows: number }[]);
/** 只保留记录的各类别行数，拼成一句话。 */
const categoryText = computed(() => ((summary.value.categories ?? []) as { name: string; rows: number }[])
    .map((c) => `${c.name} ${c.rows.toLocaleString('en-US')} 行`).join('、'));
/** 订单日期范围。 */
const dateRangeText = computed(() => {
    const [from, to] = (summary.value.date_range ?? [null, null]) as [string | null, string | null];
    return from ? `${from} ~ ${to}` : '—';
});
/** 统计卡片：总行数 + 六种状态，状态卡片点一下只看这一类，再点取消。 */
const kpis = computed<KpiItem[]>(() => [
    { key: 'all', label: '总行数', value: Number(summary.value.rows ?? 0), unit: '行' },
    ...(['new', 'update', 'same', 'fail', 'denied', 'conflict'] as const).map((k) => ({
        key: k, label: ROW_STATUS[k][0], value: counts.value[k] ?? 0, unit: '行', cls: ROW_STATUS[k][1], clickable: true, on: filter.status === k,
    })),
]);

/** 数字加千分位，空值按 0。 */
function n(v: number | undefined) {
    return (v ?? 0).toLocaleString('en-US');
}

/** 这一行出问题的是不是这个字段（字段名前面带列字母，如「J 公司sku」）。 */
function isField(r: ImportRowItem, name: string) {
    return !!r.field && r.field.endsWith(name) && ['fail', 'denied'].includes(r.status);
}

/** 点统计卡片：按这个状态筛选（再点取消），回到第 1 页。 */
function pickStatus(k: string) {
    if (k === 'all') return;
    filter.status = filter.status === k ? '' : k;
    loadRows(1);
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

/** 上传文件，后端解析出各业务页和预览（大文件转后台，页面查进度）；处理完到「选择业务页」。被拦截时在上传卡片里显示原因。 */
async function upload(file: File) {
    error.value = '';
    busy.value = true;
    try {
        const body = new FormData();
        body.append('kind', 'shipping');
        body.append('file', file);
        const { data } = await http.post<ImportBatch>('/imports', body);
        fresh.value = true;
        nextStep.value = 2;
        show(data);
    } catch (e) {
        error.value = errorText(e);
    } finally {
        busy.value = false;
    }
}

/**
 * 按批次状态显示：处理中继续查进度（停在当前步骤）；解析失败、已放弃回到第 1 步显示原因；
 * 待确认到 nextStep（上传后是「选择业务页」，其他是「校验预览」）；已入库到「完成」。
 */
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
        step.value = 4;
        return;
    }
    step.value = nextStep.value === 2 ? 2 : 3;
    if (step.value === 2) {
        for (const s of businessSheets.value) picked[s.name] = selectedSheets.value.includes(s.name);
    } else {
        loadRows(1);
    }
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

/** 第 2 步「开始校验」：勾选的就是已经预览的页时直接看结果；换了勾选就按新的页重新预览。 */
async function validate() {
    if (!batch.value) return;
    nextStep.value = 3;
    const same = pickedNames.value.length === selectedSheets.value.length && pickedNames.value.every((s) => selectedSheets.value.includes(s));
    if (same) {
        show(batch.value);
        return;
    }
    busy.value = true;
    try {
        const { data } = await http.post<ImportBatch>(`/imports/${batch.value.id}/preview`, { sheets: pickedNames.value });
        step.value = 3;
        show(data);
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        busy.value = false;
    }
}

/** 取预览表格的一页（默认先显示失败、冲突、无权限的行），可以按状态、所在页、店铺筛选。 */
async function loadRows(p: number) {
    if (!batch.value) return;
    rowsLoading.value = true;
    rowsPage.value = p;
    try {
        const params = { page: p, per_page: ROWS_SIZE, problems_first: 1, status: filter.status || undefined, sheet: filter.sheet || undefined, store: filter.store || undefined };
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
 * 确认入库：后端重新校验，结果和预览一样就入库（到「完成」）；不一样就刷新预览，留在这一步并黄色提示。
 * 同一个文件已被别人先入库时，这一份自动放弃，回到第 1 步显示 K-同文件 的提示。
 */
async function commit() {
    if (!batch.value) return;
    busy.value = true;
    try {
        const { data } = await http.post<ImportBatch>(`/imports/${batch.value.id}/commit`);
        filter.status = '';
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

/**
 * 「重新选择文件」：放弃这次上传（删文件和预览结果，后端记操作日志），回到第 1 步。
 * 本页刚上传的不弹窗；从导入记录打开的批次先确认（3.5）。
 */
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
    Object.assign(filter, { status: '', sheet: '', store: '' });
    step.value = 1;
    if (route.query.batch) router.replace({ query: {} });
}

/** 从导入记录「打开预览，继续确认」进来（?batch=ID）：取这个批次，直接到校验预览。 */
onMounted(async () => {
    const id = Number(route.query.batch);
    if (!id) return;
    try {
        const { data } = await http.get<ImportBatch>(`/imports/${id}`);
        nextStep.value = 3;
        step.value = 3;
        show(data);
    } catch (e) {
        error.value = errorText(e);
    }
});

onBeforeUnmount(() => clearTimeout(timer));
</script>
