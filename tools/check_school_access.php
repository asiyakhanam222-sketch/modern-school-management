<?php

use Illuminate\Contracts\Console\Kernel;

chdir(__DIR__.'/../backend');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $app['db']->connection();
if ($db->getDatabaseName() !== 'smart_school_modern' || $db->getPdo()->query('SELECT DATABASE()')->fetchColumn() !== 'smart_school_modern') {
    exit(1);
}
$ref = json_decode(file_get_contents(database_path('seeders/reference.json')), true, 512, JSON_THROW_ON_ERROR);
foreach ($ref as $t => $rows) {
    $actual = $db->table($t)->get()->keyBy('id');
    $diff = 0;
    foreach ($rows as $row) {
        $live = $actual->get($row['id']);
        foreach ($row as $key => $value) {
            if (! $live || $value != $live->$key) {
                $diff++;
            }
        }
    }
    echo "$t ".$actual->count()." mismatches $diff\n";
}
foreach (['users', 'staff', 'portal_users', 'students', 'migrations'] as $table) {
    echo $table.' '.$db->table($table)->count().PHP_EOL;
}
echo 'Identity links: '.$db->table('information_schema.key_column_usage')->where('table_schema', 'smart_school_modern')->where('table_name', 'users')->whereNotNull('referenced_table_name')->count().PHP_EOL;
