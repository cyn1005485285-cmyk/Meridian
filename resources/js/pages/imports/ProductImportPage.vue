<template>
    <PageHead eyebrow="IMPORT · PRODUCTS" title="导入商品清单" :sub="['按公司 SKU 匹配：没有就新增，有就更新', '模板里留空的列保留原值']">
        <template #actions>
            <a class="btn" href="/api/products/template" download><Icon name="download" />下载导入模板</a>
        </template>
    </PageHead>
    <QueueNotice />

    <!-- 第 1 步：上传文件 -->
    <div v-if="step === 1" class="import-panel">
        <div class="card">
            <div class="card-head"><div><h3 class="card-title">上传商品清单</h3><p class="card-sub">用「商品清单导入模板.xlsx」填写，第 2–4 行示例导入前删除</p></div></div>
            <div class="card-body">
                <Steps :cur="1" />
                <div class="dropzone" :class="{ dragging }" role="button" tabindex="0" @click="pick" @keydown.enter="pick"
                    @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="onDrop">
                    <Icon name="upload" />
                    <strong>{{ busy ? '正在上传和校验…' : '点击或拖拽商品清单文件到这里' }}</strong>
                    <p>只支持 .xlsx</p>
                    <input ref="fileInput" type="file" accept=".xlsx" @change="onPick">
                </div>
                <div v-if="error" style="margin-top: 12px"><Notice type="bad">{{ error }}</Notice></div>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><div><h3 class="card-title">填写要求</h3></div></div>
            <div class="card-body">
                <div class="template-list">
                    <div v-for="r in RULES" :key="r[1]" class="template-row"><Icon :name="r[0]" /><div><strong>{{ r[1] }}</strong><small>{{ r[2] }}</small></div></div>
                </div>
            </div>
        </div>
    </div>

    <!-- 第 2 步：校验预览（后台处理中时显示进度） -->
    <template v-else-if="step === 2 && batch">
        <div class="card">
            <div class="card-body" style="padding-bottom: 6px">
                <Steps :cur="2" />
                <Notice v-if="processing">正在处理「{{ batch.original_name }}」…{{ batch.progress ? `（${batch.progress}%）` : '' }}文件较大时在后台处理，可以先离开这个页面。</Notice>
                <Notice v-else-if="batch.status === 'failed'" type="bad">{{ batch.error }}</Notice>
                <template v-else>
                    <Notice v-if="summary.changed_on_commit" type="warn">预览后数据有变化，已按最新数据重新校验，请核对后再确认</Notice>
                    <Notice v-if="summary.price_ignored" type="warn">当前身份没有「查看采购价」权限，模板里的最新采购价、采购价币种列已忽略。</Notice>
                    <Notice v-if="Number(summary.skipped_examples)">跳过 {{ summary.skipped_examples }} 行模板示例（备注以「示例：」开头）</Notice>
                    <Notice v-if="batch.error" type="bad">{{ batch.error }}</Notice>
                </template>
            </div>
        </div>
        <template v-if="batch.status === 'previewed'">
            <div class="mt-15"><MiniKpis :items="kpis" @pick="pickStatus" /></div>
            <div class="card table-card">
                <div class="table-head">
                    <div>
                        <h3 class="card-title">逐行校验结果</h3>
                        <p class="card-sub">{{ batch.original_name }} · {{ String(summary.sheet ?? '') }} 页 · 失败的行排在前面</p>
                    </div>
                    <div class="page-actions" />
                </div>
                <div class="table-wrap">
                    <table class="data">
                        <thead><tr><th>状态</th><th class="num">行号</th><th>公司 SKU</th><th>所属主 SKU</th><th>说明</th></tr></thead>
                        <tbody>
                            <tr v-if="!rows.length" class="empty-row"><td colspan="5">{{ rowsLoading ? '正在加载…' : '没有符合条件的行' }}</td></tr>
                            <tr v-for="r in rows" :key="r.id">
                                <td><Pill :type="ROW_STATUS[r.status]?.[1]">{{ ROW_STATUS[r.status]?.[0] ?? r.status }}</Pill></td>
                                <td class="num">{{ r.row_no }}</td>
                                <td>{{ r.ref }}</td>
                                <td>{{ r.data?.main ?? '' }}</td>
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
                <Icon name="check" />确认导入（新增 {{ counts.new ?? 0 }}、更新 {{ counts.update ?? 0 }}）
            </button>
            <button class="btn" type="button" :disabled="busy || processing" @click="reset(true)">重新选择文件</button>
        </div>
    </template>

    <!-- 第 3 步：完成 -->
    <div v-else-if="step === 3 && batch" class="card">
        <div class="card-body">
            <Steps :cur="3" />
            <Notice type="good">已导入。批次 <b>{{ batch.batch_no }}</b>：新增 {{ counts.new ?? 0 }}、更新 {{ counts.update ?? 0 }}、无变化 {{ counts.same ?? 0 }}、失败 {{ counts.fail ?? 0 }}。</Notice>
            <div class="toolbar">
                <RouterLink class="btn primary" :to="{ name: 'products' }"><Icon name="box" />查看商品清单</RouterLink>
                <a v-if="batch.can_download_failures" class="btn" :href="`/api/imports/${batch.id}/failures`" download><Icon name="download" />下载失败文件</a>
                <button class="btn" type="button" @click="reset(false)">继续导入</button>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, defineComponent, h, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import PageHead from '@/components/ui/PageHead.vue';
