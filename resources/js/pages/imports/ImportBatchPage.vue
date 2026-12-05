<template>
    <div v-if="notFound" class="error-panel">
        <Icon name="error" />
        <h2>找不到这个批次</h2>
        <p>批次不存在、已放弃，或你没有查看权限。</p>
        <RouterLink class="btn" :to="{ name: 'import-records' }">返回导入记录</RouterLink>
    </div>

    <template v-else-if="batch">
        <PageHead eyebrow="IMPORT BATCH" :title="`批次 ${batch.batch_no ?? ''}`"
            :sub="[KIND_SHORT[batch.kind]?.[0] ?? batch.kind_name, batch.original_name, batch.user?.name ?? '', batch.created_at ?? '']">
            <template #actions>
                <RouterLink class="btn" :to="{ name: 'import-records' }">返回导入记录</RouterLink>
                <template v-if="batch.status === 'committed'">
                    <a v-if="batch.can_download_failures" class="btn" :href="`/api/imports/${batch.id}/failures`" download><Icon name="download" />下载失败文件</a>
                    <a v-if="batch.can_download_file" class="btn" :href="`/api/imports/${batch.id}/file`" download><Icon name="file" />下载原文件</a>
                </template>
            </template>
        </PageHead>

        <!-- 处理中（含排队） -->
        <Notice v-if="PROCESSING.includes(batch.status)">这个批次在后台处理中（{{ batch.progress }}%），处理完后变成「待确认」或「已完成」。处理中的批次不能放弃。</Notice>

        <!-- 解析失败（v1.14）：只显示失败原因，没有预览；上传人本人、系统管理员可以放弃 -->
        <template v-else-if="batch.status === 'failed'">
            <Notice type="bad">解析失败：{{ (batch.error || '文件读不出来').replace(/[。.]$/, '') }}。这个批次没有预览，不能确认入库；同一个文件改好后可以直接重新上传。</Notice>
            <div class="toolbar" style="margin-top: 15px">
                <button v-if="batch.can_discard" class="btn danger" type="button" @click="discard">放弃这次上传</button>
                <span class="muted tiny">上传人本人或系统管理员可以放弃；不放弃就一直留在导入记录里</span>
            </div>
        </template>

        <!-- 待确认 -->
        <template v-else-if="batch.status === 'previewed'">
            <Notice type="warn">预览已经出来，还没入库。确认时按最新数据重新校验，和预览不同会先刷新预览，再确认才入库。同一个文件在这个批次放弃之前不能再上传。</Notice>
            <div class="mt-15"><MiniKpis :items="kpis" /></div>
            <div class="toolbar" style="margin-top: 15px">
                <button v-if="batch.can_confirm && confirmRoute" class="btn primary" type="button" @click="goConfirm"><Icon name="check" />打开预览，继续确认</button>
                <button v-if="batch.can_discard" class="btn danger" type="button" @click="discard">放弃这次上传</button>
                <span class="muted tiny">{{ batch.is_owner ? '' : '上传人本人或系统管理员可以放弃；' }}放弃后删掉批次和文件，同一个文件可以重新上传</span>
            </div>
        </template>

        <!-- 已完成：统计和问题行 -->
        <template v-else>
            <MiniKpis :items="kpis" />
            <div v-if="batch.kind === 'shipping' && batch.problems && !batch.can_download_failures" class="mt-15">
                <Notice type="warn">失败文件含客户资料，只有上传人本人和有「查看客户资料」权限的人能下载。</Notice>
            </div>
            <div class="card table-card">
                <div class="table-head">
                    <div>
                        <h3 class="card-title">问题行</h3>
                        <p class="card-sub">失败文件是原表格式，只含问题行，最后一列是失败原因；改好后另存为新文件上传</p>
                    </div>
                    <div class="page-actions" />
                </div>
                <div class="table-wrap">
                    <table class="data">
                        <thead><tr><th>页</th><th class="num">行号</th><th>字段</th><th>原值</th><th>原因</th></tr></thead>
                        <tbody>
                            <tr v-if="!rows.length" class="empty-row"><td colspan="5">{{ rowsLoading ? '正在加载…' : '本批没有问题行' }}</td></tr>
                            <tr v-for="r in rows" :key="r.id">
                                <td>{{ r.sheet }}</td>
                                <td class="num">{{ r.row_no }}</td>
                                <td>{{ r.field }}</td>
                                <td class="mono">{{ r.data?.raw ?? '' }}</td>
                                <td class="wrap">{{ ROW_STATUS[r.status]?.[0] ?? r.status }}：{{ r.message }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <TablePager :total="rowsTotal" :page="rowsPage" :size="ROWS_SIZE" @go="loadRows" />
            </div>
        </template>
    </template>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import PageHead from '@/components/ui/PageHead.vue';
import Icon from '@/components/ui/Icon.vue';
import Notice from '@/components/ui/Notice.vue';
import MiniKpis, { type KpiItem } from '@/components/ui/MiniKpis.vue';
import TablePager from '@/components/ui/TablePager.vue';
import http, { errorText } from '@/api/http';
import { toast } from '@/composables/toast';
import { confirmDialog } from '@/composables/confirm';
import { KIND_SHORT, PROCESSING, ROW_STATUS } from './shared';
import type { ImportBatch, ImportRowItem } from '@/types';

/**
 * 批次详情（需求说明 v1.14 3.5，原型「批次详情」）：
 * - 已完成：统计卡片和问题行（所在页、行号、字段、原值、原因），下载失败文件（发货表：上传人本人或有 orders.customer）、
 *   下载原文件（发货表要 orders.customer）；
 * - 待确认：统计卡片，「打开预览，继续确认」（只有上传人本人）、「放弃这次上传」（上传人本人和系统管理员，先弹窗确认）；
 * - 处理中（含排队）：显示进度，每 2 秒刷新，不能放弃；
 * - 解析失败（v1.14）：只显示失败原因，没有预览、不能确认入库；上传人本人和系统管理员可以放弃（弹窗确认），不放弃就一直留着。
 */
const ROWS_SIZE = 50;
const route = useRoute();
const router = useRouter();

/** 批次、找不到（不存在、已放弃或没有权限）、问题行表格的当前页、总数、页码、是否正在加载。 */
const batch = ref<ImportBatch | null>(null);
const notFound = ref(false);
const rows = ref<ImportRowItem[]>([]);
const rowsTotal = ref(0);
const rowsPage = ref(1);
const rowsLoading = ref(false);

/** 统计卡片：总行数、新增、更新（库存表叫「有变化」）、无变化、失败、无权限、冲突；库存表、商品清单没有无权限、冲突。 */
const kpis = computed<KpiItem[]>(() => {
    const b = batch.value;
    const c = b?.counts ?? {};
    const keys = b?.kind === 'shipping' ? ['new', 'update', 'same', 'fail', 'denied', 'conflict'] : ['new', 'update', 'same', 'fail'];
    return [
        { key: 'all', label: '总行数', value: b?.rows ?? keys.reduce((s, k) => s + (c[k] ?? 0), 0) },
        ...keys.map((k) => ({ key: k, label: k === 'update' && b?.kind === 'inventory' ? '有变化' : ROW_STATUS[k][0], value: c[k] ?? 0, cls: ROW_STATUS[k][1] })),
    ];
});

/** 「打开预览，继续确认」去哪个导入页。 */
const confirmRoute = computed(() => ({ shipping: 'import-shipping', inventory: 'import-inventory', products: 'import-products' } as Record<string, string>)[batch.value?.kind ?? '']);

/** 取批次；处理中的 2 秒后再取一次；已完成的取问题行。 */
let timer: ReturnType<typeof setTimeout> | undefined;
async function load() {
    clearTimeout(timer);
    try {
        const { data } = await http.get<ImportBatch>(`/imports/${route.params.id}`);
        if (data.status === 'discarded') {
            notFound.value = true;
            return;
        }
        batch.value = data;
        if (PROCESSING.includes(data.status)) {
            timer = setTimeout(load, 2000);
        } else if (data.status === 'committed') {
            loadRows(1);
        }
    } catch {
        notFound.value = true;
    }
}

/** 取一页问题行（发货表：失败、无权限、冲突；库存表、商品清单：失败）。 */
async function loadRows(p: number) {
    if (!batch.value) return;
    rowsLoading.value = true;
    rowsPage.value = p;
    try {
        const params = { page: p, per_page: ROWS_SIZE, status: batch.value.problem_statuses ?? ['fail', 'denied', 'conflict'] };
        const { data } = await http.get<{ data: ImportRowItem[]; total: number }>(`/imports/${batch.value.id}/rows`, { params });
        rows.value = data.data;
        rowsTotal.value = data.total;
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        rowsLoading.value = false;
    }
}

/** 打开这个批次的预览继续确认（导入页带 ?batch=ID，直接到校验预览）。 */
function goConfirm() {
    if (batch.value && confirmRoute.value) router.push({ name: confirmRoute.value, query: { batch: String(batch.value.id) } });
}

/** 放弃这次上传：先弹窗确认，后端删批次和文件、记操作日志，回到导入记录。 */
async function discard() {
    const b = batch.value;
    if (!b) return;
    const ok = await confirmDialog({
        eyebrow: 'DISCARD', title: '放弃这次上传？', sub: `${b.batch_no} · ${b.original_name}`,
        message: '会删掉批次和上传的文件，不能恢复；放弃后同一个文件可以重新上传', noticeType: 'warn', okText: '放弃这次上传', danger: true,
    });
    if (!ok) return;
    try {
        await http.delete(`/imports/${b.id}`);
        toast('已放弃这次上传');
        router.push({ name: 'import-records' });
    } catch (e) {
        toast(errorText(e), 'error');
    }
}

onMounted(load);
onBeforeUnmount(() => clearTimeout(timer));
</script>
