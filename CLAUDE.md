# Meridian 运营系统 · 开发说明

跨境电商销售运营与物流的共用系统（武汉、深圳两地通过浏览器使用）。所有文档、提交说明、沟通一律用中文。

## 技术栈
- 后端：Laravel 13（PHP 8.3+，开发用 8.4）、MySQL 8.0+（正式用 8.4 LTS）。队列、缓存、会话都用数据库，一期不依赖 Redis。
- 前端：Vue 3 + TypeScript + Vite + Element Plus + Pinia，源码在 `resources/js/`，构建产物在 `public/build/`（不进 Git，发布包里带）。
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
- `app/Support/Permissions.php`：权限点清单和内置角色的初始权限。新增功能时先在这里加权限点，再运行 `php artisan db:seed --class=PermissionSeeder`。系统管理员通过 `Gate::before` 拥有全部权限。
- `app/Services/DataScope.php`：数据范围（订单按店铺、库存按仓库授权）。所有订单、动销、库存查询都必须经过它。
- `app/Services/Import/`：发货情况表、可用库存表、商品清单的导入（上传 → 预览 → 确认入库 → 可撤销）。
- `app/Services/Shipping/OrderRules.php`：计单规则和出库行唯一键；`LineClassifier.php`：行类别（正常/补发/送测/非真实发货/无公司SKU）。
- `app/Services/Analytics/SalesAnalytics.php`：订单数、SKU 销量、动销与补货公式。
- `app/Services/Stock/`：库存来源接口（以后对接三方海外仓），一期只有手动上传。
- 接口路由：`routes/api.php`（挂在 web 中间件组下，前缀 `/api`）；前端路由：`resources/js/router.ts`（菜单按权限生成）。

## 必须遵守
- 业务口径（计单、哪些行计入统计、覆盖规则等）以已批准的规划和 `/Users/admin/Meridian/团队协作约定.md` 为准。**表结构、字段口径、业务逻辑有不清楚的地方必须问用户，禁止自行假设。**
- 真实表格含客户姓名、地址、电话，**不得提交到 Git**。测试数据在测试里现场生成（`tests/Support/XlsxFixture.php`），只用虚构内容。
- `.env`、密钥文件不得提交；生成的密码不要写进代码、文档或聊天。
- 提交前本机跑通：`php artisan test`、`pint --test`、`phpstan`、`npm run build`。