import Icon from '@/components/ui/Icon.vue';
import Notice from '@/components/ui/Notice.vue';
import Pill from '@/components/ui/Pill.vue';
import MiniKpis, { type KpiItem } from '@/components/ui/MiniKpis.vue';
import TablePager from '@/components/ui/TablePager.vue';
import QueueNotice from '@/components/QueueNotice.vue';
import http, { errorText } from '@/api/http';
import { toast } from '@/composables/toast';
import { confirmDialog } from '@/composables/confirm';
import type { ImportBatch, ImportRowItem } from '@/types';

/**
 * 导入商品清单（需求说明 v1.12 3.4，原型「导入商品清单」）：上传文件 → 校验预览 → 完成。
 * - 预览：统计卡片（新增、更新、无变化、失败，可以点了只看这一类），逐行结果表（失败的行排在前面）；
 * - 确认时后端按当时的库重新校验，和预览不同就不入库、刷新预览并黄色提示，再点确认才入库（v1.10）；
 * - 备注以「示例：」开头的模板示例行，后端跳过，顶部提示跳过了几行（知识库 03 #62）；
 * - 「重新选择文件」放弃这次上传（后端记操作日志）：本页刚上传的不弹窗，从导入记录打开的先确认（v1.13 3.5）；完成后可以下载失败文件。
 * 大文件在后台处理：页面每 1.5 秒查一次进度。从导入记录「打开预览，继续确认」进来时带 ?batch=批次 ID，直接到校验预览。
 */
const RULES: [string, string, string][] = [
    ['file', '商品清单导入模板.xlsx', '24 列；公司SKU 必填；含填写说明页和下拉选项'],
    ['layers', '组装分件', '公司 SKU 写成「整套SKU-序号OF总件数」自动识别，整套 SKU 须已建档或在同一文件里'],
    ['link', '所属主 SKU', '为空表示自己是主 SKU；只能指向主 SKU，不能指向其他用名'],
    ['edit', '清空字段', '模板留空不会清空原值，要清空请到商品清单页面编辑'],
    ['box', '图片', '不在模板里，到商品清单页面上传'],
];

/** 行状态的中文名和标签颜色（需求说明 2.4「状态标签」）。 */
const ROW_STATUS: Record<string, [string, string]> = { new: ['新增', 'good'], update: ['更新', 'info'], same: ['无变化', 'mute'], fail: ['失败', 'bad'] };
const ROWS_SIZE = 50;

/** 步骤条（规划包 steps）：上传文件 → 校验预览 → 完成。 */
const Steps = defineComponent({
    props: { cur: { type: Number, required: true } },
    setup: (p) => () => h('div', { class: 'steps' }, ['上传文件', '校验预览', '完成'].flatMap((t, i) => [
        i ? h('svg', { class: 'pipe-arrow' }, [h('use', { href: '#i-chevron-right' })]) : null,
        h('span', { class: ['step', i + 1 < p.cur ? 'done' : i + 1 === p.cur ? 'on' : ''] }, [h('b', i + 1 < p.cur ? '✓' : String(i + 1)), t]),
    ])),
});

/** 当前步骤、本次批次、是否正在上传或确认、拖拽状态、上传出错的提示、隐藏的文件选择框。 */
const step = ref(1);
const batch = ref<ImportBatch | null>(null);
const busy = ref(false);
const dragging = ref(false);
const error = ref('');
const fileInput = ref<HTMLInputElement | null>(null);
/** 是不是本页刚上传的批次（「重新选择文件」放弃时不弹窗）。 */
const fresh = ref(false);
const route = useRoute();
const router = useRouter();

