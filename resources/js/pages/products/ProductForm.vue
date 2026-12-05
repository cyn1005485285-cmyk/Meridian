<template>
    <OverlayPanel wide :eyebrow="id ? 'EDIT PRODUCT' : 'NEW PRODUCT'" :title="id ? '编辑商品' : '新增商品'" :sub="id ? form.sku : '公司 SKU 建档后不能修改'" @close="emit('close')">
        <div v-if="id && !loaded" class="note-box">正在加载…</div>
        <template v-else>
            <div class="section-title" style="margin-top: 0">关系</div>
            <div class="form-grid">
                <div class="field">
                    <label for="pf-sku">公司 SKU<em>*</em></label>
                    <input id="pf-sku" v-model="form.sku" class="input" :disabled="!!id" placeholder="如 30010-AB-T">
                    <small>{{ id ? '建档后不能修改' : '按文本保存，保留前导零；写成 42005-BK-1OF2 会自动识别为组装分件' }}</small>
                </div>
                <div class="field">
                    <label for="pf-main">所属主 SKU</label>
                    <input id="pf-main" v-model="form.main_sku" class="input" :disabled="isPart" :placeholder="isPart ? '保存后由系统推出' : '为空表示自己是主 SKU'">
                    <small>{{ isPart ? '组装分件的所属主 SKU 由系统按整套 SKU 推出，不用填' : '必须是已建档的主 SKU，不能指向其他用名' }}</small>
                </div>
            </div>

            <div class="section-title">基础信息</div>
            <div class="form-grid">
                <div class="field"><label for="pf-spu">SPU</label><input id="pf-spu" v-model="form.spu" class="input"></div>
                <div class="field"><label for="pf-style">款式</label><input id="pf-style" v-model="form.style" class="input"></div>
                <div class="field"><label for="pf-size">尺寸(in)</label><input id="pf-size" v-model="form.size_in" class="input"></div>
                <div class="field"><label for="pf-grade">等级</label><SelectBox id="pf-grade" v-model="form.grade" :options="PRODUCT_GRADES" /></div>
                <div class="field"><label for="pf-status">状态<em>*</em></label><SelectBox id="pf-status" v-model="form.status" :options="PRODUCT_STATUSES" /></div>
                <div class="field">
                    <label for="pf-launch">上架日期</label>
                    <input id="pf-launch" v-model="form.launch_date" class="input" type="date">
                    <small>在售商品判断无动销用，不填就不判断</small>
                </div>
                <div class="field"><label for="pf-remark">备注</label><input id="pf-remark" v-model="form.remark" class="input"></div>
            </div>

            <div class="section-title">采购信息</div>
            <div class="form-grid">
                <template v-if="canPrice">
                    <div class="field"><label for="pf-price">最新采购价</label><input id="pf-price" v-model="form.purchase_price" class="input"></div>
                    <div class="field">
                        <label for="pf-cur">采购价币种</label><SelectBox id="pf-cur" v-model="form.price_currency" :options="CURRENCIES" />
                        <small>为空时采购价显示缺项</small>
                    </div>
                </template>
                <div v-else class="form-note full">没有「查看采购价」权限，不显示采购价和币种</div>
                <div class="field"><label for="pf-factory">最新工厂</label><input id="pf-factory" v-model="form.factory" class="input" placeholder="如 A29"></div>
            </div>

            <div class="section-title">分类属性</div>
            <div class="form-grid">
                <div class="field"><label for="pf-type">类型</label><SelectBox id="pf-type" v-model="form.type" :options="PRODUCT_TYPES" /></div>
                <div class="field"><label for="pf-light">是否有灯</label><SelectBox id="pf-light" v-model="form.has_light" :options="LIGHT_OPTIONS" /></div>
                <div class="field"><label for="pf-lt">光源类型</label><SelectBox id="pf-lt" v-model="form.light_type" :options="LIGHT_TYPES" /></div>
                <div class="field"><label for="pf-blade">扇叶材质</label><SelectBox id="pf-blade" v-model="form.blade_material" :options="BLADE_MATERIALS" /></div>
                <div class="field"><label for="pf-bn">扇叶数量</label><input id="pf-bn" v-model="form.blade_count" class="input"></div>
            </div>

            <div class="section-title">包装规格 <small>CBM 由系统按长×宽×高计算</small></div>
            <div class="form-grid">
                <div class="field"><label for="pf-l">外箱长(cm)</label><input id="pf-l" v-model="form.box_length_cm" class="input"></div>
                <div class="field"><label for="pf-w">外箱宽(cm)</label><input id="pf-w" v-model="form.box_width_cm" class="input"></div>
                <div class="field"><label for="pf-h">外箱高(cm)</label><input id="pf-h" v-model="form.box_height_cm" class="input"></div>
                <div class="field"><label for="pf-gw">毛重(kg)</label><input id="pf-gw" v-model="form.gross_weight_kg" class="input"></div>
                <div class="field"><label for="pf-nw">净重(kg)</label><input id="pf-nw" v-model="form.net_weight_kg" class="input"></div>
            </div>

            <div class="section-title">补货参数</div>
            <div class="form-grid">
                <div class="field"><label for="pf-lead">提前期(天)</label><input id="pf-lead" v-model="form.lead_days" class="input" :placeholder="`为空用默认 ${defaults.lead_days}`"></div>
                <div class="field"><label for="pf-safety">安全天数(天)</label><input id="pf-safety" v-model="form.safety_days" class="input" :placeholder="`为空用默认 ${defaults.safety_days}`"></div>
            </div>
            <div v-if="error" style="margin-top: 14px"><Notice type="bad">{{ error }}</Notice></div>
        </template>

        <template #foot>
            <button class="btn" type="button" @click="emit('close')">取消</button>
            <button class="btn primary" type="button" :disabled="saving || (!!id && !loaded)" @click="save"><Icon name="check" />保存</button>
        </template>
    </OverlayPanel>
