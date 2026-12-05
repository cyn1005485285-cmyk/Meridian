<?php

return [
    // 不超过这个大小的导入文件当场处理，更大的交给后台任务（php artisan queue:work）
    'import_sync_max_bytes' => (int) env('IMPORT_SYNC_MAX_BYTES', 3 * 1024 * 1024),

    // 上传文件大小上限（KB），默认 50MB（需求说明 3.2「单个文件不超过 50MB」）；还需要 php.ini 的 upload_max_filesize / post_max_size 配合
    'upload_max_kb' => (int) env('UPLOAD_MAX_KB', 50 * 1024),
];
