<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 用户、第三方登录身份（预留）、登录会话表。
 */
return new class extends Migration
{
    /** 建用户、第三方身份、会话三张表。 */
    public function up(): void
    {
        // 表 users：用户：账号、姓名、分公司、启用状态、首次改密标记、全部店铺/仓库开关、登录失败次数和锁定时间
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username', 50)->unique()->comment('登录账号');
            $table->string('name', 50)->comment('姓名');
            $table->string('branch', 20)->nullable()->comment('所属分公司：武汉、深圳等');
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(true)->comment('首次登录或重置后必须改密码');
            $table->boolean('all_stores')->default(false)->comment('可看全部店铺');
            $table->boolean('all_warehouses')->default(false)->comment('可看全部仓库');
            $table->unsignedSmallInteger('failed_logins')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        // 预留：企业微信扫码等第三方身份
        Schema::create('user_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 30)->comment('wecom 等');
            $table->string('provider_user_id', 100);
            $table->timestamps();
            $table->unique(['provider', 'provider_user_id']);
        });

        // 表 sessions：登录会话（Session 存数据库，不依赖 Redis）
        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /** 回滚：删掉这三张表。 */
    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('user_identities');
        Schema::dropIfExists('users');
    }
};
