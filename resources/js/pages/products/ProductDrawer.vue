<template>
    <OverlayPanel wide eyebrow="PRODUCT" :title="p?.sku ?? '商品详情'" :sub="p ? [p.spu, p.type, p.size_in ? `${p.size_in} in` : null].filter(Boolean).join(' · ') : '正在加载…'" @close="emit('close')">
        <template v-if="p">
            <div class="detail-hero">
                <ProductTile :product="p" size="lg" />
                <div class="detail-hero-main">
                    <h3>{{ p.sku }}</h3>
                    <p>{{ p.main_sku ? `所属主 SKU ${p.main_sku}` : '主 SKU' }}<template v-if="p.set_sku"> · 组装 {{ p.set_sku }} 第 {{ p.set_index }}/{{ p.set_total }} 件</template></p>
                </div>
                <Pill :type="STATUS_PILL[p.status]">{{ p.status }}</Pill>
                <template v-if="canManage">
                    <button class="btn sm" type="button" :disabled="uploading" @click="fileInput?.click()"><Icon name="upload" />{{ p.has_image ? '更换图片' : '上传图片' }}</button>
                    <input ref="fileInput" type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" style="display: none" @change="upload">
                </template>
            </div>
            <div class="detail-kpis">
                <div class="detail-kpi"><small>最新工厂</small><strong>{{ p.factory || '—' }}</strong></div>
                <div class="detail-kpi"><small>等级</small><strong>{{ p.grade || '—' }}</strong></div>
                <!-- 本人授权仓库的可售数相加；没有库存记录显示「—」（需求说明 v1.14 3.7，原型同此） -->
                <div class="detail-kpi"><small>可售（授权仓）</small><strong>{{ p.stock_available == null ? '—' : p.stock_available.toLocaleString('en-US') }}</strong></div>
                <div class="detail-kpi"><small>提前期 / 安全</small><strong>{{ p.lead_days ?? defaults.lead_days }} / {{ p.safety_days ?? defaults.safety_days }}</strong></div>
            </div>

            <div class="section-title">基础信息</div>
            <div class="kv">
                <div>SPU</div><div><Val :v="p.spu" /></div>
                <div>款式</div><div><Val :v="p.style" /></div>
                <div>尺寸(in)</div><div><Val :v="p.size_in" /></div>
                <div>等级</div><div><Val :v="p.grade" /></div>
                <div>状态</div><div>{{ p.status }}</div>
                <div>上架日期</div>
                <div>
                    <template v-if="p.launch_date">{{ p.launch_date }}<template v-if="p.planned"> <Pill type="info" no-dot>计划上架</Pill></template></template>
                    <span v-else-if="p.set_sku" class="muted">看整套 SKU</span>
                    <span v-else class="muted">未填（在售商品判断无动销要用）</span>
                </div>
                <div>备注</div><div><Val :v="p.remark" /></div>
                <div /><div />
            </div>

            <div class="section-title">采购信息</div>
            <div class="kv">
                <div>最新采购价</div>
                <div>
                    <span v-if="!canPrice" class="muted">无权限查看</span>
                    <span v-else-if="p.purchase_price == null" class="muted">—</span>
                    <template v-else>{{ money(p.purchase_price) }} <template v-if="p.price_currency">{{ p.price_currency }}</template><MissingMark v-else tip="采购价币种为空" /></template>
                </div>
                <div>最新工厂</div><div><Val :v="p.factory" /></div>
            </div>

            <div class="section-title">分类属性</div>
            <div class="kv">
                <div>类型</div><div><Val :v="p.type" /></div>
                <div>是否有灯</div><div><Val :v="p.has_light" /></div>
                <div>光源类型</div><div><Val :v="p.light_type" /></div>
                <div>扇叶材质</div><div><Val :v="p.blade_material" /></div>
                <div>扇叶数量</div><div><Val :v="p.blade_count" /></div>
                <div /><div />
            </div>

            <div class="section-title">包装规格 <small>只存厘米、千克；英寸、磅和 CBM 由系统计算</small></div>
            <div class="kv">
                <div>外箱长×宽×高</div>
                <div>
                    <template v-if="p.box_in">{{ p.box_length_cm }} × {{ p.box_width_cm }} × {{ p.box_height_cm }} cm<div class="table-sub">{{ p.box_in.join(' × ') }} in</div></template>
                    <span v-else-if="p.box_length_cm || p.box_width_cm || p.box_height_cm">{{ p.box_length_cm ?? '?' }} × {{ p.box_width_cm ?? '?' }} × {{ p.box_height_cm ?? '?' }} cm</span>
                    <span v-else class="muted">—</span>
                </div>
                <div>CBM</div><div><Val :v="p.cbm" /></div>
                <div>毛重</div><div><template v-if="p.gross_weight_kg">{{ p.gross_weight_kg }} kg <span class="muted">· {{ p.gross_weight_lb }} lb</span></template><span v-else class="muted">—</span></div>
                <div>净重</div><div><template v-if="p.net_weight_kg">{{ p.net_weight_kg }} kg <span class="muted">· {{ p.net_weight_lb }} lb</span></template><span v-else class="muted">—</span></div>
            </div>

            <div class="section-title">关联 SKU <small>同一主 SKU 下的其他 SKU 或组装分件</small></div>
            <div v-if="p.related?.length" class="table-wrap" style="border: 1px solid #eef3f0; border-radius: 10px">
                <table class="data">
                    <thead><tr><th>SKU</th><th>关系</th><th>最新工厂</th><th>状态</th></tr></thead>
                    <tbody>
                        <tr v-for="r in p.related" :key="r.id">
                            <td><span class="link" @click="load(r.id)">{{ r.sku }}</span></td>
                            <td>{{ r.relation }}</td><td>{{ r.factory }}</td><td>{{ r.status }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-else class="note-box">没有关联 SKU</div>
            <!-- 底部写明创建人和最后修改人（原型 showProduct，知识库 03 #62） -->
            <p class="table-sub" style="margin-top: 14px">创建：{{ p.created_by ?? '—' }} {{ p.created_at ?? '' }} · 最后修改：{{ p.updated_by ?? '—' }} {{ p.updated_at ?? '' }}</p>
        </template>

        <template #foot>
            <button class="btn" type="button" @click="emit('close')">关闭</button>
            <button v-if="p && canManage" class="btn primary" type="button" @click="emit('edit', p.id)"><Icon name="edit" />编辑</button>
            <button v-else-if="p && canLaunch && !p.set_sku" class="btn primary" type="button" @click="emit('launch', p)"><Icon name="edit" />改上架日期</button>
        </template>
    </OverlayPanel>
</template>

<script setup lang="ts">
import { computed, defineComponent, h, onMounted, ref, type PropType } from 'vue';
import OverlayPanel from '@/components/ui/OverlayPanel.vue';
import Icon from '@/components/ui/Icon.vue';
import Pill from '@/components/ui/Pill.vue';
import MissingMark from '@/components/ui/MissingMark.vue';
import ProductTile from '@/components/ProductTile.vue';
import { STATUS_PILL } from './options';
import http, { errorText } from '@/api/http';
import { toast } from '@/composables/toast';
import { useAuth } from '@/stores/auth';
import type { ProductDetail } from '@/types';

/**
 * 商品详情抽屉（需求说明 v1.12 3.1「交互」，原型 showProduct）：分组显示全部字段；
 * 「关联 SKU」列出同一主 SKU 下的其他 SKU 或分件，点了切换到那个 SKU；有 products.manage 的人可以上传或更换图片。
 */
const props = defineProps<{ id: number; defaults: { lead_days: number; safety_days: number } }>();
const emit = defineEmits<{ close: []; edit: [id: number]; launch: [p: ProductDetail]; changed: [] }>();
const auth = useAuth();
const canManage = computed(() => auth.can('products.manage'));
const canLaunch = computed(() => auth.can('products.launch_date'));
const canPrice = computed(() => auth.can('products.purchase_price'));

/** 当前显示的商品、是否正在上传图片、隐藏的文件选择框。 */
const p = ref<ProductDetail | null>(null);
const uploading = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);

