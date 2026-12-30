<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class DatabaseBackup
{
    private const DIRECTORY = 'database-backups';

    private const PREFIX = '-- Smart School signed SQL v1 ';

    public function directory(): string
    {
        Storage::disk('local')->makeDirectory(self::DIRECTORY);

        return Storage::disk('local')->path(self::DIRECTORY);
    }

    public function binary(string $name): ?string
    {
        $configured = config('school-backup.'.$name);
        if ($configured) {
            return is_file($configured) ? $configured : null;
        }

        return (new ExecutableFinder)->find($name);
    }

    private function key(): string
    {
        $key = (string) config('app.key');
        abort_if($key === '', 503, 'Application signing key is unavailable.');

        return hash_hmac('sha256', 'school-database-backup-v1', $key, true);
    }

    private function options(array $connection): array
    {
        return [
            '--no-defaults',
            '--no-login-paths',
            '--host='.$connection['host'],
            '--port='.$connection['port'],
            '--user='.$connection['username'],
            '--default-character-set=utf8mb4',
        ];
    }

    private function environment(array $connection): array
    {
        // Password is never written to command arguments, output, or logs.
        return ['MYSQL_PWD' => (string) ($connection['password'] ?? '')];
    }

    public function available(): bool
    {
        return DB::connection()->getDriverName() === 'mysql' && $this->binary('mysqldump') !== null;
    }

    public function file(string $name): string
    {
        abort_unless(preg_match('/^(backup|upload)-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}\.sql$/D', $name), 404);
        $path = $this->directory().DIRECTORY_SEPARATOR.$name;
        abort_unless(is_file($path) && ! is_link($path), 404);

        return $path;
    }

    private function filename(string $prefix): string
    {
        return $prefix.'-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(8)).'.sql';
    }

    public function trusted(string $path): bool
    {
        $input = fopen($path, 'rb');
        if (! $input) {
            return false;
        }

        try {
            $header = fgets($input, 256);
            if (! is_string($header) || ! preg_match('/^'.preg_quote(self::PREFIX, '/').'([a-f0-9]{64})\n$/D', $header, $parts)) {
                return false;
            }
            $context = hash_init('sha256', HASH_HMAC, $this->key());
            hash_update_stream($context, $input);

            return hash_equals($parts[1], hash_final($context));
        } finally {
            fclose($input);
        }
    }

    private function publish(string $source, bool $sign): string
    {
        $name = $this->filename($sign ? 'backup' : 'upload');
        $directory = $this->directory();
        $temporary = $directory.DIRECTORY_SEPARATOR.'.'.Str::random(30).'.part';
        $final = $directory.DIRECTORY_SEPARATOR.$name;
        $input = fopen($source, 'rb');
        $output = fopen($temporary, 'xb');
        try {
            abort_unless($input && $output, 503, 'Cannot open backup storage.');
            if ($sign) {
                $signature = hash_hmac_file('sha256', $source, $this->key());
                $header = self::PREFIX.$signature."\n";
                abort_unless(fwrite($output, $header) === strlen($header), 503, 'Cannot write backup signature.');
            }
            $size = filesize($source);
            abort_unless($size > 0 && stream_copy_to_stream($input, $output) === $size, 503, 'Cannot complete backup storage.');
            fflush($output);
            fclose($output);
            $output = null;
            abort_unless(rename($temporary, $final), 503, 'Cannot publish backup.');

            return $name;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function upload(string $path): string
    {
        return $this->publish($path, false);
    }

    public function create(): string
    {
        abort_unless($this->available(), 503, 'MySQL backup utility is not configured.');
        $connection = DB::connection()->getConfig();
        $database = DB::connection()->getDatabaseName();
        abort_unless(preg_match('/^[A-Za-z0-9_-]+$/D', $database), 503, 'Unsupported database name.');
        // The school schema is a table-only InnoDB schema. Fail explicitly if the
        // database gains objects not covered by this form of disaster-recovery copy.
        $unsupported = DB::selectOne('SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND (table_type <> ? OR engine <> ?)) + (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = ?) + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = ?) + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = ?) AS total', [$database, 'BASE TABLE', 'InnoDB', $database, $database, $database]);
        abort_if((int) $unsupported->total !== 0, 503, 'Database has objects not covered by the safe table backup. Contact the database administrator.');
        $path = $this->directory().DIRECTORY_SEPARATOR.'.'.Str::random(30).'.dump';
        $arguments = array_merge([$this->binary('mysqldump')], $this->options($connection), [
            '--single-transaction', '--skip-lock-tables', '--skip-add-locks', '--skip-add-drop-table',
            '--skip-triggers', '--no-tablespaces', '--set-gtid-purged=OFF', '--column-statistics=0',
            '--hex-blob', '--result-file='.$path, '--', $database,
        ]);
        try {
            $process = new Process($arguments, base_path(), $this->environment($connection), null, 90);
            $process->disableOutput();
            try {
                $process->run();
            } catch (\Throwable) {
                throw new HttpException(503, 'Database backup did not complete.');
            }
            abort_unless($process->isSuccessful() && is_file($path) && filesize($path) > 0, 503, 'Database backup did not complete.');

            return $this->publish($path, true);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function entries(): array
    {
        $entries = [];
        foreach (Storage::disk('local')->files(self::DIRECTORY) as $file) {
            $name = basename($file);
            if (! preg_match('/^(backup|upload)-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}\.sql$/D', $name)) {
                continue;
            }
            $path = $this->file($name);
            $entries[] = [
                'name' => $name,
                'bytes' => filesize($path),
                'created_at' => date(DATE_ATOM, filemtime($path)),
                'source' => str_starts_with($name, 'backup-') ? 'Generated' : 'Uploaded',
            ];
        }
        usort($entries, fn ($first, $second) => strcmp($second['created_at'], $first['created_at']));

        return $entries;
    }

    public function remove(string $name): void
    {
        $path = $this->file($name);
        $trash = $this->directory().DIRECTORY_SEPARATOR.'deleted';
        if (! is_dir($trash)) {
            mkdir($trash, 0700, true);
        }
        abort_unless(rename($path, $trash.DIRECTORY_SEPARATOR.$name), 503, 'Could not move backup to archive.');
    }

    public function restoreIsolated(string $name, string $target): void
    {
        $path = $this->file($name);
        abort_unless($this->trusted($path), 422, 'Only authentic, signed backups can be restored automatically.');
        $source = DB::connection()->getDatabaseName();
        // Never import into the active school database, even with confirmation.
        abort_unless(preg_match('/^[A-Za-z0-9_]{1,64}$/D', $target) && str_starts_with($target, str_replace('-', '_', $source).'_restore_') && strcasecmp($source, $target) !== 0, 422, 'Use an explicitly provisioned isolated restore database.');
        abort_unless($target === config('school-backup.restore_database') && config('school-backup.restore_username') && $this->binary('mysql'), 503, 'Dedicated restore account and database must be configured on this server.');
        $connection = DB::connection()->getConfig();
        abort_if(config('school-backup.restore_username') === $connection['username'], 422, 'The restore account must be different from the live application account.');
        $connection['database'] = $target;
        $connection['username'] = config('school-backup.restore_username');
        $connection['password'] = config('school-backup.restore_password');
        $connection['url'] = null;
        // Verify that the explicitly configured separate account connects to an
        // empty destination before invoking the client. Never create/drop schemas.
        config(['database.connections.school_restore' => $connection]);
        try {
            $restore = DB::connection('school_restore');
            abort_unless($restore->getDatabaseName() === $target, 422);
            abort_if((int) $restore->selectOne('SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = ?', [$target])->total !== 0, 409, 'Restore database must be empty.');
            $input = fopen($path, 'rb');
            abort_unless($input, 503, 'Cannot read backup.');
            try {
                $process = new Process(array_merge([$this->binary('mysql')], $this->options($connection), ['--binary-mode', '--local-infile=0', '--database='.$target]), base_path(), $this->environment($connection), $input, 300);
                $process->disableOutput();
                $process->run();
                abort_unless($process->isSuccessful(), 503, 'Restore stopped. Inspect the isolated database before retrying.');
            } finally {
                fclose($input);
            }
        } finally {
            DB::purge('school_restore');
        }
    }
}
