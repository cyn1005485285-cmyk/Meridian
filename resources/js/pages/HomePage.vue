<template>
    <div class="page">
        <el-alert v-if="denied" type="warning" show-icon :closable="false" class="mb"
            :title="`没有「${denied}」的权限，如需使用请联系系统管理员`" />
        <el-card shadow="never">
            <h2 class="hello">您好，{{ auth.user?.name }}</h2>
            <el-descriptions :column="2" border class="mb">
                <el-descriptions-item label="账号">{{ auth.user?.username }}</el-descriptions-item>
                <el-descriptions-item label="分公司">{{ auth.user?.branch || '—' }}</el-descriptions-item>
                <el-descriptions-item label="角色">
                    <el-tag v-for="r in auth.user?.roles" :key="r" class="tag">{{ r }}</el-tag>
                    <span v-if="!auth.user?.roles.length" class="muted">未分配角色</span>
                </el-descriptions-item>
                <el-descriptions-item label="功能权限">{{ auth.user?.permissions.length }} 项</el-descriptions-item>
                <el-descriptions-item label="可见店铺">{{ auth.user?.all_stores ? '全部店铺' : `${auth.user?.store_count} 个店铺` }}</el-descriptions-item>
                <el-descriptions-item label="可见仓库">{{ auth.user?.all_warehouses ? '全部仓库' : `${auth.user?.warehouse_count} 个仓库` }}</el-descriptions-item>
            </el-descriptions>
            <p class="muted">左侧菜单只显示您有权限的功能。订单、动销、库存、导入等功能正在建设中，上线后会出现在菜单里。</p>
        </el-card>
    </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useAuth } from '@/stores/auth';

const auth = useAuth();
const route = useRoute();
const denied = computed(() => (typeof route.query.denied === 'string' ? route.query.denied : ''));
</script>

<style scoped>
.hello { margin: 0 0 16px; font-size: 18px; }
.mb { margin-bottom: 16px; }
.tag { margin-right: 6px; }
</style>
