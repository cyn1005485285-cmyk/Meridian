<template>
    <span class="product-tile" :class="size" :style="product?.has_image ? undefined : NO_IMAGE" :title="product?.has_image ? '商品图片' : '没有图片'">
        <img v-if="src" :src="src" alt="" style="width: 100%; height: 100%; object-fit: cover; display: block" loading="lazy">
        <Icon v-else name="box" />
    </span>
</template>

<script setup lang="ts">
import { computed } from 'vue';
import Icon from '@/components/ui/Icon.vue';

/**
 * 商品图片小方块（规划包 product-tile）：有图片显示缩略图，没有图片显示灰色底的盒子图标（和原型一致）。
 * 列表用 sm（缩略图），详情抽屉用 lg（原图）。
 */
const props = withDefaults(defineProps<{
    product: { id: number; has_image: boolean; image_version: string | null } | null;
    size?: 'sm' | 'lg';
}>(), { size: 'sm' });

/** 没有图片时的灰色底（原型 tile() 的写法）。 */
const NO_IMAGE = '--tone-a:#f3f6f4;--tone-b:#e4eae7';

/** 图片地址：带版本号，换图后不会用到浏览器缓存的旧图。 */
const src = computed(() => {
    const p = props.product;
    if (!p?.has_image) return null;
    return `/api/products/${p.id}/image?${props.size === 'sm' ? 'size=thumb&' : ''}v=${p.image_version ?? ''}`;
});
</script>
