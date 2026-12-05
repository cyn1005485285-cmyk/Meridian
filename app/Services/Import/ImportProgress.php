<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\Cache;

/**
 * 后台处理的进度（需求说明 v1.13 3.2「页面显示进度」、3.5「处理中和进度」）。
 * 进度放在文件缓存里，不写 import_batches：确认入库在一个数据库事务里进行，事务里改的行别的连接看不到，
 * 而且发货行的外键会锁住批次这一行，另开连接去改也会被挡住。
 */
final class ImportProgress
{
    /** 记下某个批次的进度（0～100），保留 2 小时。 */
    public static function set(int $batchId, int $percent): void
    {
        Cache::store('file')->put(self::key($batchId), max(0, min(100, $percent)), 7200);
    }

    /** 取某个批次的进度；没有记录返回 null。 */
    public static function get(int $batchId): ?int
    {
        $v = Cache::store('file')->get(self::key($batchId));

        return $v === null ? null : (int) $v;
    }

    /** 处理完后清掉进度记录。 */
    public static function forget(int $batchId): void
    {
        Cache::store('file')->forget(self::key($batchId));
    }

    /** 缓存键。 */
    private static function key(int $batchId): string
    {
        return 'import-progress:'.$batchId;
    }
}
