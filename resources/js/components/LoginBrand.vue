<template>
    <div class="login-brand">
        <BrandMark />
        <div>
            <h2>发货、库存、补货<br>一处汇总</h2>
            <p>运营各自上传发货情况表，物流上传可用库存表，系统算出订单数、SKU 销量、动销和补货建议。</p>
            <div class="login-points">
                <div><Icon name="check-circle" />只认两份统一模板</div>
                <div><Icon name="shield" />订单按店铺授权，库存按仓库授权</div>
                <div><Icon name="users" />武汉、深圳两地共用</div>
            </div>
        </div>
        <div />
    </div>
</template>

<script setup lang="ts">
/** 登录页、改密码页左侧的品牌区：标志、一句话说明和三个要点（原型登录页）。 */
import BrandMark from './BrandMark.vue';
import Icon from './ui/Icon.vue';
</script>
