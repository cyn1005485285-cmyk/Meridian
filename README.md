# Meridian 运营系统

跨境电商销售运营与物流共用系统（Laravel 13 + Vue 3）。

## 本机开发
1. 准备 PHP 8.4、MySQL 8.4、Node 24、Composer。
2. 复制 `.env.example` 为 `.env`，填写数据库连接，然后运行：
   ```bash
   composer install
   npm ci
   php artisan key:generate
   php artisan migrate --seed
   php artisan meridian:create-admin admin
   ```
3. 启动：`php artisan serve`，另开一个终端运行 `npm run dev`；浏览器打开 http://127.0.0.1:8000 。
4. 大文件导入需要后台任务：`php artisan queue:work`。

## 检查
```bash
php artisan test
./vendor/bin/pint --test
./vendor/bin/phpstan analyse --memory-limit=1G
npm run build
```

## 当前范围
已上线页面：登录、首次登录改密码、整体框架（按权限显示菜单）、用户管理（角色、可见店铺、可见仓库、重置密码、启停）、角色管理、权限管理。

发货情况表、可用库存表的导入，以及订单、动销、补货的查询接口已经完成并通过测试，页面暂缓，等产品原型确认后再做。

更多说明见 [CLAUDE.md](CLAUDE.md)。
