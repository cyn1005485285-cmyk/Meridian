<template>
    <OverlayPanel wide eyebrow="SKU DETAIL" :title="d?.sku ?? current" :sub="subText" @close="emit('close')">
        <template v-if="d">
            <div v-if="d.product.planned" style="margin-bottom: 10px"><Pill type="info" no-dot>计划上架</Pill> <span class="muted tiny">上架日期还没到，不判断无动销</span></div>
            <!-- 原型：分件提示「…；销量和补货按整套 X 计算，下面显示整套的数据」，销量和补货那半句随第一批 ④ 补上 -->
            <div v-if="d.part" style="margin-bottom: 10px"><Notice>{{ d.part.sku }} 是组装分件（{{ d.sku }} 第 {{ d.part.index }}/{{ d.part.total }} 件），下面显示整套的数据。</Notice></div>
            <div v-if="d.product.siblings.length" class="filter-chips" style="margin-bottom: 12px">
                <span class="fl">同一主 SKU</span>
                <button v-for="s in d.product.siblings" :key="s" class="chip" :class="{ on: s === d.sku }" type="button" @click="current = s">{{ s }}</button>
            </div>

            <!-- 各仓可售（inventory.view）：只含有权限、并在库存页选中的仓库 -->
            <div class="section-title" style="margin-top: 0">各仓可售 <small>只含你有权限、并在页面上选中的仓库</small></div>
            <template v-if="d.set">
                <Notice v-if="d.set.missing" type="warn">有分件没有库存记录，整套按缺项处理。</Notice>
                <div v-else class="table-wrap" style="border: 1px solid #eef3f0; border-radius: 10px">
                    <table class="data">
                        <thead><tr><th>仓库</th><th v-for="pt in setParts" :key="pt.sku" class="num">{{ pt.label }}</th><th class="num">可售套数</th></tr></thead>
                        <tbody>
                            <tr v-if="!setRows.length" class="empty-row"><td :colspan="setParts.length + 2">所选仓库都没有库存</td></tr>
                            <tr v-for="w in setRows" :key="w.id">
                                <td>{{ w.name }}</td>
                                <td v-for="pt in setParts" :key="pt.sku" class="num">{{ n(pt.by_wh[w.id]) }}</td>
                                <td class="num"><b>{{ n(d.set.by_wh[w.id]) }}</b></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
            <Notice v-else-if="!d.has_record" type="warn">{{ NOREC }}</Notice>
            <div v-else class="detail-kpis" style="grid-template-columns: repeat(4, 1fr)">
                <div v-for="w in skuWarehouses" :key="w.id" class="detail-kpi"><small>{{ w.name }}</small><strong>{{ n(d.by_wh[w.id]) }}</strong></div>
                <div v-if="!skuWarehouses.length" class="detail-kpi"><small>所选仓库</small><strong>0</strong></div>
            </div>

            <!-- 库存变更记录（D-变更记录）：新到旧；组装产品列出各分件的记录 -->
            <div class="section-title">库存变更记录</div>
            <div class="table-wrap" style="border: 1px solid #eef3f0; border-radius: 10px">
                <table class="data">
                    <thead><tr><th>库存日期</th><th v-if="d.set">分件</th><th>批次</th><th>导入人</th><th>变化（原值 → 新值）</th></tr></thead>
                    <tbody>
                        <tr v-if="!d.changes.length" class="empty-row"><td :colspan="d.set ? 5 : 4">暂无记录</td></tr>
                        <tr v-for="c in d.changes" :key="c.id">
                            <td class="nowrap">{{ c.stock_date }}</td>
                            <td v-if="d.set">{{ c.sku }}</td>
                            <td><RouterLink v-if="c.batch_id" class="link" :to="{ name: 'import-batch', params: { id: c.batch_id } }">{{ c.batch_no }}</RouterLink></td>
                            <td>{{ c.user }}</td>
                            <td class="wrap">
                                <template v-if="c.changes.length">
                                    <template v-for="(x, i) in c.changes" :key="x.name">{{ i ? '；' : '' }}{{ x.name }} {{ x.from }} → <span class="up">{{ x.to }}</span></template>
                                </template>
                                <span v-else class="muted">无变化</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
        <p v-else-if="error" class="muted">{{ error }}</p>
        <p v-else class="muted">正在加载…</p>
        <template #foot>
            <button class="btn" type="button" @click="emit('close')">关闭</button>
            <button v-if="auth.can('products.view') && d" class="btn" type="button" @click="toProduct"><Icon name="box" />商品资料</button>
        </template>
    </OverlayPanel>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import OverlayPanel from '@/components/ui/OverlayPanel.vue';
