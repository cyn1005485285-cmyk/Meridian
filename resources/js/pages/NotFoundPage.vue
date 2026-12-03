<template>
    <el-result icon="warning" title="页面不存在" sub-title="地址可能输错了，或这个功能还没有上线">
        <template #extra>
            <el-button type="primary" @click="$router.replace('/')">回到首页</el-button>
        </template>
    </el-result>
</template>
