<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Traits\HasRoles;

/**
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

    /** @return BelongsToMany<Store, $this> */
    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'user_stores');
    }

    /** @return BelongsToMany<Warehouse, $this> */
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'user_warehouses');
    }
}
