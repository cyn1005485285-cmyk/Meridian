<template>
    <OverlayPanel mode="modal" eyebrow="INITIAL PASSWORD" :title="title" :sub="who" @close="emit('close')">
        <Notice type="warn">这个密码<b>只显示这一次</b>，关闭后无法再查看。请转交本人；本人登录后必须先修改密码。</Notice>
        <div class="pwd-once">{{ password }}</div>
        <template #foot>
            <button class="btn" type="button" @click="copy"><Icon name="copy" />复制密码</button>
            <button class="btn primary" type="button" @click="emit('close')">我已转交，关闭</button>
        </template>
    </OverlayPanel>
</template>

<script setup lang="ts">
import OverlayPanel from './ui/OverlayPanel.vue';
import Notice from './ui/Notice.vue';
import Icon from './ui/Icon.vue';
import { toast } from '@/composables/toast';

/** 新建用户、重置密码后显示一次初始密码 */
const props = defineProps<{ password: string; who: string; title: string }>();
const emit = defineEmits<{ close: [] }>();

/** 复制密码：优先用浏览器剪贴板接口；用 http://IP 访问时没有这个接口，退回到选中文字复制，再不行就提示手动复制。 */
async function copy() {
    try {
        await navigator.clipboard.writeText(props.password);
        toast('已复制');
        return;
    } catch {
        // 用 http://IP 访问时浏览器不提供剪贴板接口，退回到选中文字复制
    }
    const area = document.createElement('textarea');
    area.value = props.password;
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    const ok = document.execCommand('copy');
    area.remove();
    toast(ok ? '已复制' : '浏览器不允许自动复制，请手动选中密码复制', ok ? '' : 'warn');
}
</script>
