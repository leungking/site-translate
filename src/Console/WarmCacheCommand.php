<?php

namespace Hooey\SiteTranslate\Console;

use Flarum\Foundation\Paths;
use Hooey\SiteTranslate\Controller\TranslateController;
use Illuminate\Console\Command;

/**
 * Background cache pre-warm, run by cron every minute: strings a
 * visitor request could not translate within its 2-second budget
 * were queued to storage/translate-cache/warm-queue.jsonl; this
 * translates them with a generous budget into the same SQLite
 * cache, so the next visit is served from cache instantly.
 */
class WarmCacheCommand extends Command
{
    protected $signature = 'site-translate:warm';
    protected $description = 'Pre-warm the translation cache from the queued untranslated strings';

    public function __construct(private Paths $paths, private TranslateController $controller)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $file = $this->paths->storage . '/translate-cache/warm-queue.jsonl';
        if (!is_file($file)) {
            return 0;
        }
        // Atomically claim the queue; new misses start a fresh file.
        $claimed = $file . '.processing-' . getmypid();
        if (!@rename($file, $claimed)) {
            return 0;
        }
        try {
            $byTarget = [];
            foreach (file($claimed, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $row = json_decode($line, true);
                if (is_array($row) && isset($row['t'], $row['target'])
                    && in_array($row['target'], ['en', 'zh-TW'], true) && is_string($row['t'])) {
                    $byTarget[$row['target']][$row['t']] = true; // dedupe
                }
            }
            foreach ($byTarget as $target => $set) {
                foreach (array_chunk(array_keys($set), 30) as $chunk) {
                    $this->controller->warm($chunk, $target);
                }
            }
        } finally {
            @unlink($claimed);
        }
        return 0;
    }
}