/** 预览表格：当前页的行、总数、页码、按状态筛选、是否正在加载。 */
const rows = ref<ImportRowItem[]>([]);
const rowsTotal = ref(0);
const rowsPage = ref(1);
const rowsStatus = ref('');
const rowsLoading = ref(false);

/** 批次统计（summary 里）和各状态行数。 */
const summary = computed(() => (batch.value?.summary ?? {}) as Record<string, unknown>);
const counts = computed(() => (summary.value.counts ?? batch.value?.counts ?? {}) as Record<string, number>);
/** 后台还在处理（上传后解析、确认入库）。 */
const processing = computed(() => ['uploaded', 'previewing', 'committing'].includes(batch.value?.status ?? ''));
/** 有没有要入库的行（新增 + 更新）；没有时「确认导入」按钮不能点。 */
const toImport = computed(() => (counts.value.new ?? 0) + (counts.value.update ?? 0));

/** 统计卡片：点一下只看这一类，再点取消。 */
const kpis = computed<KpiItem[]>(() => (['new', 'update', 'same', 'fail'] as const).map((k) => ({
    key: k, label: ROW_STATUS[k][0], value: counts.value[k] ?? 0, cls: ROW_STATUS[k][1], clickable: true, on: rowsStatus.value === k,
})));

/** 点统计卡片：按这个状态筛选（再点取消），回到第 1 页。 */
function pickStatus(k: string) {
    rowsStatus.value = rowsStatus.value === k ? '' : k;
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

/** 上传文件，后端当场解析出预览（大文件转后台，页面查进度）。只认 .xlsx，旧版 .xls 由后端提示另存。 */
async function upload(file: File) {
    error.value = '';
    busy.value = true;
    try {
        const body = new FormData();
        body.append('kind', 'products');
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

/** 按批次状态显示对应步骤：已入库到第 3 步，其他留在第 2 步；处理中继续查进度，预览好了取第一页结果。 */
function show(b: ImportBatch) {
    batch.value = b;
    step.value = b.status === 'committed' ? 3 : 2;
    if (['uploaded', 'previewing', 'committing'].includes(b.status)) {
        poll();
    } else if (b.status === 'previewed') {
        rowsStatus.value = '';
        loadRows(1);
    }
}

/** 后台处理时每 1.5 秒查一次批次状态。 */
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

/** 取预览表格的一页（失败的行排在前面），可以按状态筛选。 */
async function loadRows(p: number) {
    if (!batch.value) return;
    rowsLoading.value = true;
    rowsPage.value = p;
    try {
        const params = { page: p, per_page: ROWS_SIZE, problems_first: 1, status: rowsStatus.value || undefined };
        const { data } = await http.get<{ data: ImportRowItem[]; total: number }>(`/imports/${batch.value.id}/rows`, { params });
        rows.value = data.data;
        rowsTotal.value = data.total;
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        rowsLoading.value = false;
    }
}

/** 确认导入：后端重新校验，结果和预览一样就入库（到第 3 步）；不一样就刷新预览，留在第 2 步并显示黄色提示。 */
async function commit() {
    if (!batch.value) return;
    busy.value = true;
    try {
        const { data } = await http.post<ImportBatch>(`/imports/${batch.value.id}/commit`);
        show(data);
        if (data.status === 'previewed' && (data.summary as Record<string, unknown> | null)?.changed_on_commit) {
            toast('预览后数据有变化，已重新校验，请核对后再确认', 'warn');
        }
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        busy.value = false;
    }
}

/**
 * 回到第 1 步。discard = true（预览页「重新选择文件」）时先放弃这次上传，后端删文件并记操作日志（3.5）；
 * 从导入记录打开的批次先弹窗确认，本页刚上传的不弹窗。
 */
async function reset(discard: boolean) {
    if (discard && batch.value && batch.value.status !== 'committed') {
        const b = batch.value;
        if (!fresh.value && !(await confirmDialog({
            eyebrow: 'DISCARD', title: '放弃这次上传？', sub: `${b.batch_no} · ${b.original_name}`,
            message: '会删掉批次和上传的文件，不能恢复；放弃后同一个文件可以重新上传', noticeType: 'warn', okText: '放弃这次上传', danger: true,
        }))) {
            return;
        }
        try {
            await http.delete(`/imports/${batch.value.id}`);
        } catch (e) {
            toast(errorText(e), 'error');
            return;
        }
    }
    clearTimeout(timer);
    batch.value = null;
    fresh.value = false;
    rows.value = [];
    error.value = '';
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

onBeforeUnmount(() => clearTimeout(timer));
</script>
