<?php
chdir(__DIR__.'/../backend');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
$name = 'smart_school_modern';
if ($db->getDriverName() !== 'mysql' || $db->getDatabaseName() !== $name ||
    $db->getTablePrefix() !== '' || $db->getConfig('read') || $db->getConfig('write') ||
    config('database.migrations.table') !== 'migrations') {
    fwrite(STDERR, "Unexpected connection settings\n"); exit(1);
}
try {
    $pdo = $db->getPdo();
    $query = fn($sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $info = $query('SELECT DATABASE() db, VERSION() version, @@sql_mode modes')[0];
    if ($info['db'] !== $name) exit(1);
    $tables = $query('SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema=DATABASE()');
    $objects = 0;
    foreach (['routines','events','triggers'] as $kind) {
        $field = rtrim($kind,'s').'_schema';
        $objects += count($query("SELECT 1 FROM information_schema.$kind WHERE $field=DATABASE()"));
    }
    echo json_encode($info + ['tables'=>count($tables),'otherObjects'=>$objects]).PHP_EOL;
    $phase = $argv[1] ?? 'empty';
    if ($objects) exit(1);
    if ($phase === 'empty') exit($tables ? 1 : 0);
    if ($phase === 'preview') exit(count($tables)===1 && $tables[0]['TABLE_NAME']==='migrations' && !$query('SELECT 1 FROM migrations LIMIT 1') ? 0 : 1);
    if ($phase !== 'schema') exit(1);
    $schema = [];
    foreach ($tables as $row) {
        $table = $row['TABLE_NAME'];
        if (!preg_match('/^\w+$/D',$table)) exit(1);
        $schema[$table]=$query("SHOW CREATE TABLE `{$table}`")[0]['Create Table'];
    }
    file_put_contents(sys_get_temp_dir().'/smart_school_modern_ddl.json',json_encode($schema,JSON_THROW_ON_ERROR));
} catch(Throwable $e) {
    fwrite(STDERR,'Metadata check failed: '.$e->getCode().PHP_EOL); exit(1);
}
