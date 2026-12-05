/**
 * 侧栏菜单（需求说明「已确认 v1」3.11）。分组固定为：经营、库存、导入、商品、主数据、系统。
 * 还没做的页面先不进菜单；一个分组下没有任何有权限的页面时，整组不显示。
 * name 是路由名；perm 有其中任一权限即可；adminOnly 只看是否系统管理员。
 */
export interface MenuItem {
    name: string;
    title: string;
    icon: string;
    perm?: string | string[];
    adminOnly?: boolean;
}

export interface MenuGroup {
    label: string;
    items: MenuItem[];
}

export const MENU: MenuGroup[] = [
    { label: '经营', items: [] }, // 看板、订单数与 SKU 销量、订单与出库明细、待补录单价和成本
    { label: '库存', items: [{ name: 'stock', title: '库存', icon: 'warehouse', perm: 'inventory.view' }] }, // 动销与补货在第一批 ④ 加
    {
        label: '导入',
        items: [
            { name: 'import-shipping', title: '导入发货表', icon: 'upload', perm: 'import.shipping' },
            { name: 'import-inventory', title: '导入库存表', icon: 'upload', perm: 'import.inventory' },
            { name: 'import-products', title: '导入商品清单', icon: 'upload', perm: 'products.manage' },
            { name: 'import-records', title: '导入记录', icon: 'file', perm: ['import.shipping', 'import.inventory', 'products.manage', 'batches.view_all'] },
        ],
    },
    { label: '商品', items: [{ name: 'products', title: '商品清单', icon: 'box', perm: 'products.view' }] },
    { label: '主数据', items: [] }, // 店铺与平台标签、仓库与表头写法、非真实发货关键词、汇率
    {
        label: '系统',
        items: [
            { name: 'users', title: '用户管理', icon: 'users', perm: 'admin.users' },
            { name: 'roles', title: '角色与权限', icon: 'shield', adminOnly: true },
        ],
    },
];
