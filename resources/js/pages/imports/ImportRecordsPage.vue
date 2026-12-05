<template>
    <PageHead eyebrow="IMPORT HISTORY" title="导入记录" :sub="[seeAll ? '可以看所有人的导入记录' : '只显示你自己上传的批次', '发货表、库存表都不做撤销']" />

    <div class="toolbar">
        <select v-model="filter.kind" class="select" @change="load(1)">
            <option value="">全部类型</option>
            <option v-for="(v, k) in KIND_SHORT" :key="k" :value="k">{{ v[0] }}</option>
        </select>
        <select v-if="seeAll" v-model="filter.user_id" class="select" @change="load(1)">
            <option value="">全部上传人</option>
            <option v-for="u in users" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
        </select>
        <input v-model="filter.from" class="input date" type="date" @change="load(1)">
        <span class="muted">~</span>
        <input v-model="filter.to" class="input date" type="date" @change="load(1)">
        <label class="check-chip"><input v-model="filter.problems" type="checkbox" @change="load(1)">只看有问题的批次</label>
    </div>

    <div class="card table-card">
        <div class="table-head">
            <div>
                <h3 class="card-title">导入批次</h3>
                <p class="card-sub">点一行查看问题行；库存传错重新上传覆盖，发货表传错重传覆盖，覆盖不了的行由管理员在「订单与出库明细」逐行删除</p>
            </div>
            <div class="page-actions" />
        </div>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th>批次号</th><th>类型</th><th>文件 / 导入页</th><th>上传人</th><th>上传时间</th><th>状态</th>
                        <th class="num">新增</th><th class="num">更新/有变化</th><th class="num">无变化</th><th class="num">失败</th><th class="num">无权限</th><th class="num">冲突</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!list.length" class="empty-row"><td colspan="12">{{ loading ? '正在加载…' : '没有导入记录' }}</td></tr>
                    <tr v-for="b in list" :key="b.id" class="clickable" @click="open(b)">
                        <td class="mono">{{ b.batch_no }}</td>
                        <td><Pill :type="KIND_SHORT[b.kind]?.[1]" no-dot>{{ KIND_SHORT[b.kind]?.[0] ?? b.kind_name }}</Pill></td>
                        <td>{{ b.original_name }}<div class="table-sub">{{ b.sheets_selected.join('、') }}</div></td>
                        <td>{{ b.user?.name }}</td>
                        <td class="nowrap">{{ b.created_at }}</td>
                        <td>
                            <Pill :type="BATCH_STATUS[b.status]?.[1] ?? 'mute'">{{ BATCH_STATUS[b.status]?.[0] ?? b.status }}</Pill>
                            <div v-if="PROCESSING.includes(b.status)" class="table-sub">{{ b.progress }}%</div>
                        </td>
                        <td class="num">{{ c(b, 'new') }}</td>
                        <td class="num">{{ c(b, 'update') }}</td>
                        <td class="num">{{ c(b, 'same') }}</td>
                        <td class="num"><span v-if="b.counts?.fail" class="hl">{{ c(b, 'fail') }}</span><template v-else>0</template></td>
                        <td class="num">{{ c(b, 'denied') }}</td>
                        <td class="num">{{ c(b, 'conflict') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <TablePager :total="total" :page="page" :size="SIZE" @go="load" />
    </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import PageHead from '@/components/ui/PageHead.vue';
import Pill from '@/components/ui/Pill.vue';
import TablePager from '@/components/ui/TablePager.vue';
import http, { errorText } from '@/api/http';
import { toast } from '@/composables/toast';
import { useAuth } from '@/stores/auth';
import { BATCH_STATUS, KIND_SHORT, PROCESSING } from './shared';
import type { ImportBatch } from '@/types';

/**
 * 导入记录（需求说明 v1.13 3.5，原型「导入记录」）：每次导入的批次号、类型、文件和导入页、上传人、时间、状态（处理中 / 待确认 / 已完成 / 解析失败）
 * 和各状态行数。默认只显示自己上传的批次，有 batches.view_all 才能看所有人的（并可按上传人筛选）。
 * 筛选：类型、上传人、上传日期范围、只看有问题的批次。点一行进批次详情。有处理中的批次时每 3 秒刷新一次进度。不做撤销（D-无撤销）。
 */
const SIZE = 20;
const auth = useAuth();
const router = useRouter();
/** 能不能看所有人的导入记录。 */
const seeAll = computed(() => auth.can('batches.view_all'));

/** 列表、总数、页码、是否正在加载、上传人选项、筛选条件。 */
const list = ref<ImportBatch[]>([]);
const total = ref(0);
const page = ref(1);
const loading = ref(false);
const users = ref<{ id: number; name: string }[]>([]);
const filter = reactive({ kind: '', user_id: '', from: '', to: '', problems: false });

/** 某个状态的行数（千分位，没有按 0）。 */
function c(b: ImportBatch, k: string) {
    return (b.counts?.[k] ?? 0).toLocaleString('en-US');
}

/** 取一页导入记录；列表里有处理中的批次时 3 秒后再取一次（看进度）。 */
let timer: ReturnType<typeof setTimeout> | undefined;
async function load(p: number) {
    clearTimeout(timer);
    loading.value = true;
    page.value = p;
    try {
        const params = { page: p, per_page: SIZE, kind: filter.kind || undefined, user_id: filter.user_id || undefined,
            from: filter.from || undefined, to: filter.to || undefined, problems: filter.problems ? 1 : undefined };
        const { data } = await http.get<{ data: ImportBatch[]; total: number; users: { id: number; name: string }[] }>('/imports', { params });
        list.value = data.data;
        total.value = data.total;
        users.value = data.users;
        if (data.data.some((b) => PROCESSING.includes(b.status))) timer = setTimeout(() => load(page.value), 3000);
    } catch (e) {
        toast(errorText(e), 'error');
    } finally {
        loading.value = false;
    }
}

/** 点一行打开批次详情。 */
function open(b: ImportBatch) {
    router.push({ name: 'import-batch', params: { id: b.id } });
}

onMounted(() => load(1));
onBeforeUnmount(() => clearTimeout(timer));
</script>
