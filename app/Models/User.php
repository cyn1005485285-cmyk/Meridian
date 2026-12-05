<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Traits\HasRoles;

/**
 * 用户（表 users）。账号 username 用来登录（可以是邮箱），姓名 name 用来显示。
 * all_stores / all_warehouses 为 true 表示能看全部店铺 / 全部仓库（含以后新增的），否则看 user_stores / user_warehouses 里授权的。
 * must_change_password 为 true 时必须先改密码；failed_logins、locked_until 用于连续输错密码后锁定。角色和权限由 spatie 的 HasRoles 提供。
 *
 * @property int $id
 * @property string $username
 * @property string $name
 * @property bool $is_active
 * @property bool $must_change_password
 * @property bool $all_stores
 * @property bool $all_warehouses
 * @property string|null $branch
 * @property int $failed_logins
 * @property Carbon|null $locked_until
 * @property Carbon|null $last_login_at
 */
class User extends Authenticatable
{
    use HasRoles;

    protected $fillable = [
        'username', 'name', 'branch', 'password', 'is_active', 'must_change_password',
        'all_stores', 'all_warehouses',
    ];

    protected $hidden = ['password', 'remember_token'];

    /** 字段类型转换：密码保存时自动加密（hashed）；各开关是布尔值；锁定和最近登录时间是日期时间。 */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'all_stores' => 'boolean',
            'all_warehouses' => 'boolean',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * 授权的店铺（all_stores 为 true 时不看这里）。
     *
     * @return BelongsToMany<Store, $this>
     */
    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'user_stores');
    }

    /**
     * 授权的仓库（all_warehouses 为 true 时不看这里）。
     *
     * @return BelongsToMany<Warehouse, $this>
     */
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'user_warehouses');
    }
}
