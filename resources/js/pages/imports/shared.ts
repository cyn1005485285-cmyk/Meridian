/**
 * 导入中心几个页面共用的常量（需求说明 v1.13 2.4「状态标签」、3.2、3.5）：批次状态、行状态、导入类型、行类别的中文名和标签颜色。
 */

/** 批次状态 → [中文名, 标签颜色]。uploaded / previewing / committing 都显示「处理中」（含排队）。 */
export const BATCH_STATUS: Record<string, [string, string]> = {
    uploaded: ['处理中', 'info'],
    previewing: ['处理中', 'info'],
    committing: ['处理中', 'info'],
    previewed: ['待确认', 'warn'],
    committed: ['已完成', 'good'],
    failed: ['解析失败', 'bad'],
    revoked: ['已撤销', 'mute'],
};

/** 处理中（含排队）的批次状态：页面每 1.5 秒查一次进度。 */
export const PROCESSING = ['uploaded', 'previewing', 'committing'];

/** 行状态 → [中文名, 标签颜色]（新增=good、更新=info、无变化=mute、失败=bad、无权限=warn、冲突=bad）。 */
export const ROW_STATUS: Record<string, [string, string]> = {
    new: ['新增', 'good'],
    update: ['更新', 'info'],
    same: ['无变化', 'mute'],
    fail: ['失败', 'bad'],
    denied: ['无权限', 'warn'],
    conflict: ['冲突', 'bad'],
};

/** 导入类型 → [导入记录里的简称, 标签颜色]（原型「导入记录」）。 */
export const KIND_SHORT: Record<string, [string, string]> = {
    shipping: ['发货表', 'info'],
    inventory: ['库存表', 'good'],
    products: ['商品清单', 'mute'],
};

/** 发货行类别的中文名（3.2「行类别」）；没有类别是「正常」。 */
export const CATEGORY_NAMES: Record<string, string> = {
    reissue: '补发',
    exchange: '换货',
    sample: '送测测评',
    not_shipped: '非真实发货',
    no_sku: '公司 SKU 为空',
};

/** 文件大小显示成 KB / MB。 */
export function fileSize(bytes: number): string {
    return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)}MB` : `${Math.max(1, Math.round(bytes / 1024))}KB`;
}
