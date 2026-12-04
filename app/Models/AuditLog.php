<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 操作日志（表 audit_logs）：谁、什么时候、做了什么、对哪个对象、详情和 IP。只增不改，所以没有 updated_at。 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'target', 'detail', 'ip'];

    /**
     * 操作人（系统自动执行时为空）。
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
