# Meridian 运营系统 · 开发说明

跨境电商销售运营与物流的共用系统（武汉、深圳两地通过浏览器使用）。所有文档、提交说明、沟通一律用中文。

## 技术栈
- 后端：Laravel 13（PHP 8.3+，开发用 8.4）、MySQL 8.0+（正式用 8.4 LTS）。队列、缓存、会话都用数据库，一期不依赖 Redis。
- 前端：Vue 3 + TypeScript + Vite + Pinia，源码在 `resources/js/`，构建产物在 `public/build/`（不进 Git，发布包里带）。
- 界面：按需求说明「已确认 v1」2.4，沿用规划包样式。`resources/css/meridian-base.css`（规划包原样）和 `meridian-proto.css`（v1 原型补充部件）都不改；页面用这两份里的 class 写，通用部件在 `resources/js/components/ui/`（抽屉弹窗、确认、提示、页头等），图标在 `resources/svg/icons.svg`。不用 Element Plus。原型里没有的部件先请产品在原型里补、经用户确认，开发不自行设计。
- 登录：同域 Session + CSRF（`web` 守卫），没有用 Sanctum。权限：spatie/laravel-permission。

## 常用命令
```bash
composer install && npm ci
php artisan migrate --seed            # 建表 + 权限/角色/店铺/仓库等初始数据（可重复运行）
php artisan meridian:create-admin admin --save-to=<文件>   # 创建管理员，初始密码写入文件
php artisan serve                      # 后端
npm run dev                            # 前端热更新；npm run build 构建
php artisan test                       # PHPUnit（MySQL 库 meridian_test）
./vendor/bin/pint && ./vendor/bin/phpstan analyse --memory-limit=1G
```

## 代码结构
- `app/Support/Permissions.php`：权限点清单和内置角色的初始权限（需求说明 v1 2.1）。新增功能时先在这里加权限点，再运行 `php artisan db:seed --class=PermissionSeeder`。
  - 系统管理员通过 `Gate::before` 拥有全部权限；「角色与权限」不是权限点，接口用 `admin` 中间件按是否持有「系统管理员」角色判断。
  - seed 会删除清单里已经去掉的权限点。内置角色的初始权限只在角色第一次创建时写入；已在用的库要调整内置角色的默认勾选，另写迁移（参考 `2026_12_03_200000_apply_v1_permission_defaults.php`，只加不减）。
- `app/Services/DataScope.php`：数据范围（订单按店铺、库存按仓库授权）。所有订单、动销、库存查询都必须经过它。
- `app/Services/Import/`：发货情况表、可用库存表、商品清单的导入（上传 → 预览「待确认」→ 确认入库）。确认入库时按当时的库重新校验，和预览不同就不入库、刷新预览（v1.10）。发货表、库存表一模一样的文件已入库或还没入库时拦截（K-同文件）；不做撤销（D-无撤销）。批次号 `B + 上传日期 + 当天序号`。后台处理的进度放在文件缓存（`ImportProgress`），不写批次表：入库在一个事务里，事务里改的行别的连接看不到。
- `app/Services/Product/`：商品字段和关系的校验规则（`ProductRules`，页面编辑和导入共用）、导入模板生成（`ProductTemplate`，xlsx 不进 Git，由程序生成）。
- `app/Services/Shipping/OrderRules.php`：计单规则和出库行唯一键；`LineClassifier.php`：行类别（补发、换货、送测测评、非真实发货、公司 SKU 为空，一行可以有多个，记在 `ship_lines.categories`；都没有的是正常行，`line_type = normal`，只有正常行计入统计）。
- `app/Services/Analytics/SalesAnalytics.php`：订单数、SKU 销量、动销与补货公式。
- `app/Services/Stock/`：库存按 SKU 覆盖（D-库存覆盖）：当前库存 `stock_levels`、库存更新日期 `stock_items`、变更记录 `stock_changes`；写入走库存来源接口 `StockProvider`（一期只有手动上传，以后对接三方海外仓），库存页和 SKU 详情的查询在 `StockView`。
- 接口路由：`routes/api.php`（挂在 web 中间件组下，前缀 `/api`）；前端路由：`resources/js/router.ts`（菜单按权限生成）。

## 必须遵守
- 业务口径（计单、哪些行计入统计、覆盖规则等）以已批准的规划和 `/Users/admin/Meridian/团队协作约定.md` 为准。**表结构、字段口径、业务逻辑有不清楚的地方必须问用户，禁止自行假设。**
- 真实表格含客户姓名、地址、电话，**不得提交到 Git**。测试数据在测试里现场生成（`tests/Support/XlsxFixture.php`），只用虚构内容。
- `.env`、密钥文件不得提交；生成的密码不要写进代码、文档或聊天。
- **代码必须写中文注释**（用户 2026-12-04：「所有的代码开发记得加注释 方便传阅、后续维护」「注释需要中文」），和代码在同一次提交里写好：
  - 每个类、每个文件开头说明用途，以及对应的需求说明章节或口径编号（如「需求说明 v1.9 3.8」「D-积压」「知识库 03 #47」）；
  - 每个方法都写注释（含控制器动作、模型的 casts 和关联、迁移的 up/down），说明做什么、涉及的业务规则或权限；
  - 不直观的逻辑在行内说明「为什么这样做」；
  - Vue 页面和组件在 `<script setup>` 里写一段说明（是哪个页面或部件、对应需求说明哪一节）；只有模板的组件在文件开头写 HTML 注释；页面里的状态和函数也要注释；
  - 注释用中文，标识符、权限点、命令、编号照原样写；注释里不写客户资料、员工名单和密码。
  - Laravel 自带的 config/*.php 等框架文件保留原来的英文说明，不翻译；项目自己的代码和配置一律中文。
- 提交前本机跑通：`php artisan test`、`pint --test`、`phpstan`、`npm run build`。