import Notice from '@/components/ui/Notice.vue';
import Pill from '@/components/ui/Pill.vue';
import Icon from '@/components/ui/Icon.vue';
import http, { errorText } from '@/api/http';
import { useAuth } from '@/stores/auth';
import type { StockDetail } from '@/types';

/**
 * SKU 详情抽屉（需求说明 v1.14 3.14，D-SKU详情）。这一批（第一批 ③）只有头部和 inventory.view 的两块：
 * - 头部：点分件按整套显示（头部资料取整套）；「同一主 SKU」只列不是分件的 SKU，只有一个时不显示（原型同此）；
 * - 各仓可售：只含本人有权限、并在库存页选中的仓库；没有库存记录显示「没有库存记录」（D-无库存记录）；
 *   组装产品（点分件也按整套显示）按仓库列出各分件和可售套数，有分件没有库存记录时整套缺项（D-组装、v1.12）；
 * - 库存变更记录：库存日期、批次号（点了去批次详情）、导入人、各仓「原值 → 新值」，只列有权限的仓库，变化全在没权限的仓库时显示「无变化」。
 * 「补货与提示」「近 60 天每日销量」「近 30 天各店铺销量」三块（sales.view）在第一批 ④ 动销与补货时加。
 * 底部：关闭；有 products.view 时「商品资料」打开商品清单里的商品详情（3.1）。
 */
const props = defineProps<{ sku: string; warehouseIds: number[] }>();
const emit = defineEmits<{ close: [] }>();
const NOREC = '没有库存记录：这个 SKU 还没出现在任何一次库存导入里';

const auth = useAuth();
const router = useRouter();
/** 当前显示的 SKU（点「同一主 SKU」的标签可以切换）、接口数据、加载失败的原因。 */
const current = ref(props.sku);
const d = ref<StockDetail | null>(null);
const error = ref('');

/** 抽屉标题下的一行：主 SKU、SPU、等级、状态、上架日期。 */
const subText = computed(() => {
    const p = d.value?.product;
    if (!p) return '正在加载…';
    return [`主 SKU ${p.main_sku ?? d.value?.sku}`, p.spu, p.grade ? `等级 ${p.grade}` : null, p.status,
        `上架日期 ${p.launch_date ? p.launch_date + (p.planned ? ' · 计划上架' : '') : '未填'}`].filter(Boolean).join(' · ');
});

/** 单个 SKU：可售数不为 0 的仓库（原型同此，全是 0 时显示「所选仓库 0」）。 */
const skuWarehouses = computed(() => (d.value?.warehouses ?? []).filter((w) => (d.value?.by_wh[w.id] ?? 0) !== 0));

/** 组装产品：表头的各分件（几种包装时写「第 i/n 件」）。 */
const setParts = computed(() => {
    const packs = d.value?.set?.packs.filter((p) => p.state === 'ok') ?? [];
    return packs.flatMap((p) => p.parts.map((pt) => ({ ...pt, label: packs.length > 1 ? `第 ${pt.index}/${p.total} 件` : `第 ${pt.index} 件` })));
});
/** 组装产品：至少一个分件有库存的仓库。 */
const setRows = computed(() => (d.value?.warehouses ?? []).filter((w) => setParts.value.some((pt) => (pt.by_wh[w.id] ?? 0) > 0)));

/** 数字加千分位，空值按 0。 */
function n(v: number | undefined) {
    return (v ?? 0).toLocaleString('en-US');
}

/** 取这个 SKU 的库存详情（带上库存页选中的仓库）。 */
async function load() {
    d.value = null;
    error.value = '';
    try {
        const { data } = await http.get<StockDetail>('/stock/detail', { params: { sku: current.value, warehouse_ids: props.warehouseIds } });
        d.value = data;
    } catch (e) {
        error.value = errorText(e);
    }
}
watch(current, load, { immediate: true });

/** 「商品资料」：到商品清单打开这个 SKU 的商品详情（点分件时打开整套，和抽屉显示的一致）。 */
function toProduct() {
    router.push({ name: 'products', query: { detail: d.value?.sku ?? current.value } });
}
</script>
