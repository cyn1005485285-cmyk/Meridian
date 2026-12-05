<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 导入批次（表 import_batches）：每上传一个文件就是一个批次，batch_no 是批次号（B + 上传日期 + 当天序号，如 B20261203-001）。
 * status 依次是 uploaded（已上传）、previewing / previewed（预览中 / 已预览）、committing / committed（入库中 / 已入库），
 * 另有 discarded（已放弃）、failed（解析失败）、revoked（已撤销，只有 v0.1.0 的老数据；v1 起不做撤销，D-无撤销）。
 * 导入记录里的显示（需求说明 v1.13 3.5）：uploaded / previewing / committing 是「处理中」（含排队），previewed 是「待确认」，
 * committed 是「已完成」，failed 是「解析失败」；discarded 不显示。
 * file_sha256 用来拦截完全相同的文件重复上传；options 是导入选项，sheets 是各页情况，summary 是预览和入库的统计。
 *
 * @property int $id
 * @property string|null $batch_no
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
 * @property Carbon|null $created_at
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
        'batch_no', 'kind', 'status', 'original_name', 'stored_path', 'file_sha256', 'file_size', 'options', 'sheets',
        'summary', 'progress', 'error', 'user_id', 'committed_at', 'revoked_at', 'revoked_by',
    ];

    /** 字段类型转换：选项、各页情况、统计存 JSON；时间字段转成日期时间。 */
    protected function casts(): array
    {
        return [
            'options' => 'array', 'sheets' => 'array', 'summary' => 'array',
            'committed_at' => 'datetime', 'revoked_at' => 'datetime', 'progress' => 'integer', 'file_size' => 'integer',
        ];
    }

    /**
     * 上传人。
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * 这个批次的问题行（失败、冲突等，见 ImportRow）。
     *
     * @return HasMany<ImportRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class, 'batch_id');
    }

    /** 文件种类的中文名（发货情况表、可用库存表、商品清单）。 */
    public function kindName(): string
    {
        return self::KIND_NAMES[$this->kind] ?? $this->kind;
    }
}
