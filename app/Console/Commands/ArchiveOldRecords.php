<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Moves the rows older than each table's retention (config/archive.php: notifications 6 months,
 * audits 24) out of the database into CSV files on the private "local" disk, one file per table
 * and month of creation (notification-archive/notifications-2026-05.csv), appending to that
 * month's file on later runs.
 *
 * Each batch is written and flushed before its rows are deleted: if a file cannot be written,
 * the command stops and those rows stay in the table. Runs daily (routes/console.php).
 */
class ArchiveOldRecords extends Command
{
    protected $signature = 'records:archive
        {table? : only this table (one of config/archive.php\'s tables)}
        {--months= : keep this many months instead of the table\'s keep_months}';

    protected $description = 'Write rows older than their retention period to CSV files (storage/app/private) and delete them';

    private const BATCH = 1000;

    private const BOM = "\xEF\xBB\xBF";

    /** @var array<string, resource> month (Y-m) => open file */
    private array $files = [];

    /** @var list<string> */
    private array $columns = [];

    public function handle(): int
    {
        $tables = config('archive.tables', []);
        $only = $this->argument('table');

        if ($only !== null && ! isset($tables[$only])) {
            $this->error("Unknown table {$only}. Known: " . implode(', ', array_keys($tables)) . '.');

            return self::FAILURE;
        }

        foreach ($only !== null ? [$only => $tables[$only]] : $tables as $table => $settings) {
            if (! ($settings['enabled'] ?? false)) {
                $this->line("{$table}: archiving is off.");

                continue;
            }

            $months = (int) ($this->option('months') ?? $settings['keep_months'] ?? 0);
            if ($months < 1) {
                $this->error("{$table}: the retention must be at least 1 month.");

                return self::FAILURE;
            }

            $cutoff = now()->subMonths($months);
            $archived = $this->archive($table, $settings['dir'] ?? "{$table}-archive", $cutoff);
            $this->info("{$table}: archived {$archived} row(s) older than {$cutoff->toDateString()}.");
        }

        return self::SUCCESS;
    }

    private function archive(string $table, string $dir, \DateTimeInterface $cutoff): int
    {
        $this->columns = Schema::getColumnListing($table);
        $archived = 0;

        try {
            do {
                $rows = DB::table($table)
                    ->select($this->columns)
                    ->where('created_at', '<', $cutoff)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->limit(self::BATCH)
                    ->get();

                foreach ($rows as $row) {
                    $values = array_map(fn($column) => $row->{$column}, $this->columns);
                    $handle = $this->file($table, $dir, substr((string) $row->created_at, 0, 7));
                    if (fputcsv($handle, $values, ',', '"', '') === false) {
                        throw new RuntimeException("Could not write to the {$table} archive.");
                    }
                }
                foreach ($this->files as $handle) {
                    if (! fflush($handle)) {
                        throw new RuntimeException("Could not write to the {$table} archive.");
                    }
                }

                // only now that they are on disk
                DB::table($table)->whereIn('id', $rows->pluck('id'))->delete();
                $archived += $rows->count();
            } while ($rows->count() === self::BATCH);
        } finally {
            foreach ($this->files as $handle) {
                fclose($handle);
            }
            $this->files = [];
        }

        return $archived;
    }

    /**
     * The open file for one month. An existing file is appended to when its header has the same
     * columns; when the table has changed since, the month starts a new file (…-2026-05-<time>.csv).
     *
     * @return resource
     */
    private function file(string $table, string $dir, string $month)
    {
        if (isset($this->files[$month])) {
            return $this->files[$month];
        }

        $disk = Storage::disk('local');
        $disk->makeDirectory($dir);

        $path = $disk->path("{$dir}/{$table}-{$month}.csv");
        if (is_file($path) && $this->header($path) !== $this->columns) {
            $path = $disk->path("{$dir}/{$table}-{$month}-" . now()->format('Ymd-His') . '.csv');
        }

        $isNew = ! is_file($path) || filesize($path) === 0;
        $handle = fopen($path, 'ab');
        if ($handle === false) {
            throw new RuntimeException("Could not open {$path}.");
        }
        $this->files[$month] = $handle;

        // the BOM lets Excel read the accents as UTF-8
        if ($isNew && (fwrite($handle, self::BOM) === false || fputcsv($handle, $this->columns, ',', '"', '') === false)) {
            throw new RuntimeException("Could not write to {$path}.");
        }

        return $handle;
    }

    /** @return list<string>|null */
    private function header(string $path): ?array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $line = fgets($handle);
        fclose($handle);

        if ($line === false) {
            return null;
        }
        if (str_starts_with($line, self::BOM)) {
            $line = substr($line, strlen(self::BOM));
        }

        return str_getcsv(rtrim($line, "\r\n"), ',', '"', '');
    }
}
