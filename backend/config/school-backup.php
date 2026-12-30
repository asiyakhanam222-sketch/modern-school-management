<?php

return [
    'mysqldump' => env('SCHOOL_MYSQLDUMP_PATH'),
    'mysql' => env('SCHOOL_MYSQL_PATH'),
    'scheduled' => env('SCHOOL_BACKUP_SCHEDULED', false),
    'restore_database' => env('SCHOOL_RESTORE_DATABASE'),
    'restore_username' => env('SCHOOL_RESTORE_USERNAME'),
    'restore_password' => env('SCHOOL_RESTORE_PASSWORD'),
];
