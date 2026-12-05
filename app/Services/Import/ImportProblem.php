<?php

namespace App\Services\Import;

use RuntimeException;

/** 文件级问题：直接提示给上传的人，不生成可入库的数据 */
class ImportProblem extends RuntimeException
{
    /**
     * message 直接显示给上传的人；reason 是机器可读的原因（如 bad_file、duplicate_file、unknown_warehouse）；details 是附带的数据（如重复文件的批次号）。
     *
     * @param  array<string, mixed>  $details
     */
    public function __construct(string $message, public readonly string $reason = 'bad_file', public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
