/**
 * 商品字段的下拉选项（需求说明 v1.10 3.1「字段」），和后端 App\Models\Product 的常量一致。
 * 页面筛选、新增和编辑表单共用。
 */
export const PRODUCT_STATUSES = ['在售', '不再合作', '淘汰'];
export const PRODUCT_TYPES = ['吊扇', '笼子扇', '吸顶直叶扇', '灯', '抽油烟机', '镜子', '换气扇', '隐形扇'];
export const PRODUCT_GRADES = ['A', 'B', 'C', 'D', 'E', 'F', 'N', '未上架'];
export const CURRENCIES = ['CNY', 'USD'];
export const LIGHT_OPTIONS = ['有灯', '无灯'];
export const LIGHT_TYPES = ['LED', '传统光源', '无'];
export const BLADE_MATERIALS = ['ABS', '夹板', '铝叶', 'MDF', '实木', '无'];

/** 商品状态标签的颜色：在售=good、不再合作=warn、淘汰=mute（需求说明 2.4「状态标签」）。 */
export const STATUS_PILL: Record<string, string> = { 在售: 'good', 不再合作: 'warn', 淘汰: 'mute' };
