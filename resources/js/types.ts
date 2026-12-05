/** 前后端共用的数据结构（和接口返回的字段一一对应）。 */

/** 当前登录用户（/api/auth/me、登录、改密码接口返回）。 */
export interface Profile {
    id: number;
    username: string;
    name: string;
    branch: string | null;
    must_change_password: boolean;
    roles: string[];
    permissions: string[];
    all_stores: boolean;
    all_warehouses: boolean;
    store_count: number;
    warehouse_count: number;
    /** 可见店铺代码、仓库名称；全部可见时为空 */
    stores: string[];
    warehouses: string[];
}

/** 用户管理列表里的一行（/api/admin/users）。locked_until 有值表示锁定中。 */
export interface UserRow {
    id: number;
    username: string;
    name: string;
    branch: string | null;
    is_active: boolean;
    must_change_password: boolean;
    all_stores: boolean;
    all_warehouses: boolean;
    roles: string[];
    store_ids: number[];
    stores: string[];
    warehouse_ids: number[];
    warehouses: string[];
    locked_until: string | null;
    last_login_at: string | null;
}

/** 用户表单里的店铺选项。 */
export interface StoreOption {
    id: number;
    code: string;
    name: string;
    platform: string | null;
    is_active: boolean;
}

/** 用户表单里的仓库选项；kind：overseas 海外仓、platform 平台仓。 */
export interface WarehouseOption {
    id: number;
    name: string;
    kind: 'overseas' | 'platform';
    is_active: boolean;
}

/** 角色与权限页的一个角色；builtin 是内置角色（不能改名、删除），is_admin 是系统管理员（固定拥有全部权限）。 */
export interface RoleRow {
    id: number;
    name: string;
    builtin: boolean;
    is_admin: boolean;
    users_count: number;
    permissions: string[];
}

/** 权限点分组（看板、订单、动销……），页面按组显示勾选框。 */
export interface PermissionGroup {
    name: string;
    items: { key: string; label: string }[];
}

/**
 * 商品清单列表里的一行（/api/products，需求说明 v1.12 3.1）。
 * 数字以字符串返回（去掉末尾的 0）；没有「查看采购价」权限时没有 purchase_price、price_currency 两个字段。
 */
export interface ProductRow {
    id: number;
    sku: string;
    main_sku: string | null;
    /** 组装分件：整套 SKU、第几件、共几件 */
    set_sku: string | null;
    set_index: number | null;
    set_total: number | null;
    /** 是不是组装产品的整套 SKU（有分件挂在下面） */
    is_set: boolean;
    spu: string | null;
    style: string | null;
    type: string | null;
    size_in: string | null;
    grade: string | null;
    status: string;
    launch_date: string | null;
    /** 计划上架：上架日期在今天之后 */
    planned: boolean;
    purchase_price?: string | null;
    price_currency?: string | null;
    factory: string | null;
    lead_days: number | null;
    safety_days: number | null;
    has_image: boolean;
    /** 图片版本号，图片换了地址跟着变，浏览器不会用旧的缓存 */
    image_version: string | null;
    updated_by: string | null;
    updated_at: string | null;
}

/** 商品详情（/api/products/{id}）：列表字段加上全部资料、换算值和关联 SKU。 */
export interface ProductDetail extends ProductRow {
    has_light: string | null;
    light_type: string | null;
    blade_material: string | null;
    blade_count: number | null;
    remark: string | null;
    box_length_cm: string | null;
    box_width_cm: string | null;
    box_height_cm: string | null;
    gross_weight_kg: string | null;
    net_weight_kg: string | null;
    /** 外箱长宽高换算成英寸 */
    box_in: [string, string, string] | null;
    cbm: string | null;
    gross_weight_lb: string | null;
    net_weight_lb: string | null;
    created_by: string | null;
    created_at: string | null;
    /** 关联 SKU：同一主 SKU 下的其他 SKU 或组装分件（新增、编辑接口不返回） */
    related?: { id: number; sku: string; relation: string; factory: string | null; status: string }[];
    /** 可售（授权仓）：本人授权仓库的可售数相加；没有库存记录为 null（3.7）。只在详情接口里有。 */
    stock_available?: number | null;
}

/** 商品清单列表接口的返回：当前页、总数、统计卡片个数、「最新工厂」下拉选项、提前期和安全天数的默认值。 */
export interface ProductListResponse {
    data: ProductRow[];
    total: number;
    page: number;
    per_page: number;
    stats: { total: number; mains: number; aliases: number; parts: number; incomplete: number; no_launch: number };
    options: { factory: string[] };
    defaults: { lead_days: number; safety_days: number };
}

/**
 * 导入批次（/api/imports）。status：uploaded / previewing / committing 处理中，previewed 待确认，committed 已完成，failed 解析失败。
 * summary 里是预览统计；商品清单还有 price_ignored（采购价列已忽略）、changed_on_commit（确认时数据有变化，已刷新预览）。
 */
