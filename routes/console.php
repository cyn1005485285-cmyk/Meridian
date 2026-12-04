<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

/*
 * 用闭包定义的命令行命令。下面的 inspire 是 Laravel 自带的示例，项目里没有用到。
 * Meridian 自己的命令写成类，放在 app/Console/Commands/（meridian:create-admin、meridian:create-roster-users、meridian:recompute-lines）。
 */
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