/** 一个值：有值显示值，空显示灰色「—」。 */
const Val = defineComponent({
    props: { v: { type: [String, Number] as PropType<string | number | null>, default: null } },
    setup: (pr) => () => (pr.v === null || pr.v === '' ? h('span', { class: 'muted' }, '—') : String(pr.v)),
});

/** 采购价显示 2 位小数、千分位。 */
function money(v: string): string {
    return Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/** 取某个商品的详情（打开时取当前 id；点关联 SKU 时换成那个 SKU）。 */
async function load(id: number) {
    try {
        const { data } = await http.get<ProductDetail>(`/products/${id}`);
        p.value = data;
    } catch (e) {
        toast(errorText(e), 'error');
    }
}

/** 选好图片后上传：jpg / png / webp，不超过 5MB（后端也会检查），成功后刷新详情和列表。 */
async function upload() {
    const file = fileInput.value?.files?.[0];
    if (!file || !p.value) return;
    if (file.size > 5 * 1024 * 1024) {
        toast('图片不能超过 5MB', 'error');
        fileInput.value!.value = '';
        return;
    }
    uploading.value = true;
    try {
        const body = new FormData();
        body.append('image', file);
        const { data } = await http.post<ProductDetail>(`/products/${p.value.id}/image`, body);
        p.value = { ...data, related: p.value.related };
        toast(data.has_image ? '图片已保存' : '已保存');
        emit('changed');
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        uploading.value = false;
        if (fileInput.value) fileInput.value.value = '';
    }
}

onMounted(() => load(props.id));
</script>
