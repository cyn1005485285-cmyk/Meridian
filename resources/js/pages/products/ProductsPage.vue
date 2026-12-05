<template>
    <PageHead eyebrow="PRODUCT CATALOG" title="商品清单" :sub="[`${stats.total.toLocaleString('en-US')} 个 SKU`, `主 SKU ${stats.mains.toLocaleString('en-US')} 个`, '主 SKU 关系来自 SKU对照表']">
        <template v-if="canManage" #actions>
            <a class="btn" href="/api/products/template" download><Icon name="download" />下载导入模板</a>
            <RouterLink class="btn" :to="{ name: 'import-products' }"><Icon name="upload" />导入商品清单</RouterLink>
            <button class="btn primary" type="button" @click="openForm(null)"><Icon name="plus" />新增商品</button>
        </template>
    </PageHead>

    <MiniKpis :items="kpis" @pick="pickKpi" />

    <div class="toolbar">
        <label class="search-field" style="min-width: 220px"><Icon name="search" /><input v-model="filter.q" placeholder="搜索公司 SKU 或主 SKU"></label>
        <label class="search-field" style="min-width: 130px"><Icon name="search" /><input v-model="filter.spu" placeholder="SPU"></label>
        <select v-model="filter.type" class="select">
            <option value="">全部类型</option>
            <option v-for="t in PRODUCT_TYPES" :key="t" :value="t">{{ t }}</option>
        </select>
        <select v-model="filter.grade" class="select">
            <option value="">全部等级</option>
            <option v-for="g in PRODUCT_GRADES" :key="g" :value="g">{{ g }}</option>
        </select>
        <select v-model="filter.status" class="select">
            <option value="">全部状态</option>
            <option v-for="s in PRODUCT_STATUSES" :key="s" :value="s">{{ s }}</option>
        </select>
        <select v-model="filter.factory" class="select">
            <option value="">全部工厂</option>
            <option v-for="f in factories" :key="f" :value="f">{{ f }}</option>
        </select>
        <label class="check-chip"><input v-model="filter.only_main" type="checkbox">只看主 SKU</label>
        <label class="check-chip"><input v-model="filter.incomplete" type="checkbox">资料不全</label>
        <label class="check-chip"><input v-model="filter.no_launch" type="checkbox">缺上架日期</label>
        <span class="spacer" />
        <div class="segmented">
            <button type="button" :class="{ on: filter.view === 'group' }" @click="filter.view = 'group'">按主 SKU 分组</button>
            <button type="button" :class="{ on: filter.view === 'flat' }" @click="filter.view = 'flat'">平铺</button>
        </div>
    </div>

    <div class="card table-card">
        <div class="table-head">
            <div>
                <h3 class="card-title">SKU 总览</h3>
                <p class="card-sub">{{ tableSub }}</p>
            </div>
            <div class="page-actions" />
        </div>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th>公司 SKU</th><th>所属主 SKU</th><th>组装</th><th>款式</th><th class="num">尺寸(in)</th><th>等级</th><th>状态</th>
                        <th v-if="canPrice" class="num">最新采购价</th><th>最新工厂</th><th class="num">提前期/安全</th><th>最后修改</th><th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="loading && !rows.length" class="empty-row"><td :colspan="columns">正在加载…</td></tr>
                    <tr v-else-if="!rows.length" class="empty-row"><td :colspan="columns">没有符合条件的商品</td></tr>
                    <tr v-for="p in rows" v-else :key="p.id" :class="{ child: filter.view === 'group' && p.main_sku }">
                        <td>
                            <div class="product-cell">
                                <ProductTile :product="p" />
                                <div class="product-main">
                                    <div class="product-name"><span class="link" @click="detailId = p.id">{{ p.sku }}</span></div>
                                    <div class="product-sku">{{ [p.spu, p.type].filter(Boolean).join(' · ') }}</div>
                                </div>
                            </div>
                        </td>
                        <td><template v-if="p.main_sku">{{ p.main_sku }}</template><span v-else class="muted">—</span></td>
                        <td>
                            <span v-if="p.set_sku" class="tag">{{ p.set_sku }} 第 {{ p.set_index }}/{{ p.set_total }} 件</span>
                            <Pill v-else-if="p.is_set" type="info" no-dot>整套</Pill>
                        </td>
                        <td>{{ p.style }}</td>
                        <td class="num">{{ p.size_in }}</td>
                        <td>{{ p.grade }}</td>
                        <td class="nowrap">
                            <Pill :type="STATUS_PILL[p.status]">{{ p.status }}</Pill>
                            <template v-if="p.planned"> <span :title="`上架日期 ${p.launch_date}`"><Pill type="info" no-dot>计划上架</Pill></span></template>
                        </td>
                        <td v-if="canPrice" class="num">
                            <span v-if="p.purchase_price == null" class="muted">—</span>
                            <template v-else>{{ money(p.purchase_price) }} <span v-if="p.price_currency" class="muted">{{ p.price_currency }}</span><MissingMark v-else tip="采购价币种为空" /></template>
                        </td>
                        <td>{{ p.factory }}</td>
                        <td class="num">
                            <span v-if="p.lead_days == null && p.safety_days == null" class="muted">默认 {{ defaults.lead_days }}/{{ defaults.safety_days }}</span>
                            <template v-else>{{ p.lead_days ?? defaults.lead_days }}/{{ p.safety_days ?? defaults.safety_days }}</template>
                        </td>
                        <td><div class="table-sub" style="margin: 0">{{ p.updated_by }}<br>{{ p.updated_at }}</div></td>
                        <td>
                            <span class="row-actions">
                                <span class="link" @click="detailId = p.id">详情</span>
                                <span v-if="canManage" class="link" @click="openForm(p.id)">编辑</span>
                                <span v-else-if="canLaunch && !p.set_sku" class="link" @click="launchFor = p">改上架日期</span>
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <TablePager :total="total" :page="page" :size="PAGE_SIZE" @go="goPage" />
    </div>

    <ProductDrawer v-if="detailId" :id="detailId" :defaults="defaults" @close="detailId = null" @edit="openForm" @launch="launchFor = $event" @changed="load" />
    <ProductForm v-if="formOpen" :id="formId" :defaults="defaults" @close="formOpen = false" @saved="onSaved" />
    <LaunchDateModal v-if="launchFor" :product="launchFor" @close="launchFor = null" @saved="onLaunchSaved" />
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import PageHead from '@/components/ui/PageHead.vue';
import Icon from '@/components/ui/Icon.vue';
import Pill from '@/components/ui/Pill.vue';
import MiniKpis, { type KpiItem } from '@/components/ui/MiniKpis.vue';
import MissingMark from '@/components/ui/MissingMark.vue';
import TablePager from '@/components/ui/TablePager.vue';
import ProductTile from '@/components/ProductTile.vue';
import ProductDrawer from './ProductDrawer.vue';
import ProductForm from './ProductForm.vue';
import LaunchDateModal from './LaunchDateModal.vue';
import { PRODUCT_GRADES, PRODUCT_STATUSES, PRODUCT_TYPES, STATUS_PILL } from './options';
import http, { errorText } from '@/api/http';
import { toast } from '@/composables/toast';
import { useAuth } from '@/stores/auth';
import type { ProductListResponse, ProductRow } from '@/types';

