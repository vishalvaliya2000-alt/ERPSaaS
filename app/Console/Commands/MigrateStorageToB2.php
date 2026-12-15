<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MigrateStorageToB2 extends Command
{
    private const ALLOWED_TARGET_DISKS = ['local', 'b2', 's3'];

    private const IGNORED_FILENAMES = ['.gitignore', '.ds_store', 'thumbs.db'];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'storage:migrate-to-b2
                            {--target-disk= : Destination storage disk (local, b2, or s3; defaults to configured FILESYSTEM_DISK)}
                            {--dry-run : Preview files that would be migrated without writing or deleting}
                            {--cleanup : Two-phase cleanup: remove verified source copies only after 100% checksum verification passes}
                            {--check-connection : Verify target disk credentials and list access cleanly without scanning or writing files}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Safely migrate stored business files from public/local storage to private local or cloud storage with SHA-256 verification';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('======================================================');
        $this->info('  ERPSaaS -> Verified Private / Cloud Storage Migration');
        $this->info('======================================================');

        $isDryRun = (bool) $this->option('dry-run');
        $cleanup = (bool) $this->option('cleanup');
        $checkConnection = (bool) $this->option('check-connection');
        $targetDisk = $this->resolveTargetDisk();

        if (! in_array($targetDisk, self::ALLOWED_TARGET_DISKS, true)) {
            $this->error("Unsupported target disk [{$targetDisk}]. Allowed values: local, b2, s3.");

            return self::FAILURE;
        }

        $this->line("Target Storage Disk : <fg=cyan>{$targetDisk}</>");
        $this->line('Dry Run Mode        : '.($isDryRun ? '<fg=yellow>ENABLED (no files will be written or deleted)</>' : '<fg=green>DISABLED (live migration)</>'));
        $this->line('Cleanup Source Files: '.($cleanup ? '<fg=red>ENABLED (two-phase delete after full verification)</>' : '<fg=green>DISABLED (source files preserved)</>'));

        if ($this->isCloudDisk($targetDisk)) {
            $key = config("filesystems.disks.{$targetDisk}.key");
            $bucket = config("filesystems.disks.{$targetDisk}.bucket");

            if (empty($key) || empty($bucket)) {
                $this->error("Cannot connect to cloud disk [{$targetDisk}]: credentials missing.");
                $this->warn('Please ensure the following environment variables are set in .env:');
                $this->line('  B2_APPLICATION_KEY_ID=<your-b2-key-id>');
                $this->line('  B2_APPLICATION_KEY=<your-b2-application-key>');
                $this->line('  B2_BUCKET=<your-b2-bucket-name>');
                $this->line('  B2_ENDPOINT=<your-b2-endpoint, e.g. https://s3.us-west-004.backblazeb2.com>');

                return self::FAILURE;
            }
        }

        if ($checkConnection) {
            try {
                $rootEntries = Storage::disk($targetDisk)->files();
                $configuredVisibility = (string) config("filesystems.disks.{$targetDisk}.visibility", 'private');
                $this->info("✓ Connection verified for [{$targetDisk}] (visibility={$configuredVisibility}, root_objects=".count($rootEntries).').');

                return self::SUCCESS;
            } catch (\Throwable $e) {
                $this->error("Connection check failed for [{$targetDisk}]: ".$e->getMessage());

                return self::FAILURE;
            }
        }

        $sourceDisks = $targetDisk === 'local' ? ['public'] : ['local', 'public'];
        /** @var array<string, array{relative_path: string, sources: list<string>}> $filesByPath */
        $filesByPath = [];
        $excludedLogosCount = 0;
        $totalSourceFiles = 0;

        foreach ($sourceDisks as $sourceDisk) {
            try {
                $allFiles = Storage::disk($sourceDisk)->allFiles();
            } catch (\Throwable $e) {
                $this->warn("Skipping unreadable source disk [{$sourceDisk}]: ".$e->getMessage());

                continue;
            }

            sort($allFiles);

            foreach ($allFiles as $rawPath) {
                $relativePath = str_replace('\\', '/', ltrim((string) $rawPath, '\\/'));
                if ($relativePath === '' || str_starts_with($relativePath, 'livewire-tmp/')) {
                    continue;
                }

                $baseName = strtolower(basename($relativePath));
                if (in_array($baseName, self::IGNORED_FILENAMES, true)) {
                    continue;
                }

                if ($targetDisk === 'local' && str_starts_with($relativePath, 'logos/')) {
                    $excludedLogosCount++;

                    continue;
                }

                $totalSourceFiles++;
                if (! isset($filesByPath[$relativePath])) {
                    $filesByPath[$relativePath] = [
                        'relative_path' => $relativePath,
                        'sources' => [],
                    ];
                }

                if (! in_array($sourceDisk, $filesByPath[$relativePath]['sources'], true)) {
                    $filesByPath[$relativePath]['sources'][] = $sourceDisk;
                }
            }
        }

        $filesToMigrate = array_values($filesByPath);
        $totalUniquePaths = count($filesToMigrate);
        $totalScanned = $totalSourceFiles + $excludedLogosCount;

        if ($totalUniquePaths === 0) {
            $this->info('No confidential files found requiring migration.');
            $this->renderSummaryTable($totalScanned, $excludedLogosCount, 0, 0, 0, 0, 0, $isDryRun);

            return self::SUCCESS;
        }

        $this->info("Discovered {$totalScanned} file(s) across {$totalUniquePaths} unique path(s) ({$excludedLogosCount} excluded public logo(s)).\n");

        $uploadedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;
        $totalBytes = 0;
        $verifiedSourceEntries = [];

        $bar = $this->output->createProgressBar($totalUniquePaths);
        $bar->start();

        foreach ($filesToMigrate as $entry) {
            $sources = $entry['sources'];
            $primarySourceDisk = $sources[0];
            $relativePath = $entry['relative_path'];

            try {
                // Compute SHA-256 and exact byte size across every source copy of this relative path.
                $sourceStatsByDisk = [];
                $sourceReadFailed = false;
                foreach ($sources as $srcDisk) {
                    $stats = $this->computeDiskChecksum($srcDisk, $relativePath);
                    if ($stats === null) {
                        $sourceReadFailed = true;
                        $this->error("\nUnable to read source stream for [{$srcDisk}:{$relativePath}].");

                        break;
                    }
                    $sourceStatsByDisk[$srcDisk] = $stats;
                }

                if ($sourceReadFailed) {
                    $failedCount++;
                    $bar->advance();

                    continue;
                }

                $sourceStats = $sourceStatsByDisk[$primarySourceDisk];
                $hasSourceConflict = false;
                foreach ($sourceStatsByDisk as $srcDisk => $candidateStats) {
                    if (
                        $candidateStats['size'] !== $sourceStats['size']
                        || $candidateStats['sha256'] !== $sourceStats['sha256']
                    ) {
                        $hasSourceConflict = true;
                        $this->error(
                            "\nDuplicate source conflict for [{$relativePath}] between [{$primarySourceDisk}] "
                            ."(size={$sourceStats['size']}, sha256={$sourceStats['sha256']}) and [{$srcDisk}] "
                            ."(size={$candidateStats['size']}, sha256={$candidateStats['sha256']}). Source preserved."
                        );

                        break;
                    }
                }

                if ($hasSourceConflict) {
                    $failedCount++;
                    $bar->advance();

                    continue;
                }

                if (Storage::disk($targetDisk)->exists($relativePath)) {
                    $destStats = $this->computeDiskChecksum($targetDisk, $relativePath);

                    if (
                        $destStats !== null
                        && $destStats['sha256'] === $sourceStats['sha256']
                        && $destStats['size'] === $sourceStats['size']
                    ) {
                        $skippedCount++;
                        foreach ($sources as $srcDisk) {
                            $verifiedSourceEntries[] = ['disk' => $srcDisk, 'path' => $relativePath];
                        }
                    } else {
                        $failedCount++;
                        $this->error("\nChecksum mismatch on existing destination [{$targetDisk}:{$relativePath}]. Source preserved.");
                    }

                    $bar->advance();

                    continue;
                }

                if ($isDryRun) {
                    $uploadedCount++;
                    $totalBytes += $sourceStats['size'];
                    $bar->advance();

                    continue;
                }

                // Private bucket visibility enforced uniformly; logos serve securely via GET /tenants/{tenant}/logo
                $visibility = 'private';

                $stream = Storage::disk($primarySourceDisk)->readStream($relativePath);
                if (! is_resource($stream)) {
                    $failedCount++;
                    $this->error("\nFailed to open read stream for [{$primarySourceDisk}:{$relativePath}].");
                    $bar->advance();

                    continue;
                }

                $written = false;
                try {
                    $written = (bool) Storage::disk($targetDisk)->put($relativePath, $stream, [
                        'visibility' => $visibility,
                    ]);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                if (! $written) {
                    $failedCount++;
                    $this->error("\nFailed to write [{$relativePath}] to [{$targetDisk}].");
                    $bar->advance();

                    continue;
                }

                $destStats = $this->computeDiskChecksum($targetDisk, $relativePath);
                if (
                    $destStats === null
                    || $destStats['sha256'] !== $sourceStats['sha256']
                    || $destStats['size'] !== $sourceStats['size']
                ) {
                    $failedCount++;
                    $this->error("\nPost-copy SHA-256 verification failed for [{$relativePath}] on [{$targetDisk}]. Source preserved.");
                    $bar->advance();

                    continue;
                }

                $uploadedCount++;
                $totalBytes += $sourceStats['size'];
                foreach ($sources as $srcDisk) {
                    $verifiedSourceEntries[] = ['disk' => $srcDisk, 'path' => $relativePath];
                }
            } catch (\Throwable $e) {
                $failedCount++;
                $this->error("\nError migrating [{$relativePath}]: ".$e->getMessage());
            }

            $bar->advance();
        }

        $bar->finish();
        $this->line("\n");

        // Two-phase cleanup: delete source files ONLY after every eligible file has passed verification.
        $removedCount = 0;
        if (! $isDryRun && $cleanup) {
            if ($failedCount === 0) {
                foreach ($verifiedSourceEntries as $verified) {
                    try {
                        if (Storage::disk($verified['disk'])->delete($verified['path'])) {
                            $removedCount++;
                        } else {
                            $failedCount++;
                            $this->error("Failed to remove verified source file [{$verified['disk']}:{$verified['path']}].");
                        }
                    } catch (\Throwable $e) {
                        $failedCount++;
                        $this->error("Error removing verified source file [{$verified['disk']}:{$verified['path']}]: ".$e->getMessage());
                    }
                }
            } else {
                $this->warn("Cleanup aborted: {$failedCount} file(s) failed verification. Zero source files were deleted.");
            }
        }

        $this->renderSummaryTable(
            $totalScanned,
            $excludedLogosCount,
            $uploadedCount,
            $skippedCount,
            $failedCount,
            $removedCount,
            $totalBytes,
            $isDryRun
        );

        if ($failedCount > 0) {
            $this->warn("Migration finished with {$failedCount} failure(s). Source files were not deleted.");

            return self::FAILURE;
        }

        $this->info("✓ Migration process completed successfully on [{$targetDisk}] with verified SHA-256 integrity.");

        return self::SUCCESS;
    }

    private function resolveTargetDisk(): string
    {
        $explicit = $this->option('target-disk');
        if (is_string($explicit) && trim($explicit) !== '') {
            return strtolower(trim($explicit));
        }

        $default = strtolower((string) config('filesystems.default', 'local'));

        return match ($default) {
            'b2' => 'b2',
            's3' => 's3',
            default => 'local',
        };
    }

    private function isCloudDisk(string $disk): bool
    {
        return in_array($disk, ['b2', 's3'], true);
    }

    /**
     * Stream-compute SHA-256 digest and exact byte size across local, fake, and S3/B2 disks.
     *
     * @return array{sha256: string, size: int}|null
     */
    private function computeDiskChecksum(string $disk, string $path): ?array
    {
        $stream = Storage::disk($disk)->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }

        $ctx = hash_init('sha256');
        $bytes = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    return null;
                }

                if ($chunk !== '') {
                    hash_update($ctx, $chunk);
                    $bytes += strlen($chunk);
                }
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [
            'sha256' => hash_final($ctx),
            'size' => $bytes,
        ];
    }

    private function renderSummaryTable(
        int $totalScanned,
        int $excludedLogosCount,
        int $uploadedCount,
        int $skippedCount,
        int $failedCount,
        int $removedCount,
        int $totalBytes,
        bool $isDryRun
    ): void {
        $formattedBytes = number_format($totalBytes / (1024 * 1024), 2).' MB';

        $this->table(
            ['Metric', 'Value'],
            [
                ['Total Files Scanned', $totalScanned],
                ['Excluded Public Logos', $excludedLogosCount],
                [$isDryRun ? 'Files To Migrate' : 'Migrated & Verified (SHA-256)', $uploadedCount." ({$formattedBytes})"],
                ['Already Verified (Skipped)', $skippedCount],
                ['Checksum / Transfer Failures', $failedCount],
                ['Source Files Removed', $removedCount],
            ]
        );
    }
}