</template>

<script setup lang="ts">
import { computed, defineComponent, h, onMounted, reactive, ref } from 'vue';
import OverlayPanel from '@/components/ui/OverlayPanel.vue';
import Notice from '@/components/ui/Notice.vue';
import Icon from '@/components/ui/Icon.vue';
import { BLADE_MATERIALS, CURRENCIES, LIGHT_OPTIONS, LIGHT_TYPES, PRODUCT_GRADES, PRODUCT_STATUSES, PRODUCT_TYPES } from './options';
import http, { errorText } from '@/api/http';
import { useAuth } from '@/stores/auth';
import type { ProductDetail } from '@/types';

/**
 * 新增 / 编辑商品抽屉（需求说明 v1.12 3.1「交互」，原型 editProduct）：按分组排版；保存时后端校验
 * 公司 SKU 唯一、所属主 SKU 存在且是主 SKU、组装分件的整套 SKU 已建档、数字格式等，出错显示在底部。
 * 编辑时字段留空就是清空（导入时留空保留原值，要清空就到这里改，3.4）。没有采购价权限的人不显示、也不提交采购价和币种。
 */
const props = defineProps<{ id: number | null; defaults: { lead_days: number; safety_days: number } }>();
const emit = defineEmits<{ close: []; saved: [p: ProductDetail, created: boolean] }>();
const auth = useAuth();
const canPrice = computed(() => auth.can('products.purchase_price'));

/** 表单字段（全部按文本编辑，后端统一校验和换算）；新商品状态默认「在售」。 */
const FIELDS = ['sku', 'main_sku', 'spu', 'style', 'type', 'size_in', 'grade', 'status', 'launch_date', 'purchase_price', 'price_currency', 'factory',
    'has_light', 'light_type', 'blade_material', 'blade_count', 'box_length_cm', 'box_width_cm', 'box_height_cm', 'gross_weight_kg', 'net_weight_kg',
    'lead_days', 'safety_days', 'remark'] as const;
type Field = typeof FIELDS[number];
const form = reactive(Object.fromEntries(FIELDS.map((f) => [f, f === 'status' ? '在售' : ''])) as Record<Field, string>);

/**
 * 公司 SKU 是不是组装分件写法（整套SKU-序号OF总件数）：分件的所属主 SKU 由系统按整套推出（需求说明 v1.12 3.1），
 * 这时「所属主 SKU」框只读、保存时不提交。
 */
const isPart = computed(() => /^(.+)-(\d+)OF(\d+)$/i.test(form.sku.trim()));

/** 编辑时商品资料是否已取到、保存出错的提示、是否正在保存。 */
const loaded = ref(false);
const error = ref('');
const saving = ref(false);

/** 下拉框（规划包 select，宽度占满）：第一项是空，表示不填。 */
const SelectBox = defineComponent({
    props: { modelValue: { type: String, default: '' }, options: { type: Array as () => string[], required: true }, id: { type: String, default: undefined } },
    emits: ['update:modelValue'],
    setup: (pr, { emit: em }) => () => h('select', {
        id: pr.id, class: 'select', style: 'width:100%', value: pr.modelValue,
        onChange: (e: Event) => em('update:modelValue', (e.target as HTMLSelectElement).value),
    }, [h('option', { value: '' }, ''), ...pr.options.map((o) => h('option', { value: o, selected: o === pr.modelValue }, o))]),
});

/** 编辑时取商品详情填进表单（空值显示为空）。 */
async function load() {
    if (!props.id) return;
    try {
        const { data } = await http.get<ProductDetail>(`/products/${props.id}`);
        const src = data as unknown as Record<string, unknown>;
        for (const f of FIELDS) form[f] = src[f] == null ? '' : String(src[f]);
        loaded.value = true;
    } catch (e) {
        error.value = errorText(e);
    }
}

/** 保存：新增用 POST，编辑用 PUT（不带公司 SKU）；没有采购价权限时不提交采购价和币种。 */
async function save() {
    saving.value = true;
    error.value = '';
    const body: Record<string, string> = {};
    for (const f of FIELDS) {
        if (props.id && f === 'sku') continue;
        if (isPart.value && f === 'main_sku') continue;
        if (!canPrice.value && (f === 'purchase_price' || f === 'price_currency')) continue;
        body[f] = form[f].trim();
    }
    try {
        const { data } = props.id
            ? await http.put<ProductDetail>(`/products/${props.id}`, body)
            : await http.post<ProductDetail>('/products', body);
        emit('saved', data, !props.id);
    } catch (e) {
        error.value = errorText(e);
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>
