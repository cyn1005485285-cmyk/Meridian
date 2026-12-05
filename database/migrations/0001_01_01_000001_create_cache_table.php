<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 缓存表（Laravel 自带）：一期缓存存在数据库里，不依赖 Redis。
 */
return new class extends Migration
{
    /** 建缓存表和缓存锁表。 */
    public function up(): void
    {
        // 表 cache：缓存（存数据库）：系统参数、后台任务心跳等
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        // 表 cache_locks：缓存锁：导入入库时同一类导入串行执行用
        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
    }

    /** 回滚：删掉这两张表。 */
    public function down(): void
    {
        Schema::dropIfExists('cache');
        Schema::dropIfExists('cache_locks');
    }
};