/**
 * 导入批次（/api/imports，需求说明 v1.13 3.5）。status：uploaded / previewing / committing 是「处理中」（含排队），
 * previewed 是「待确认」，committed 是「已完成」，failed 是「解析失败」，discarded 是已放弃（列表不显示）。
 * can_* 是当前用户能做的操作；sheets、summary 只在详情里有。
 */
export interface ImportBatch {
    id: number;
    batch_no: string | null;
    kind: 'shipping' | 'inventory' | 'products';
    kind_name: string;
    status: string;
    original_name: string;
    sheets_selected: string[];
    file_size: number;
    progress: number;
    error: string | null;
    user: { id: number; name: string } | null;
    created_at: string | null;
    committed_at: string | null;
    rows: number | null;
    counts: Record<string, number> | null;
    problems: number;
    is_owner: boolean;
    can_confirm: boolean;
    can_discard: boolean;
    can_download_failures: boolean;
    can_download_file: boolean;
    sheets?: ImportSheet[] | null;
    summary?: Record<string, unknown> | null;
    problem_statuses?: string[];
}

/** 发货表工作簿里的一个工作表（3.2 第 2 步「选择业务页」）：数据行数、订单日期范围；skip 是跳过的原因。 */
export interface ImportSheet {
    name: string;
    visible: boolean;
    business: boolean;
    rows: number;
    from: string | null;
    to: string | null;
    skip: string | null;
}

/**
 * 导入批次里的一行结果（/api/imports/{id}/rows）。商品清单的 data.main 是所属主 SKU；
 * 发货表的 data 是预览要显示的原文（平台、订单日期、订单号、客户名称、公司 SKU、数量、仓库、行类别，有金额权限时还有成本、单价），
 * data.raw 是出问题的字段的原值。
 */
export interface ImportRowItem {
    id: number;
    sheet: string | null;
    row_no: number | null;
    status: string;
    store: string | null;
    field: string | null;
    message: string | null;
    ref: string | null;
    data: ShipPreviewData & StockPreviewData & { main?: string | null; raw?: string } | null;
}

/** 库存表预览一行（3.3「预览页面」表格列）：所属主 SKU、组装信息、有变化的仓库（原值 → 新值）、海外仓合计、全渠道合计。 */
export interface StockPreviewData {
    set?: [string, number, number] | null;
    changes?: { w: number; name: string; from: number; to: number }[];
    overseas?: number;
    all?: number;
}

/** 发货表预览一行的原文（3.2「预览页面」表格列）。 */
export interface ShipPreviewData {
    label?: string;
    date?: string | null;
    date_raw?: string | null;
    order?: string;
    cust?: string;
    sku?: string;
    qty?: string;
    wh?: string;
    cats?: string[];
    cost?: string;
    price?: string;
}

/** 仓库（库存页的列、筛选选项）。kind：overseas 海外仓、platform 平台仓。 */
export interface WarehouseInfo {
    id: number;
    name: string;
    kind: 'overseas' | 'platform';
}

/** 库存页一行（3.7）：公司 SKU、所属主 SKU、组装 [整套, 第几件, 共几件]、各仓可售数、合计、库存更新日期。 */
export interface StockRow {
    sku: string;
    main_sku: string | null;
    set: [string, number, number] | null;
    by_wh: Record<string, number>;
    overseas: number;
    total: number;
    updated_on: string;
}

/** 库存页接口返回：所选仓库、最近更新日期、各行、合计行。 */
export interface StockList {
    warehouses: WarehouseInfo[];
    latest: string | null;
    rows: StockRow[];
    totals: { skus: number; by_wh: Record<string, number>; overseas: number; platform: number; total: number };
}

/** 一条库存变更记录（D-变更记录）：库存日期、批次、导入人、有权限的仓库的「原值 → 新值」。 */
export interface StockChangeItem {
    id: number;
    sku: string;
    stock_date: string;
    is_new: boolean;
    batch_id: number | null;
    batch_no: string | null;
    user: string | null;
    changes: { name: string; from: number; to: number }[];
}

/** SKU 详情里库存两块的数据（3.14）：各仓可售（组装产品按整套）和库存变更记录。 */
export interface StockDetail {
    /** 显示的 SKU：点分件时是整套。 */
    sku: string;
    /** 点的是组装分件时：分件 SKU、第几件、共几件。 */
    part: { sku: string; index: number; total: number } | null;
    product: { main_sku: string | null; spu: string | null; grade: string | null; status: string; launch_date: string | null; planned: boolean; siblings: string[] };
    set_sku: string | null;
    warehouses: WarehouseInfo[];
    has_record: boolean | null;
    updated_on: string | null;
    by_wh: Record<string, number>;
    set: {
        missing: boolean;
        total: number | null;
        by_wh: Record<string, number>;
        packs: { total: number; state: 'ok' | 'partial' | 'no_record'; parts: { sku: string; index: number; has_record: boolean; by_wh: Record<string, number> }[] }[];
    } | null;
    changes: StockChangeItem[];
}
