<?php

return [
    // Locks the backup file. Without it nobody, also not you, can open a backup.
    'password' => env('BACKUP_PASSWORD'),

    // Where the backups are kept
    'path' => env('BACKUP_PATH') ?: storage_path('app/backups'),

    // A second place outside this computer, such as a Google Drive folder. Empty = none.
    'copy_path' => env('BACKUP_COPY_PATH'),

    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 7),

    // Every day at this time (24 hours), or as soon as possible after it
    'time' => env('BACKUP_TIME', '02:00'),

    // Folder with mysqldump and mysql, when they are not found by themselves
    'mysql_bin' => env('BACKUP_MYSQL_BIN'),
];
