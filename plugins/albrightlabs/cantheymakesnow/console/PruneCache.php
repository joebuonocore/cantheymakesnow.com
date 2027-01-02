<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Illuminate\Console\Command;

/**
 * Daily: clear cache entries that have run out. Laravel's file cache only removes one when it's
 * asked for again, and a looked-up town's forecast (about 190 KB) rarely is, so they'd pile up
 * until the next deploy. Touches nothing that's still good, and does nothing on another driver.
 */
class PruneCache extends Command
{
    protected $signature = 'ctms:prune-cache {--path= : Another folder (tests)}';

    protected $description = 'Clear expired entries from the file cache';

    public function handle()
    {
        // (And the store a release doesn't empty: links' passes are in it for a week, /privacy says.)
        $paths = $this->option('path') ? [$this->option('path')] : array_column(array_filter([config('cache.default') === 'file' ? config('cache.stores.file') : null, config('cache.stores.kept')], fn ($s) => ($s['driver'] ?? '') === 'file'), 'path');
        $removed = 0;
        $files = new \AppendIterator();
        foreach (array_unique(array_filter($paths, 'is_dir')) as $path) {
            $files->append(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)));
        }
        foreach ($files as $file) {
            // The store's own files: a 40-letter name, starting with the ten digits of when it ends.
            if (!$file->isFile() || !preg_match('/^[0-9a-f]{40}$/', $file->getFilename())) {
                continue;
            }
            $ends = @file_get_contents($file->getPathname(), false, null, 0, 10);
            if (is_string($ends) && ctype_digit($ends) && strlen($ends) === 10 && (int) $ends < time() && @unlink($file->getPathname())) {
                $removed++;
            }
        }
        $this->info("Cleared {$removed} expired cache entries.");
        return 0;
    }
}
