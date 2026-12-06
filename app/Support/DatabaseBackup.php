<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;
use Closure;
use InvalidArgumentException;
use Phar;
use PharData;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Membuat dan mengelola berkas cadangan database di storage/app/backups.
 *
 * Dump dijalankan lewat mariadb-dump atau mysqldump di mesin yang sama dengan
 * aplikasi; kredensial diambil dari koneksi database aktif (kata sandi lewat
 * variabel lingkungan MYSQL_PWD agar tidak muncul di daftar proses).
 */
final class DatabaseBackup
{
    public const FORMATS = ['sql', 'sql.gz', 'tgz'];

    /**
     * @param  (Closure(string): void)|null  $sqlImporter
     */
    public function __construct(
        private readonly int $timeoutSeconds = 600,
        private readonly ?Closure $sqlImporter = null,
    ) {}

    public function directory(): string
    {
        $path = storage_path('app/backups');
        if (! is_dir($path)) {
            mkdir($path, 0775, true);
        }

        return $path;
    }

    /**
     * Daftar berkas cadangan, terbaru dulu.
     *
     * @return list<array{name: string, size: int, created_at: string}>
     */
    public function all(): array
    {
        $dir = $this->directory();
        $files = [];
        foreach (scandir($dir) ?: [] as $entry) {
            $full = $dir.DIRECTORY_SEPARATOR.$entry;
            if (self::isBackupName($entry) && is_file($full)) {
                $files[] = [
                    'name' => $entry,
                    'size' => (int) (filesize($full) ?: 0),
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z', (int) (filemtime($full) ?: time())),
                ];
            }
        }
        usort($files, fn (array $a, array $b): int => strcmp($b['name'], $a['name']));

        return $files;
    }

    /**
     * @return array{last_run: ?string, last_status: ?string, last_error: ?string, last_file: ?string}
     */
    public function state(): array
    {
        $path = $this->directory().DIRECTORY_SEPARATOR.'.state.json';
        $raw = is_file($path) ? (string) file_get_contents($path) : '';
        $decoded = json_decode($raw, true);

        return [
            'last_run' => is_array($decoded) && isset($decoded['last_run']) && is_string($decoded['last_run']) ? $decoded['last_run'] : null,
            'last_status' => is_array($decoded) && isset($decoded['last_status']) && is_string($decoded['last_status']) ? $decoded['last_status'] : null,
            'last_error' => is_array($decoded) && isset($decoded['last_error']) && is_string($decoded['last_error']) ? $decoded['last_error'] : null,
            'last_file' => is_array($decoded) && isset($decoded['last_file']) && is_string($decoded['last_file']) ? $decoded['last_file'] : null,
        ];
    }

