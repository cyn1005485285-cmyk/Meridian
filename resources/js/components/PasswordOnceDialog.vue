<template>
    <el-dialog :model-value="!!password" title="初始密码（只显示这一次）" width="420px" :close-on-click-modal="false"
        @update:model-value="(v: boolean) => !v && emit('close')">
        <p>请把下面的初始密码转交给 <b>{{ who }}</b>。对方第一次登录后必须修改密码。</p>
        <div class="pwd">
            <span class="mono">{{ password }}</span>
            <el-button size="small" icon="CopyDocument" @click="copy">复制</el-button>
        </div>
        <p class="muted small">关闭后无法再次查看；忘记了只能重新「重置密码」。</p>
        <template #footer>
            <el-button type="primary" @click="emit('close')">我已记下</el-button>
        </template>
    </el-dialog>
</template>

<script setup lang="ts">
import { ElMessage } from 'element-plus';

const props = defineProps<{ password: string; who: string }>();
const emit = defineEmits<{ close: [] }>();

async function copy() {
    try {
        await navigator.clipboard.writeText(props.password);
        ElMessage.success('已复制');
    } catch {
        ElMessage.warning('浏览器不允许自动复制，请手动选中复制');
    }
}
</script>

<style scoped>
.pwd { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px; background: #f5f7fa; border-radius: 6px; font-size: 20px; letter-spacing: 1px; }
.small { font-size: 12px; }
</style>