/**
 * 商品清单（需求说明 v1.12 3.1，原型「商品清单」）：公司 SKU 档案。
 * - 统计卡片：商品总数、主 SKU、其他用名、组装分件、资料不全、缺上架日期（后两张可以点，和下面的勾选一样）；
 * - 筛选、按主 SKU 分组 / 平铺、分页（每页 50）都在后端做；
 * - 有 products.manage 的人能新增、编辑、导入、传图；只有 products.launch_date 的人只能改上架日期（D-上架日期）；
 * - 没有 products.purchase_price 的人看不到采购价这一列（接口也不返回）。
 */
const auth = useAuth();
const canManage = computed(() => auth.can('products.manage'));
const canLaunch = computed(() => auth.can('products.launch_date'));
const canPrice = computed(() => auth.can('products.purchase_price'));
const PAGE_SIZE = 50;

/** 当前页的商品、总条数、页码、统计、「最新工厂」选项、提前期和安全天数的默认值，以及是否正在加载。 */
const rows = ref<ProductRow[]>([]);
const total = ref(0);
const page = ref(1);
const stats = reactive({ total: 0, mains: 0, aliases: 0, parts: 0, incomplete: 0, no_launch: 0 });
const factories = ref<string[]>([]);
const defaults = reactive({ lead_days: 35, safety_days: 14 });
const loading = ref(true);

/** 筛选条件（3.1「筛选」「视图」）：视图默认按主 SKU 分组。 */
const filter = reactive({ q: '', spu: '', type: '', grade: '', status: '', factory: '', only_main: false, incomplete: false, no_launch: false, view: 'group' });

/** 打开的详情抽屉（商品 id）、新增 / 编辑抽屉（formId 为 null 是新增）、改上架日期弹窗。 */
const detailId = ref<number | null>(null);
const formOpen = ref(false);
const formId = ref<number | null>(null);
const launchFor = ref<ProductRow | null>(null);

/** 表格列数（没有采购价权限少一列），空行提示要跨满整行。 */
const columns = computed(() => (canPrice.value ? 12 : 11));

/** 表格卡片的说明（原型写法；没有采购价权限时补一句）。 */
const tableSub = computed(() => '其他用名、组装分件缩进在主 SKU 下面；资料不全 = 缺采购价币种、图片或包装规格；缺上架日期 = 在售但没填上架日期，动销与补货判断不了无动销'
    + (canPrice.value ? '' : '；当前身份没有「查看采购价」权限，采购价不显示，接口也不返回'));