    /**
     * Jalankan dump database ke berkas baru.
     *
     * @return array{name: string, size: int, created_at: string}
     */
    public function run(): array
    {
        $connection = (string) config('database.default');
        $config = (array) config('database.connections.'.$connection, []);
        if (($config['driver'] ?? '') !== 'mysql') {
            throw new RuntimeException('Backup hanya mendukung database MySQL/MariaDB.');
        }

        $binary = self::dumpBinary();
        $name = 'growvia-'.gmdate('Ymd-His').'.sql';
        $dir = $this->directory();
        $final = $dir.DIRECTORY_SEPARATOR.$name;
        $tmp = $dir.DIRECTORY_SEPARATOR.$name.'.part';

        $process = new Process(
            array_filter([
                $binary,
                '--host='.(string) ($config['host'] ?? ''),
                '--port='.(string) ($config['port'] ?? '3306'),
                '--user='.(string) ($config['username'] ?? ''),
                '--single-transaction',
                '--routines',
                '--triggers',
                '--events',
                '--no-tablespaces',
                '--result-file='.$tmp,
                (string) ($config['database'] ?? ''),
            ]),
            null,
            ['MYSQL_PWD' => (string) ($config['password'] ?? '')],
        );
        $process->setTimeout($this->timeoutSeconds);

        try {
            $process->mustRun();
        } catch (ProcessFailedException $exception) {
            @unlink($tmp);
            $tail = mb_substr(trim($process->getErrorOutput() ?: $exception->getMessage()), 0, 400);

            throw new RuntimeException('Dump database gagal: '.$tail, 0, $exception);
        }

        if (! rename($tmp, $final)) {
            @unlink($tmp);

            throw new RuntimeException('Berkas dump tidak bisa dipindahkan.');
        }

        $this->writeState([
            'last_run' => gmdate('Y-m-d\TH:i:s\Z'),
            'last_status' => 'ok',
            'last_error' => null,
            'last_file' => $name,
        ]);

        return [
            'name' => $name,
            'size' => (int) (filesize($final) ?: 0),
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    public function delete(string $name): void
    {
        self::assertBackupName($name);
        $path = $this->directory().DIRECTORY_SEPARATOR.$name;
        if (! is_file($path) || ! @unlink($path)) {
            abort(404);
        }
    }

    /**
     * Pulihkan database dari salah satu berkas cadangan tersimpan.
     */
    public function restore(string $name): void
    {
        self::assertBackupName($name);
        $path = $this->directory().DIRECTORY_SEPARATOR.$name;
        if (! is_file($path)) {
            abort(404);
        }

        $this->assertValidSqlFile($path);
        $this->executeSqlFile($path);

        $this->writeState([
            'last_run' => gmdate('Y-m-d\TH:i:s\Z'),
            'last_status' => 'ok',
            'last_error' => null,
            'last_file' => $name,
        ]);
    }

    /**
     * Validasi, ekstrak, dan jalankan impor berkas database unggahan (.sql, .sql.gz, .tgz).
     *
     * @return ?array{name: string, size: int, created_at: string}
     */
    public function importUpload(string $uploadedPath, string $originalName, bool $saveCopy = true): ?array
    {
        $kind = self::detectImportExtension($originalName);
        if (! is_file($uploadedPath) || (int) (filesize($uploadedPath) ?: 0) <= 0) {
            throw new InvalidArgumentException('Berkas unggahan kosong atau tidak dapat dibaca.');
        }

        $tempSql = $this->extractSqlToTemp($uploadedPath, $kind);

        try {
            $this->assertValidSqlFile($tempSql);
            $this->executeSqlFile($tempSql);

            $stored = null;
            if ($saveCopy) {
                $stored = $this->storeImportedCopy($tempSql);
            }

            $this->writeState([
                'last_run' => gmdate('Y-m-d\TH:i:s\Z'),
                'last_status' => 'ok',
                'last_error' => null,
                'last_file' => $stored['name'] ?? basename($originalName),
            ]);

            return $stored;
        } finally {
            @unlink($tempSql);
        }
    }

    public function pruneConfigured(): void
    {
        $keepDays = (int) (Setting::query()->where('key', 'backup_keep_days')->value('value')
            ?: SettingRules::DEFAULTS['backup_keep_days']);
        $this->prune(max(1, $keepDays));
    }

    public function prune(int $keepDays): void
    {
        $cutoff = time() - max(1, $keepDays) * 86400;
        $dir = $this->directory();
        foreach (scandir($dir) ?: [] as $entry) {
            $full = $dir.DIRECTORY_SEPARATOR.$entry;
            if (self::isBackupName($entry) && is_file($full) && (int) (filemtime($full) ?: 0) < $cutoff) {
                @unlink($full);
            }
        }
    }

    public function download(string $name, string $format): StreamedResponse
    {
        self::assertBackupName($name);
        if (! in_array($format, self::FORMATS, true)) {
            abort(400, 'Format tidak dikenal.');
        }
        $path = $this->directory().DIRECTORY_SEPARATOR.$name;
        if (! is_file($path)) {
            abort(404);
        }

        $downloadName = match ($format) {
            'sql.gz' => $name.'.gz',
            'tgz' => preg_replace('/\.sql$/', '.tgz', $name) ?? $name.'.tgz',
            default => $name,
        };
        $contentType = $format === 'sql' ? 'application/sql' : 'application/gzip';

        return response()->streamDownload(function () use ($path, $format): void {
            if ($format === 'sql') {
                $handle = fopen($path, 'rb');
                if ($handle === false) {
                    return;
                }
                while (($chunk = fread($handle, 65536)) !== false && $chunk !== '') {
                    echo $chunk;
                }
                fclose($handle);

                return;
            }
            if ($format === 'sql.gz') {
                $handle = fopen($path, 'rb');
                $gzip = gzopen('php://output', 'wb9');
                if ($handle === false || $gzip === false) {
                    if (is_resource($handle)) {
                        fclose($handle);
                    }

                    return;
                }
                while (($chunk = fread($handle, 65536)) !== false && $chunk !== '') {
                    gzwrite($gzip, $chunk);
                }
                fclose($handle);
                gzclose($gzip);

                return;
            }
            self::streamTarGz($path);
        }, $downloadName, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-store',
        ]);
    }

    private static function streamTarGz(string $path): void
    {
        $work = tempnam(sys_get_temp_dir(), 'growvia-tar-');
        if ($work === false) {
            return;
        }
        $tar = $work.'.tar';
        rename($work, $tar);
        try {
            $archive = new PharData($tar);
            $archive->addFile($path, basename($path));
            $archive->compress(Phar::GZ);
            $gz = $tar.'.gz';
            $handle = fopen($gz, 'rb');
            if ($handle !== false) {
                while (($chunk = fread($handle, 65536)) !== false && $chunk !== '') {
                    echo $chunk;
                }
                fclose($handle);
            }
        } finally {
            @unlink($tar);
            @unlink($tar.'.gz');
        }
    }

    public static function isBackupName(string $name): bool
    {
        return preg_match('/^growvia-\d{8}-\d{6}\.sql$/', $name) === 1;
    }

    private static function assertBackupName(string $name): void
    {
        if (! self::isBackupName($name)) {
            abort(404);
        }
    }

    private static function dumpBinary(): string
    {
        foreach (['mariadb-dump', 'mysqldump'] as $candidate) {
            $probe = new Process([$candidate, '--version']);
            $probe->setTimeout(15);
            if ($probe->run() === 0) {
                return $candidate;
            }
        }

        throw new RuntimeException('mariadb-dump atau mysqldump tidak ditemukan di server. Pasang paket mariadb-client.');
    }

    private static function importBinary(): string
    {
        foreach (['mariadb', 'mysql'] as $candidate) {
            $probe = new Process([$candidate, '--version']);
            $probe->setTimeout(15);
            if ($probe->run() === 0) {
                return $candidate;
            }
        }

        throw new RuntimeException('Klien mariadb atau mysql tidak ditemukan di server. Pasang paket mariadb-client.');
    }

    private static function detectImportExtension(string $originalName): string
    {
        $lower = strtolower(basename($originalName));

        return match (true) {
            str_ends_with($lower, '.sql.gz') || str_ends_with($lower, '.gz') && ! str_ends_with($lower, '.tar.gz') => 'gz',
            str_ends_with($lower, '.tgz') || str_ends_with($lower, '.tar.gz') => 'tgz',
            str_ends_with($lower, '.sql') => 'sql',
            default => throw new InvalidArgumentException('Format berkas tidak didukung. Gunakan .sql, .sql.gz, atau .tgz.'),
        };
    }

    private function extractSqlToTemp(string $sourcePath, string $kind): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'growvia-sql-');
        if ($temp === false) {
            throw new RuntimeException('Gagal membuat berkas sementara untuk impor.');
        }

