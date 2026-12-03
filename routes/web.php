<?php

use Illuminate\Support\Facades\Route;

// 接口：与页面同域，走 web 中间件组（Session + CSRF）
Route::prefix('api')->group(base_path('routes/api.php'));

// 单页应用：除 /api 外的路径都返回前端页面，由前端路由处理
Route::view('/{any?}', 'app')->where('any', '^(?!api/|up$|build/).*$')->name('spa');
