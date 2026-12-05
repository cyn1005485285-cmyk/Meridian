<template>
    <PageHead eyebrow="INVENTORY" title="库存" :sub="['当前库存 = 每个 SKU 最近一次导入覆盖后的值', `授权仓库 ${authorized.length} 个`, `最近更新 ${data?.latest ?? '—'}`]">
        <template #actions>
            <RouterLink v-if="auth.can('import.inventory')" class="btn primary" :to="{ name: 'import-inventory' }"><Icon name="upload" />导入库存表</RouterLink>
        </template>
    </PageHead>

    <div class="risk-summary">
        <div class="risk-cell"><small>SKU 数</small><strong>{{ n(data?.totals.skus) }}<em>个</em></strong><div class="risk-label">{{ filter.onlyStock ? '只看有库存' : '全部' }}</div></div>
        <div class="risk-cell"><small>海外仓合计</small><strong>{{ n(data?.totals.overseas) }}<em>件</em></strong><div class="risk-label">所选海外仓相加</div></div>
        <div class="risk-cell cool"><small>平台仓合计</small><strong>{{ n(data?.totals.platform) }}<em>件</em></strong><div class="risk-label">FBA、CG</div></div>
        <div class="risk-cell"><small>全渠道合计</small><strong>{{ n(data?.totals.total) }}<em>件</em></strong><div class="risk-label">只算你有权限的仓库</div></div>
    </div>

    <div class="toolbar">
        <MultiSelect v-model="filter.whs" label="仓库" :options="whOptions" @update:model-value="load" />
        <label class="search-field" style="min-width: 220px"><Icon name="search" /><input v-model="filter.q" placeholder="公司 SKU 或主 SKU" @input="search"></label>
        <label class="check-chip"><input v-model="filter.onlyStock" type="checkbox" @change="load">只看有库存</label>
        <label class="check-chip"><input v-model="filter.group" type="checkbox">按主 SKU 分组</label>
        <span class="spacer" />
        <span class="muted tiny">库存只按仓库筛选，不按店铺筛选</span>
    </div>

    <div class="card table-card">
        <div class="table-head">
            <div>
                <h3 class="card-title">各仓可售数</h3>
                <p class="card-sub">点 SKU 打开详情：各仓可售、库存变更记录（每次导入时各仓的原值 → 新值）</p>
            </div>
            <div class="page-actions" />
        </div>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th rowspan="2">公司 SKU</th><th rowspan="2">所属主 SKU</th><th rowspan="2">组装</th>
                        <th v-if="overseasCols.length" class="grp" :colspan="overseasCols.length">海外仓</th>
                        <th v-if="platformCols.length" class="grp" :colspan="platformCols.length">平台仓</th>
                        <th rowspan="2" class="num">海外仓合计</th><th rowspan="2" class="num">全渠道合计</th><th rowspan="2">库存更新日期</th>
                    </tr>
                    <tr><th v-for="w in cols" :key="w.id" class="num">{{ w.name }}</th></tr>
                </thead>
                <tbody>
                    <tr v-if="data" class="sum">
                        <td>合计（{{ n(data.totals.skus) }} 个 SKU）</td><td /><td />
                        <td v-for="w in cols" :key="w.id" class="num">{{ n(data.totals.by_wh[w.id]) }}</td>
                        <td class="num">{{ n(data.totals.overseas) }}</td><td class="num"><b>{{ n(data.totals.total) }}</b></td><td />
                    </tr>
                    <tr v-if="!lines.length" class="empty-row"><td :colspan="cols.length + 6">{{ loading ? '正在加载…' : '没有符合条件的库存' }}</td></tr>
                    <tr v-for="l in lines" :key="l.key" :class="l.cls">
                        <td>
                            <template v-if="l.group">
                                <span class="caret" role="button" @click="toggle(l.key)"><Icon :name="open[l.key] ? 'chevron-down' : 'chevron-right'" /></span>{{ l.key }}
                                <span class="muted tiny">{{ l.count }} 个 SKU 合计</span>
                            </template>
                            <a v-else class="link" @click="detailSku = l.sku ?? null">{{ l.sku }}</a>
                        </td>
                        <td>{{ l.main ?? '' }}</td>
                        <td>
                            <Pill v-if="l.group && l.isSet" type="info" no-dot>整套</Pill>
                            <span v-else-if="l.set" class="tag">{{ l.set[0] }} {{ l.set[1] }}/{{ l.set[2] }}</span>
                        </td>
                        <td v-for="w in cols" :key="w.id" class="num"><template v-if="l.byWh[w.id]">{{ n(l.byWh[w.id]) }}</template><span v-else class="muted">0</span></td>
                        <td class="num">{{ n(l.overseas) }}</td>
                        <td class="num"><b>{{ n(l.total) }}</b></td>
                        <td class="muted nowrap">{{ l.updated ?? '' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <SkuDetailDrawer v-if="detailSku" :sku="detailSku" :warehouse-ids="filter.whs" @close="detailSku = null" />
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import PageHead from '@/components/ui/PageHead.vue';
import Icon from '@/components/ui/Icon.vue';
import Pill from '@/components/ui/Pill.vue';
import MultiSelect from '@/components/ui/MultiSelect.vue';
import SkuDetailDrawer from './SkuDetailDrawer.vue';
import http, { errorText } from '@/api/http';
import { toast } from '@/composables/toast';
import { useAuth } from '@/stores/auth';
import type { StockList, StockRow, WarehouseInfo } from '@/types';

/**
 * 库存（需求说明 v1.14 3.7，原型「库存」，权限 inventory.view）：
 * - 当前库存 = 每个 SKU 最近一次导入覆盖后的值（D-库存覆盖）；只显示本人有权限的仓库，合计也只算这些仓（2.2）；
 * - 筛选：仓库（可搜索多选，默认全部授权仓库）、SKU 搜索（公司 SKU 和主 SKU）、只看有库存（默认勾选）、按主 SKU 分组（D-库存筛选，不按店铺筛选）；
 * - 列表：公司 SKU、所属主 SKU、组装、各仓可售数（表头分海外仓、平台仓两组）、海外仓合计、全渠道合计、库存更新日期；第一行是合计行；
 *   按主 SKU 分组时主 SKU 行显示其下各 SKU 的合计，可展开；
 * - 点 SKU 打开 SKU 详情（3.14）：各仓可售（按页面上选的仓库）和库存变更记录。
 */
const auth = useAuth();

/** 全部授权仓库（筛选选项，首次加载时取得）、接口数据、是否正在加载、筛选条件、分组展开状态、打开详情的 SKU。 */
const authorized = ref<WarehouseInfo[]>([]);
const data = ref<StockList | null>(null);
const loading = ref(false);
const filter = reactive({ whs: [] as number[], q: '', onlyStock: true, group: false });
const open = reactive<Record<string, boolean>>({});
const detailSku = ref<string | null>(null);

/** 仓库多选的选项；表头的列（所选仓库，海外仓在前）。 */
const whOptions = computed(() => authorized.value.map((w) => ({ value: w.id, label: w.name })));
const cols = computed(() => data.value?.warehouses ?? []);
const overseasCols = computed(() => cols.value.filter((w) => w.kind === 'overseas'));
const platformCols = computed(() => cols.value.filter((w) => w.kind !== 'overseas'));

/** 表格的一行：普通 SKU 行，或分组时的主 SKU 合计行（group）和展开的子行（cls = child）。 */
interface Line {
    key: string;
    sku?: string;
    main: string | null;
    set: [string, number, number] | null;
    byWh: Record<string, number>;
    overseas: number;
    total: number;
    updated: string | null;
    cls?: string;
    group?: boolean;
    count?: number;
    isSet?: boolean;
}

/** 一个 SKU 的行。 */
function skuLine(r: StockRow, cls?: string): Line {
    return { key: r.sku, sku: r.sku, main: r.main_sku, set: r.set, byWh: r.by_wh, overseas: r.overseas, total: r.total, updated: r.updated_on, cls };
}

/**
 * 表格行：不分组时逐个 SKU；按主 SKU 分组时，主 SKU 下只有它自己就照常一行，有多个（或只有子 SKU）就出一行合计、点开看各 SKU（原型同此）。
 */
const lines = computed<Line[]>(() => {
    const rows = data.value?.rows ?? [];
    if (!filter.group) return rows.map((r) => skuLine(r));
    const groups = new Map<string, StockRow[]>();
    for (const r of rows) {
        const m = r.main_sku ?? r.sku;
        groups.set(m, [...(groups.get(m) ?? []), r]);
    }
    const out: Line[] = [];
    for (const m of [...groups.keys()].sort()) {
        const list = groups.get(m)!;
        if (list.length === 1 && list[0].sku === m) {
            out.push(skuLine(list[0]));
            continue;
        }
        const byWh: Record<string, number> = {};
        for (const r of list) for (const [id, q] of Object.entries(r.by_wh)) byWh[id] = (byWh[id] ?? 0) + q;
        out.push({
            key: m, main: null, set: null, byWh, group: true, cls: 'grp', count: list.length, isSet: list.some((r) => r.set?.[0] === m),
            overseas: list.reduce((a, r) => a + r.overseas, 0), total: list.reduce((a, r) => a + r.total, 0), updated: null,
        });
        if (open[m]) for (const r of list) out.push(skuLine(r, 'child'));
    }
    return out;
});

/** 数字加千分位，空值按 0。 */
function n(v: number | undefined) {
    return (v ?? 0).toLocaleString('en-US');
}

/** 展开或收起一个主 SKU 分组。 */
function toggle(m: string) {
    open[m] = !open[m];
}

/** SKU 搜索：输入停 300 毫秒后再查。 */
let searchTimer: ReturnType<typeof setTimeout> | undefined;
function search() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(load, 300);
}

/** 按筛选条件取库存。首次加载不带仓库（= 全部授权仓库），把返回的仓库记为授权仓库、并全选。只认最后一次请求的结果。 */
let seq = 0;
async function load() {
    const my = ++seq;
    loading.value = true;
    try {
        const params = { warehouse_ids: filter.whs.length ? filter.whs : undefined, q: filter.q.trim() || undefined, only_stock: filter.onlyStock ? 1 : 0 };
        if (authorized.value.length && !filter.whs.length) {
            // 一个仓库都没选：不显示任何仓库（不去请求「全部」）
            data.value = { warehouses: [], latest: data.value?.latest ?? null, rows: [], totals: { skus: 0, by_wh: {}, overseas: 0, platform: 0, total: 0 } };
            return;
        }
        const res = await http.get<StockList>('/stock', { params });
        if (my !== seq) return;
        data.value = res.data;
        if (!authorized.value.length) {
            authorized.value = res.data.warehouses;
            filter.whs = res.data.warehouses.map((w) => w.id);
        }
    } catch (e) {
        if (my === seq) toast(errorText(e), 'error');
    } finally {
        if (my === seq) loading.value = false;
    }
}

onMounted(load);
onBeforeUnmount(() => clearTimeout(searchTimer));
</script>