        $maxBytes = 100 * 1024 * 1024;

        try {
            if ($kind === 'sql') {
                $in = fopen($sourcePath, 'rb');
                $out = fopen($temp, 'wb');
                if ($in === false || $out === false) {
                    throw new RuntimeException('Berkas SQL unggahan tidak dapat dibuka.');
                }
                $written = 0;
                try {
                    while (($chunk = fread($in, 65536)) !== false && $chunk !== '') {
                        $written += strlen($chunk);
                        if ($written > $maxBytes) {
                            throw new InvalidArgumentException('Ukuran berkas SQL melebihi batas 100 MB.');
                        }
                        fwrite($out, $chunk);
                    }
                } finally {
                    fclose($in);
                    fclose($out);
                }

                return $temp;
            }

            if ($kind === 'gz') {
                $gz = @gzopen($sourcePath, 'rb');
                $out = fopen($temp, 'wb');
                if ($gz === false || $out === false) {
                    if (is_resource($gz)) {
                        gzclose($gz);
                    }
                    if (is_resource($out)) {
                        fclose($out);
                    }
                    throw new InvalidArgumentException('Arsip gzip rusak atau tidak dapat didekompresi.');
                }
                $written = 0;
                try {
                    while (! gzeof($gz)) {
                        $chunk = gzread($gz, 65536);
                        if ($chunk === false) {
                            throw new InvalidArgumentException('Arsip gzip rusak saat dibaca.');
                        }
                        if ($chunk !== '') {
                            $written += strlen($chunk);
                            if ($written > $maxBytes) {
                                throw new InvalidArgumentException('Isi arsip gzip melebihi batas 100 MB.');
                            }
                            fwrite($out, $chunk);
                        }
                    }
                } finally {
                    gzclose($gz);
                    fclose($out);
                }

                return $temp;
            }

            $archiveTmp = tempnam(sys_get_temp_dir(), 'growvia-arc-');
            if ($archiveTmp === false) {
                throw new RuntimeException('Gagal menyiapkan arsip sementara.');
            }
            $archivePath = $archiveTmp.'.tgz';
            if (! @rename($archiveTmp, $archivePath) || ! @copy($sourcePath, $archivePath)) {
                @unlink($archiveTmp);
                @unlink($archivePath);
                throw new RuntimeException('Gagal menyalin arsip cadangan.');
            }

            try {
                $phar = new PharData($archivePath);
                $extracted = false;
                foreach (new \RecursiveIteratorIterator($phar) as $entry) {
                    if ($entry->isDir()) {
                        continue;
                    }
                    $innerName = str_replace('\\', '/', $entry->getFilename());
                    $innerPath = str_replace('\\', '/', $entry->getPathname());
                    if (str_contains($innerPath, '..') || ! str_ends_with(strtolower($innerName), '.sql')) {
                        continue;
                    }
                    $content = $entry->getContent();
                    if (strlen($content) > $maxBytes) {
                        throw new InvalidArgumentException('Isi berkas .sql di dalam arsip melebihi batas 100 MB.');
                    }
                    file_put_contents($temp, $content);
                    $extracted = true;
                    break;
                }
                if (! $extracted) {
                    throw new InvalidArgumentException('Arsip .tgz tidak berisi berkas .sql.');
                }
            } catch (InvalidArgumentException $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                throw new InvalidArgumentException('Arsip .tgz rusak atau bukan format tar.gz yang valid.', 0, $exception);
            } finally {
                @unlink($archivePath);
            }

            return $temp;
        } catch (\Throwable $exception) {
            @unlink($temp);
            throw $exception;
        }
    }

    private function assertValidSqlFile(string $sqlPath): void
    {
        $size = is_file($sqlPath) ? (int) (filesize($sqlPath) ?: 0) : 0;
        if ($size <= 0) {
            throw new InvalidArgumentException('Berkas SQL kosong.');
        }

        $head = (string) file_get_contents($sqlPath, false, null, 0, 65536);
        if (str_contains($head, "\0")) {
            throw new InvalidArgumentException('Berkas biner terdeteksi; pastikan mengunggah skrip SQL teks biasa.');
        }
        $trimmed = ltrim($head);
        if (preg_match('/^(<\?php|<!DOCTYPE|<html)/i', $trimmed) === 1) {
            throw new InvalidArgumentException('Isi berkas bukan skrip SQL yang valid.');
        }
        if (preg_match('/(?:^--|\/\*\!|CREATE\s+TABLE|INSERT\s+INTO|DROP\s+TABLE|ALTER\s+TABLE|LOCK\s+TABLES|SET\s+[A-Z0-9_@]+)/im', $head) !== 1) {
            throw new InvalidArgumentException('Berkas tidak memuat pernyataan SQL yang dikenali.');
        }
    }

    private function executeSqlFile(string $sqlPath): void
    {
        if ($this->sqlImporter !== null) {
            ($this->sqlImporter)($sqlPath);

            return;
        }

        $connection = (string) config('database.default');
        $config = (array) config('database.connections.'.$connection, []);
        if (($config['driver'] ?? '') !== 'mysql') {
            throw new RuntimeException('Impor database hanya mendukung database MySQL/MariaDB.');
        }

        $binary = self::importBinary();
        $handle = fopen($sqlPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Berkas SQL tidak dapat dibaca untuk impor.');
        }

        $process = new Process(
            array_filter([
                $binary,
                '--host='.(string) ($config['host'] ?? ''),
                '--port='.(string) ($config['port'] ?? '3306'),
                '--user='.(string) ($config['username'] ?? ''),
                '--default-character-set=utf8mb4',
                (string) ($config['database'] ?? ''),
            ]),
            null,
            ['MYSQL_PWD' => (string) ($config['password'] ?? '')],
        );
        $process->setTimeout($this->timeoutSeconds);
        $process->setInput($handle);

        try {
            $process->mustRun();
        } catch (ProcessFailedException $exception) {
            $tail = mb_substr(trim($process->getErrorOutput() ?: $exception->getMessage()), 0, 400);

            throw new RuntimeException('Impor database gagal: '.$tail, 0, $exception);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array{name: string, size: int, created_at: string}
     */
    private function storeImportedCopy(string $sqlPath): array
    {
        $dir = $this->directory();
        $stamp = time();
        do {
            $name = 'growvia-'.gmdate('Ymd-His', $stamp).'.sql';
            $target = $dir.DIRECTORY_SEPARATOR.$name;
            $stamp++;
        } while (is_file($target));

        if (! @copy($sqlPath, $target)) {
            throw new RuntimeException('Gagal menyimpan salinan berkas impor di server.');
        }

        return [
            'name' => $name,
            'size' => (int) (filesize($target) ?: 0),
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @param  array{last_run: string, last_status: string, last_error: ?string, last_file: ?string}  $state
     */
    public function writeState(array $state): void
    {
        file_put_contents(
            $this->directory().DIRECTORY_SEPARATOR.'.state.json',
            json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }
}
