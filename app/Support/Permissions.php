<?php

namespace App\Support;

/**
 * 权限点清单与内置角色的初始权限。
 * 新增功能时在这里加权限点，然后运行 `php artisan db:seed --class=PermissionSeeder` 同步到数据库；
 * 角色拥有哪些权限以后由管理员在「系统 → 角色」里调整，这里只是初始值。
 */
final class Permissions
{
    /**
     * 权限点 => [分组, 说明]。和需求说明当前确认版本（v1.6）2.1 一致，顺序即页面上的显示顺序。
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const ALL = [
        'dashboard.view' => ['看板', '查看看板'],

        'orders.view' => ['订单', '查询订单与出库明细'],
        'orders.customer' => ['订单', '查看客户资料（地址、城市、州、邮编、电话）'],
        'orders.amount' => ['订单', '查看订单金额和成本'],
        'orders.fill_amount' => ['订单', '补录单价和成本'],
        'orders.export' => ['订单', '导出订单数据'],
        'orders.delete' => ['订单', '删除订单行'],

        'sales.view' => ['动销', '查看订单数、SKU 销量、动销与补货'],
        'sales.export' => ['动销', '导出销量统计'],

        'inventory.view' => ['库存', '查看库存'],

        'products.view' => ['商品', '查看商品清单'],
        'products.manage' => ['商品', '新建、编辑、导入商品，上传图片'],
        'products.purchase_price' => ['商品', '查看采购价'],
        'products.launch_date' => ['商品', '修改上架日期（只能改这一个字段）'],

        'import.shipping' => ['导入', '导入发货表（限授权店铺）'],
        'import.inventory' => ['导入', '导入库存表（限授权仓库）'],
        'batches.view_all' => ['导入', '查看所有人的导入记录'],

        'admin.users' => ['系统', '用户与数据授权'],
        'admin.master' => ['系统', '店铺、平台标签、仓库、非真实发货关键词维护'],
        'admin.fx' => ['系统', '维护汇率'],
        'admin.settings' => ['系统', '系统参数（提前期、安全天数等）'],
        'audit.view' => ['系统', '查看操作日志'],
    ];

    /**
     * 系统管理员通过 Gate::before 拥有全部权限点。
     * 「角色与权限」不是权限点：只有系统管理员能查看和修改（用户 2026-12-03 确认），接口用 admin 中间件按角色判断。
     */
    public const ROLE_ADMIN = '系统管理员';

    /** @var array<string, array<int, string>> 内置角色 => 初始权限（需求说明 v1.6 2.1）；系统管理员拥有全部权限 */
    public const ROLES = [
        self::ROLE_ADMIN => ['*'],
        '销售运营' => [
            'dashboard.view', 'orders.view', 'orders.customer', 'sales.view', 'sales.export', 'inventory.view', 'products.view',
            'products.launch_date', 'import.shipping',
        ],
        '物流' => [
            'orders.view', 'orders.customer', 'sales.view', 'sales.export', 'inventory.view', 'products.view', 'products.manage',
            'products.launch_date', 'import.inventory',
        ],
        '财务' => [
            'orders.view', 'orders.customer', 'orders.amount', 'orders.fill_amount', 'orders.export', 'products.view',
            'products.purchase_price', 'admin.fx',
        ],
        '只读' => [
            'dashboard.view', 'orders.view', 'sales.view', 'inventory.view', 'products.view',
        ],
    ];

    /**
     * 全部权限点的键，按页面显示顺序。
     *
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /**
     * 内置角色的初始权限；系统管理员（写作 *）展开成全部权限点；不是内置角色时返回空数组。
     *
     * @return array<int, string>
     */
    public static function forRole(string $role): array
    {
        $perms = self::ROLES[$role] ?? [];

        return $perms === ['*'] ? self::keys() : $perms;
    }
}
