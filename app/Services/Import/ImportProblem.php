<?php

namespace App\Services\Import;

use RuntimeException;

/** 文件级问题：直接提示给上传的人，不生成可入库的数据 */
class ImportProblem extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(string $message, public readonly string $reason = 'bad_file', public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
