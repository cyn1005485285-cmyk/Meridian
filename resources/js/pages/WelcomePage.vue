<template>
    <PageHead eyebrow="WELCOME" title="欢迎" :sub="[`${user?.name}，你好`, '登录成功']" />
    <div class="card">
        <div class="card-body">
            <Notice type="warn">你还没有可用的功能，请联系管理员分配角色。分配后重新登录即可看到对应菜单。</Notice>
            <div class="kv">
                <div>姓名</div><div>{{ user?.name }}</div>
                <div>账号</div><div>{{ user?.username }}</div>
                <div>分公司</div><div>{{ user?.branch || '—' }}</div>
                <div>角色</div><div><template v-if="user?.roles.length">{{ user.roles.join('、') }}</template><span v-else class="muted">还没有角色</span></div>
                <div>可见店铺</div><div><ScopeText :all="!!user?.all_stores" :list="user?.stores ?? []" label="店铺" /></div>
                <div>可见仓库</div><div><ScopeText :all="!!user?.all_warehouses" :list="user?.warehouses ?? []" label="仓库" /></div>
            </div>
            <p class="table-sub" style="margin-top: 12px">右上角头像菜单里可以修改密码、退出登录。这个页面不在菜单里。</p>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, defineComponent, h } from 'vue';
import PageHead from '@/components/ui/PageHead.vue';
import Notice from '@/components/ui/Notice.vue';
import { useAuth } from '@/stores/auth';

/** 欢迎页（需求说明 v1.1 3.11，D-欢迎页）：登录后一个能进的页面都没有时进这里，不在菜单里 */
const auth = useAuth();
/** 当前登录用户。 */
const user = computed(() => auth.user);

/** 可见店铺、仓库的显示：全部、逐个列出，或「无」。 */
const ScopeText = defineComponent({
    props: { all: { type: Boolean, required: true }, list: { type: Array as () => string[], required: true }, label: { type: String, required: true } },
    setup(p) {
        return () => (p.all ? `全部${p.label}` : p.list.length ? p.list.join('、') : h('span', { class: 'muted' }, '无'));
    },
});
</script>