/** 统计卡片（原型 kpis）：资料不全、缺上架日期两张可以点，点了等于勾选下面对应的筛选。 */
const kpis = computed<KpiItem[]>(() => [
    { key: 'total', label: '商品总数', value: stats.total, unit: '个 SKU' },
    { key: 'mains', label: '主 SKU', value: stats.mains, unit: '个' },
    { key: 'aliases', label: '其他用名', value: stats.aliases, unit: '个' },
    { key: 'parts', label: '组装分件', value: stats.parts, unit: '个' },
    { key: 'incomplete', label: '资料不全', value: stats.incomplete, unit: '个', cls: 'warn', clickable: true, on: filter.incomplete },
    { key: 'no_launch', label: '缺上架日期', value: stats.no_launch, unit: '个在售', cls: 'warn', clickable: true, on: filter.no_launch },
]);

/** 点统计卡片：切换「资料不全」或「缺上架日期」筛选。 */
function pickKpi(key: string) {
    if (key === 'incomplete') filter.incomplete = !filter.incomplete;
    if (key === 'no_launch') filter.no_launch = !filter.no_launch;
}

/** 采购价显示 2 位小数、千分位（需求说明 2.3）。 */
function money(v: string): string {
    return Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/** 按当前筛选和页码向后端取一页商品；同时更新统计、工厂选项和默认值。只认最后一次请求的结果，避免快速输入时旧结果覆盖新结果。 */
let seq = 0;
async function load() {
    const my = ++seq;
    loading.value = true;
    try {
        const params = { ...filter, only_main: filter.only_main ? 1 : 0, incomplete: filter.incomplete ? 1 : 0, no_launch: filter.no_launch ? 1 : 0, page: page.value, per_page: PAGE_SIZE };
        const { data } = await http.get<ProductListResponse>('/products', { params });
        if (my !== seq) return;
        rows.value = data.data;
        total.value = data.total;
        Object.assign(stats, data.stats);
        factories.value = data.options.factory;
        Object.assign(defaults, data.defaults);
    } catch (e) {
        if (my === seq) toast(errorText(e), 'error');
    } finally {
        if (my === seq) loading.value = false;
    }
}

/** 翻页。 */
function goPage(p: number) {
    page.value = p;
    load();
}

/** 打开新增（id 为 null）或编辑抽屉；从详情抽屉点「编辑」时先关掉详情。 */
function openForm(id: number | null) {
    detailId.value = null;
    formId.value = id;
    formOpen.value = true;
}

/** 新增或编辑保存后：提示、刷新列表，并打开这个商品的详情。 */
function onSaved(p: ProductRow, created: boolean) {
    formOpen.value = false;
    toast(created ? `已新增 ${p.sku}` : '已保存');
    load();
    detailId.value = p.id;
}

/** 改完上架日期：提示「旧值 → 新值」，刷新列表；详情抽屉开着的话也刷新。 */
function onLaunchSaved(p: ProductRow, before: string | null) {
    launchFor.value = null;
    toast(`已保存：上架日期 ${before ?? '空'} → ${p.launch_date ?? '空'}`);
    load();
    if (detailId.value === p.id) {
        detailId.value = null;
        requestAnimationFrame(() => { detailId.value = p.id; });
    }
}

// 搜索框输入停 300 毫秒再查；其他筛选一改马上查。改了筛选回到第 1 页。
let timer: ReturnType<typeof setTimeout> | undefined;
watch(() => [filter.q, filter.spu], () => {
    clearTimeout(timer);
    timer = setTimeout(() => { page.value = 1; load(); }, 300);
});
watch(() => [filter.type, filter.grade, filter.status, filter.factory, filter.only_main, filter.incomplete, filter.no_launch, filter.view], () => {
    page.value = 1;
    load();
});

/**
 * 从 SKU 详情抽屉点「商品资料」进来（?detail=SKU，需求说明 v1.14 3.14）：按 SKU 搜一下，找到完全相同的就打开它的商品详情，
 * 然后把地址栏里的 ?detail 去掉（刷新页面不再重复打开）。
 */
const route = useRoute();
const router = useRouter();
onMounted(async () => {
    await load();
    const sku = typeof route.query.detail === 'string' ? route.query.detail : '';
    if (!sku) return;
    router.replace({ query: {} });
    try {
        const { data } = await http.get<ProductListResponse>('/products', { params: { q: sku, view: 'flat', per_page: 20 } });
        const hit = data.data.find((r) => r.sku.toUpperCase() === sku.toUpperCase());
        if (hit) detailId.value = hit.id;
        else toast(`商品清单里找不到 ${sku}`, 'error');
    } catch (e) {
        toast(errorText(e), 'error');
    }
});
</script>
