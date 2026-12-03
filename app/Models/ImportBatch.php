<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $kind
 * @property string $status
 * @property string $original_name
 * @property string $stored_path
 * @property string $file_sha256
 * @property int $file_size
 * @property array<string, mixed>|null $options
 * @property array<int, mixed>|null $sheets
 * @property array<string, mixed>|null $summary
 * @property int $progress
 * @property string|null $error
 * @property int $user_id
 * @property Carbon|null $committed_at
 * @property Carbon|null $revoked_at
 */
class ImportBatch extends Model
{
    public const KIND_SHIPPING = 'shipping';

    public const KIND_INVENTORY = 'inventory';

    public const KIND_PRODUCTS = 'products';

    public const KINDS = [self::KIND_SHIPPING, self::KIND_INVENTORY, self::KIND_PRODUCTS];

    public const KIND_NAMES = [
        self::KIND_SHIPPING => '发货情况表',
        self::KIND_INVENTORY => '可用库存表',
        self::KIND_PRODUCTS => '商品清单',
    ];

    protected $fillable = [
        'kind', 'status', 'original_name', 'stored_path', 'file_sha256', 'file_size', 'options', 'sheets',
        'summary', 'progress', 'error', 'user_id', 'committed_at', 'revoked_at', 'revoked_by',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array', 'sheets' => 'array', 'summary' => 'array',
            'committed_at' => 'datetime', 'revoked_at' => 'datetime', 'progress' => 'integer', 'file_size' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<ImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class, 'batch_id');
    }

    public function kindName(): string
    {
        return self::KIND_NAMES[$this->kind] ?? $this->kind;
    }
}
