<?php

namespace Hooey\SiteTranslate\Controller;

use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use Hooey\SiteTranslate\LibreUrl;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Translation proxy: browser -> this server -> Google Translate.
 * Visitors never connect to Google directly.
 * English goes through Google with term protection (site-configured
 * proper names are never translated); Traditional Chinese is
 * converted locally with
 * OpenCC (s2twp) and never leaves the server. Results are cached in
 * SQLite under storage/translate-cache (same location as the former
 * public/translate-api.php, so the existing cache is reused as-is).
 *
 * Abuse/perf guards: one request gets a 2-second total budget
 * (whatever is translated by then is returned, the rest falls back
 * to the original text and the browser retries later), each engine
 * call is capped at 1.5s and by the remaining budget, at most 8
 * translation requests run concurrently, per-IP rate limiting is
 * atomic under a file lock, rate-limit files are cleaned up hourly
 * and the SQLite cache is capped (oldest rows evicted). Text that
 * looks like it carries a phone number / flat number / ID / email
 * is never sent to an external engine (a loopback LibreTranslate
 * may still translate it, and it is never cached).
 */
class TranslateController implements RequestHandlerInterface
{
    /** Total wall-clock budget for one request, seconds. */
    private const BUDGET = 2.0;
    /** Per-engine-call timeout cap, seconds. */
    private const ENGINE_TIMEOUT = 1.5;
    /** Max concurrent translation requests (worker protection). */
    private const MAX_CONCURRENT = 8;
    /** Cache caps: evict oldest beyond these. */
    private const CACHE_MAX_ROWS = 50000;
    private const CACHE_KEEP_ROWS = 40000;
    private const CACHE_MAX_BYTES = 200 * 1024 * 1024;

    /** True while the background warm command runs: longer per-call
     *  timeout, and failures are not re-queued. */
    private bool $warming = false;

    public function __construct(private Paths $paths, private SettingsRepositoryInterface $settings)
    {
    }

    /**
     * Background cache pre-warm (cron, site-translate:warm): translate
     * queued strings with a generous budget so the next visitor hits
     * the cache instead of waiting on an engine.
     */
    public function warm(array $texts, string $target): void
    {
        $cacheDir = $this->paths->storage . '/translate-cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $this->warming = true;
        try {
            $this->translate($texts, $target, $cacheDir, microtime(true) + 55.0);
        } finally {
            $this->warming = false;
        }
    }

    /** Queue untranslated strings for the background warm cron. */
    private function queueWarm(array $texts, string $target, string $cacheDir): void
    {
        if ($this->warming || !$texts) {
            return;
        }
        $file = $cacheDir . '/warm-queue.jsonl';
        if (@filesize($file) > 5 * 1024 * 1024) {
            return;
        }
        $lines = '';
        foreach ($texts as $t) {
            if (!self::isSensitive($t)) {
                $lines .= json_encode(['t' => $t, 'target' => $target], JSON_UNESCAPED_UNICODE) . "\n";
            }
        }
        if ($lines !== '') {
            @file_put_contents($file, $lines, FILE_APPEND | LOCK_EX);
        }
    }

    /** Proper names that must never be translated, from site settings
     *  (comma-separated, stored in the database, not in this repo). */
    private function protectedTerms(): array
    {
        $raw = (string) $this->settings->get('leungking-site-translate.protected_terms', '');
        $terms = array_values(array_filter(array_map('trim', preg_split('/[,，]/u', $raw))));
        usort($terms, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return $terms;
    }

    /**
     * Text carrying personal identifiers must not leave the server:
     * mainland mobile, resident ID, email, or a building/unit/flat
     * number pattern.
     */
    public static function isSensitive(string $t): bool
    {
        return (bool) (
            preg_match('/(?<!\d)1[3-9](?:[ -]?\d){9}(?!\d)/', $t)
            || preg_match('/(?<!\d)\d{17}[\dXx](?!\d)/', $t)
            || preg_match('/[\w.+-]+@[\w-]+\.[\w.]{2,}/', $t)
            || preg_match('/\d+\s*栋[^，。；\n]{0,16}单元/u', $t)
            || preg_match('/单元\s*\d{3,4}\s*室/u', $t)
            || preg_match('/\d+\s*栋\s*\d{3,4}\s*室/u', $t)
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $deadline = microtime(true) + self::BUDGET;
        $input = $request->getParsedBody() ?: [];
        $target = $input['target'] ?? '';
        $texts = $input['texts'] ?? null;
        if (!in_array($target, ['en', 'zh-TW'], true) || !is_array($texts)) {
            return new JsonResponse(['error' => 'params'], 400);
        }
        if (count($texts) > 120) {
            return new JsonResponse(['error' => 'too many'], 400);
        }
        $total = 0;
        foreach ($texts as $t) {
            if (!is_string($t) || mb_strlen($t) > 2000) {
                return new JsonResponse(['error' => 'text'], 400);
            }
            $total += mb_strlen($t);
        }
        if ($total > 20000) {
            return new JsonResponse(['error' => 'too long'], 400);
        }

        $cacheDir = $this->paths->storage . '/translate-cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $this->cleanupRateFiles($cacheDir);

        // Rate limit: 90 requests / minute / IP, atomic under flock
        // so parallel requests cannot slip past the counter.
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? 'unknown';
        if (!$this->rateLimitOk($cacheDir, (string) $ip)) {
            return new JsonResponse(['error' => 'rate'], 429);
        }

        // Concurrency cap: guests must not occupy every PHP worker
        // with slow upstream calls.
        $slot = $this->acquireSlot($cacheDir);
        if ($slot === null) {
            return new JsonResponse(['error' => 'busy'], 429);
        }
        try {
            return $this->translate($texts, $target, $cacheDir, $deadline);
        } finally {
            $this->releaseSlot($cacheDir, $slot);
        }
    }

    private function translate(array $texts, string $target, string $cacheDir, float $deadline): ResponseInterface
    {
        $now = time();
        $db = new \PDO('sqlite:' . $cacheDir . '/cache.sqlite');
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec('PRAGMA synchronous=NORMAL');
        $db->exec('CREATE TABLE IF NOT EXISTS translations (hash TEXT, target TEXT, source TEXT, translated TEXT, created INTEGER, PRIMARY KEY (hash, target))');
        $db->exec('CREATE INDEX IF NOT EXISTS translations_created ON translations (created)');

        $results = array_fill(0, count($texts), null);
        $missing = [];
        $sel = $db->prepare('SELECT translated FROM translations WHERE hash = ? AND target = ?');
        foreach ($texts as $i => $t) {
            $trim = trim($t);
            if ($trim === '' || !preg_match('/\p{Han}/u', $trim)) {
                $results[$i] = $t;
                continue;
            }
            $sel->execute([hash('sha256', $trim), $target]);
            $hit = $sel->fetchColumn();
            $sel->closeCursor();
            if ($hit !== false) {
                $results[$i] = $hit;
            } else {
                $missing[$i] = $trim;
            }
        }

        if ($missing) {
            $uniq = [];
            foreach ($missing as $i => $t) {
                $uniq[$t][] = $i;
            }
            $ins = $db->prepare('INSERT OR REPLACE INTO translations (hash, target, source, translated, created) VALUES (?, ?, ?, ?, ?)');
            $save = function ($t, $translated) use ($ins, $target, $now) {
                // Sensitive source text is never stored in the cache.
                if (self::isSensitive($t)) {
                    return;
                }
                for ($try = 0; $try < 5; $try++) {
                    try {
                        $ins->execute([hash('sha256', $t), $target, $t, $translated, $now]);
                        break;
                    } catch (\PDOException $e) {
                        if ($try === 4) break;
                        usleep(200000);
                    }
                }
            };

            if ($target === 'zh-TW') {
                // Local OpenCC conversion; nothing leaves the server.
                // One process for the whole batch, not one per string.
                $converted = $this->openccBatch(array_keys($uniq), $deadline);
                foreach (array_keys($uniq) as $t) {
                    $translated = $converted[$t] ?? null;
                    if ($translated === null || $translated === '') {
                        $translated = $t;
                    } else {
                        $save($t, $translated);
                    }
                    foreach ($uniq[$t] as $i) {
                        $results[$i] = $translated;
                    }
                }
            } else {
                $this->translateEnglish(array_keys($uniq), $uniq, $results, $save, $deadline);
            }
            // Whatever is still original text (budget spent / engine
            // down) is returned as-is now and pre-warmed in the
            // background, so a later visit reads it from cache.
            $untranslated = [];
            foreach ($uniq as $t => $idxs) {
                if (($results[$idxs[0]] ?? null) === (string) $t) {
                    $untranslated[] = (string) $t;
                }
            }
            $this->queueWarm($untranslated, $target, $cacheDir);
            $this->pruneCache($db, $cacheDir);
        }

        return new JsonResponse(['translations' => $results]);
    }

    /** Atomic per-IP sliding-window rate limit (90/min). */
    private function rateLimitOk(string $cacheDir, string $ip): bool
    {
        $file = $cacheDir . '/rl-' . hash('sha256', $ip) . '.json';
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            return true; // cannot track: do not break translation
        }
        try {
            flock($fh, LOCK_EX);
            $now = time();
            $rl = json_decode((string) stream_get_contents($fh), true) ?: [];
            $rl = array_values(array_filter(is_array($rl) ? $rl : [], fn ($ts) => is_numeric($ts) && $ts > $now - 60));
            if (count($rl) >= 90) {
                return false;
            }
            $rl[] = $now;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($rl));
            fflush($fh);
            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Delete stale rate-limit files at most once an hour. */
    private function cleanupRateFiles(string $cacheDir): void
    {
        $marker = $cacheDir . '/rl-cleanup.touch';
        $mtime = @filemtime($marker);
        if ($mtime !== false && $mtime > time() - 3600) {
            return;
        }
        @touch($marker); // claim first; a race just double-cleans
        foreach (glob($cacheDir . '/rl-*.json') ?: [] as $f) {
            if (@filemtime($f) < time() - 3600) {
                @unlink($f);
            }
        }
    }

    /**
     * Global concurrency slot, tracked in a flock-guarded JSON file.
     * Entries expire after 30s so a killed worker cannot leak a slot.
     *
     * @return string|null slot token, or null when full
     */
    private function acquireSlot(string $cacheDir): ?string
    {
        $file = $cacheDir . '/active.json';
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            return 'untracked';
        }
        try {
            flock($fh, LOCK_EX);
            $now = time();
            $active = json_decode((string) stream_get_contents($fh), true) ?: [];
            $active = array_values(array_filter(
                is_array($active) ? $active : [],
                fn ($e) => is_array($e) && ($e[1] ?? 0) > $now
            ));
            if (count($active) >= self::MAX_CONCURRENT) {
                $this->writeJsonLocked($fh, $active);
                return null;
            }
            $token = bin2hex(random_bytes(8));
            $active[] = [$token, $now + 30];
            $this->writeJsonLocked($fh, $active);
            return $token;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function releaseSlot(string $cacheDir, string $token): void
    {
        if ($token === 'untracked') {
            return;
        }
        $fh = @fopen($cacheDir . '/active.json', 'c+');
        if (!$fh) {
            return;
        }
        try {
            flock($fh, LOCK_EX);
            $now = time();
            $active = json_decode((string) stream_get_contents($fh), true) ?: [];
            $active = array_values(array_filter(
                is_array($active) ? $active : [],
                fn ($e) => is_array($e) && ($e[1] ?? 0) > $now && ($e[0] ?? '') !== $token
            ));
            $this->writeJsonLocked($fh, $active);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function writeJsonLocked($fh, array $data): void
    {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($data));
        fflush($fh);
    }

    /**
     * Cap the cache: checked at most every 10 minutes (marker file),
     * evicts oldest rows when row count or file size exceeds the cap.
     */
    private function pruneCache(\PDO $db, string $cacheDir): void
    {
        $marker = $cacheDir . '/prune.touch';
        $mtime = @filemtime($marker);
        if ($mtime !== false && $mtime > time() - 600) {
            return;
        }
        @touch($marker);
        try {
            $rows = (int) $db->query('SELECT COUNT(*) FROM translations')->fetchColumn();
            $bytes = (int) @filesize($cacheDir . '/cache.sqlite');
            if ($rows <= self::CACHE_MAX_ROWS && $bytes <= self::CACHE_MAX_BYTES) {
                return;
            }
            $excess = max($rows - self::CACHE_KEEP_ROWS, 0);
            if ($bytes > self::CACHE_MAX_BYTES) {
                // Size-driven: drop the oldest quarter as well.
                $excess = max($excess, (int) ($rows * 0.25));
            }
            if ($excess > 0) {
                $stmt = $db->prepare(
                    'DELETE FROM translations WHERE rowid IN '
                    . '(SELECT rowid FROM translations ORDER BY created ASC LIMIT ?)'
                );
                $stmt->execute([$excess]);
                $db->exec('PRAGMA incremental_vacuum');
            }
        } catch (\Throwable $e) {
            // Pruning must never break translation.
        }
    }

    /** Seconds left for an engine call, capped; <=0 means skip. */
    private function timeout(float $deadline): float
    {
        return min($this->warming ? 10.0 : self::ENGINE_TIMEOUT, $deadline - microtime(true));
    }

    /**
     * Batch OpenCC (s2twp): one process for all strings,
     * delimiter-joined and verified by segment count; falls back
     * to per-string conversion on mismatch. Bounded by deadline.
     *
     * @param string[] $texts
     * @return array<string, string|null>
     */
    private function openccBatch(array $texts, float $deadline): array
    {
        if (count($texts) === 1) {
            return [$texts[0] => $this->runOpencc($texts[0], $deadline)];
        }
        $joined = implode("\n@@@\n", $texts);
        $out = $this->runOpencc($joined, $deadline);
        if ($out !== null) {
            $parts = array_map('trim', explode('@@@', $out));
            if (count($parts) === count($texts) && !in_array('', $parts, true)) {
                return array_combine($texts, $parts);
            }
        }
        $result = [];
        foreach ($texts as $t) {
            if (microtime(true) >= $deadline) {
                $result[$t] = null;
                continue;
            }
            $result[$t] = $this->runOpencc($t, $deadline);
        }
        return $result;
    }

    private function runOpencc(string $text, float $deadline): ?string
    {
        $proc = @proc_open(
            ['opencc', '-c', 's2twp.json'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            return null;
        }
        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $in = $text;
        $out = '';
        $inOpen = true;
        while (true) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                proc_terminate($proc);
                foreach ($pipes as $p) {
                    if (is_resource($p)) fclose($p);
                }
                proc_close($proc);
                return null;
            }
            $read = [$pipes[1], $pipes[2]];
            $write = $inOpen ? [$pipes[0]] : [];
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, (int) (min($remaining, 0.5) * 1000000));
            if ($ready === false) {
                break;
            }
            foreach ($write as $w) {
                $written = @fwrite($w, $in);
                if ($written === false || $written === 0) {
                    fclose($pipes[0]);
                    $inOpen = false;
                } else {
                    $in = substr($in, $written);
                    if ($in === '') {
                        fclose($pipes[0]);
                        $inOpen = false;
                    }
                }
            }
            foreach ($read as $r) {
                $chunk = stream_get_contents($r);
                if ($r === $pipes[1] && $chunk !== false) {
                    $out .= $chunk;
                }
            }
            if (!$inOpen && feof($pipes[1])) {
                break;
            }
        }
        foreach ($pipes as $p) {
            if (is_resource($p)) fclose($p);
        }
        proc_close($proc);
        $out = trim($out);
        return $out === '' ? null : $out;
    }

    /**
     * English via the configured engines, with proper names protected
     * by placeholders (longest first). If a placeholder does not
     * survive the round trip, the string is returned untranslated
     * and not cached, so a mangled term is never shown or stored.
     * Everything is bounded by the request deadline: strings not
     * reached in time fall back to the original (browser retries).
     */
    private function translateEnglish(array $pending, array $uniq, array &$results, callable $save, float $deadline): void
    {
        $terms = $this->protectedTerms();
        $placeholders = array_map(fn ($i) => 'ZZTERM'.$i.'ZZ', array_keys($terms));
        $protect = fn ($t) => $terms ? str_replace($terms, $placeholders, $t) : $t;
        $restore = function ($t) use ($terms) {
            foreach ($terms as $i => $term) {
                $t = preg_replace('/ZZ\s*TERM\s*'.$i.'\s*ZZ/i', $term, $t);
            }
            return $t;
        };
        $intact = function ($orig, $translated) use ($terms) {
            foreach ($terms as $term) {
                if (str_contains($orig, $term) && !str_contains($translated, $term)) return false;
            }
            return true;
        };

        $google = function ($q) use ($deadline) {
            $timeout = $this->timeout($deadline);
            if ($timeout < 0.25) return null;
            $url = 'https://translate.googleapis.com/translate_a/single?client=at&sl=zh-CN&tl=en&dt=t&q=' . urlencode($q);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
                CURLOPT_CONNECTTIMEOUT_MS => (int) (min(3.0, $timeout) * 1000),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($code !== 200 || !$body) return null;
            $data = json_decode($body, true);
            if (!isset($data[0]) || !is_array($data[0])) return null;
            $out = '';
            foreach ($data[0] as $seg) {
                if (isset($seg[0])) $out .= $seg[0];
            }
            return $out !== '' ? $out : null;
        };

        // Join many strings into ONE upstream request (delimiter-separated),
        // verified by segment count; fall back to per-string on mismatch.
        // This cuts upstream requests ~30x vs one-per-string (429-safe).
        $chunks = [];
        $cur = [];
        $curLen = 0;
        foreach ($pending as $t) {
            if ($cur && (count($cur) >= 30 || $curLen + mb_strlen($t) > 1500)) {
                $chunks[] = $cur;
                $cur = [];
                $curLen = 0;
            }
            $cur[] = $t;
            $curLen += mb_strlen($t) + 5;
        }
        if ($cur) $chunks[] = $cur;

        // Engines are individually switchable and ordered by the
        // admin priority settings (smaller first; default Google >
        // LibreTranslate > MyMemory, Google + MyMemory on).
        // Each enabled engine fills whatever strings are still
        // missing; protected terms / intact checks apply to all.
        $setting = fn ($k) => trim((string) ($this->settings->get('leungking-site-translate.' . $k) ?? ''));
        $enabled = function ($id, $configured) use ($setting) {
            $v = $setting($id . '_enabled');
            if ($v === '') return $configured; // never saved: legacy behaviour
            return $v === '1';
        };
        $priority = function ($id, $default) use ($setting) {
            $n = (int) $setting($id . '_priority');
            return ($n >= 1 && $n <= 3) ? $n : $default;
        };

        $libreUrl = $setting('libretranslate_url');
        $libreLocal = $libreUrl !== '' && LibreUrl::isLoopback($libreUrl);
        $libre = function ($t) use ($protect, $restore, $setting, $libreUrl, $deadline) {
            if ($libreUrl === '' || LibreUrl::validate($libreUrl) !== null) return null;
            $timeout = $this->timeout($deadline);
            if ($timeout < 0.25) return null;
            $payload = ['q' => $protect($t), 'source' => 'zh', 'target' => 'en', 'format' => 'text'];
            $key = $setting('libretranslate_key');
            if ($key !== '') $payload['api_key'] = $key;
            $ch = curl_init(rtrim($libreUrl, '/') . '/translate');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
                CURLOPT_CONNECTTIMEOUT_MS => (int) (min(3.0, $timeout) * 1000),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($payload),
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            $data = $code === 200 && $body ? json_decode($body, true) : null;
            return !empty($data['translatedText'])
                ? $restore(trim($data['translatedText'])) : null;
        };

        // MyMemory caps one request at 500 bytes. Longer strings are
        // split at sentence/clause boundaries into <=450-byte pieces,
        // translated piece by piece and rejoined — never skipped.
        // Any piece failing fails the whole string (next engine /
        // original), so a half-translated string is never shown.
        $splitForMyMemory = function ($s) {
            $max = 450;
            $parts = [];
            while (strlen($s) > $max) {
                $cut = $max;
                while ($cut > 0 && (ord($s[$cut]) & 0xC0) === 0x80) $cut--; // UTF-8 boundary
                $prefix = substr($s, 0, $cut);
                // Prefer the last sentence break, then clause break,
                // as long as the piece is not tiny.
                $best = 0;
                foreach (["。", "！", "？", "；", "…", "\n"] as $sep) {
                    $p = strrpos($prefix, $sep);
                    if ($p !== false) $best = max($best, $p + strlen($sep));
                }
                if ($best < 200) {
                    foreach (["，", "、", "：", " "] as $sep) {
                        $p = strrpos($prefix, $sep);
                        if ($p !== false) $best = max($best, $p + strlen($sep));
                    }
                }
                if ($best >= 100) $cut = $best;
                // Never cut inside a protected-term placeholder.
                if (preg_match_all('/ZZTERM\d+ZZ/', substr($s, 0, $cut + 16), $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [$ph, $off]) {
                        if ($off < $cut && $off + strlen($ph) > $cut) $cut = $off;
                    }
                }
                $piece = trim(substr($s, 0, $cut));
                if ($piece !== '') $parts[] = $piece;
                $s = ltrim(substr($s, $cut));
            }
            if (trim($s) !== '') $parts[] = trim($s);
            return $parts;
        };

        $mymemoryOne = function ($q) use ($setting, $deadline) {
            $timeout = $this->timeout($deadline);
            if ($timeout < 0.25) return null;
            $url = 'https://api.mymemory.translated.net/get?q=' . urlencode($q) . '&langpair=zh-CN|en';
            $email = $setting('mymemory_email');
            if ($email !== '') $url .= '&de=' . urlencode($email);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
                CURLOPT_CONNECTTIMEOUT_MS => (int) (min(3.0, $timeout) * 1000),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            $data = $code === 200 && $body ? json_decode($body, true) : null;
            $text = $data['responseData']['translatedText'] ?? null;
            if ($text && (string) ($data['responseStatus'] ?? '') === '200'
                && empty($data['quotaFinished'])
                && !preg_match('/MYMEMORY WARNING|INVALID|QUERY LENGTH LIMIT/i', $text)) {
                return trim($text);
            }
            return null;
        };

        $mymemory = function ($t) use ($protect, $restore, $splitForMyMemory, $mymemoryOne, $deadline) {
            $pieces = $splitForMyMemory($protect($t));
            if (!$pieces) return null;
            $out = [];
            foreach ($pieces as $piece) {
                if (microtime(true) >= $deadline) return null;
                $translated = $mymemoryOne($piece);
                if ($translated === null || $translated === '') return null;
                $out[] = $translated;
            }
            $joined = implode(' ', $out);
            $joined = preg_replace('/\s+([,.!?;:])/', '$1', $joined);
            return $restore(trim($joined));
        };

        // Google keeps its joined-batch fast path (~30x fewer
        // upstream requests); other engines run per string.
        $googleBatch = function (array $chunk) use ($google, $protect, $restore, $deadline) {
            if (count($chunk) === 1) {
                $out = $google($protect($chunk[0]));
                return $out === null ? [] : [$chunk[0] => $restore(trim($out))];
            }
            $joined = $google(implode("\n@@@\n", array_map($protect, $chunk)));
            if ($joined === null) return [];
            $parts = array_map(fn ($p) => $restore(trim($p)), explode('@@@', $joined));
            if (count($parts) !== count($chunk) || in_array('', $parts, true)) {
                // Segment mismatch: per-string Google instead,
                // still inside the request budget.
                $map = [];
                foreach ($chunk as $t) {
                    if (microtime(true) >= $deadline) break;
                    $out = $google($protect($t));
                    if ($out !== null) $map[$t] = $restore(trim($out));
                }
                return $map;
            }
            return array_combine($chunk, $parts);
        };

        // 'local' engines may receive sensitive text (it never
        // leaves this machine); external engines never do.
        $engines = [
            ['id' => 'google', 'prio' => $priority('google', 1), 'local' => false,
             'on' => $enabled('google', true), 'batch' => $googleBatch, 'one' => null],
            ['id' => 'libretranslate', 'prio' => $priority('libretranslate', 2), 'local' => $libreLocal,
             'on' => $enabled('libretranslate', $libreUrl !== ''), 'batch' => null, 'one' => $libre],
            ['id' => 'mymemory', 'prio' => $priority('mymemory', 3), 'local' => false,
             'on' => $enabled('mymemory', true), 'batch' => null, 'one' => $mymemory],
        ];
        // Stable sort by priority; ties keep the default order above.
        usort($engines, fn ($a, $b) => $a['prio'] <=> $b['prio']);

        foreach ($chunks as $chunk) {
            $remaining = $chunk;
            foreach ($engines as $engine) {
                if (!$remaining) break;
                if (!$engine['on']) continue;
                if (microtime(true) >= $deadline) break;
                $eligible = $engine['local']
                    ? $remaining
                    : array_values(array_filter($remaining, fn ($t) => !self::isSensitive($t)));
                if (!$eligible) continue;
                $got = [];
                if ($engine['batch']) {
                    $got = ($engine['batch'])($eligible);
                } else {
                    foreach ($eligible as $t) {
                        if (microtime(true) >= $deadline) break;
                        $out = ($engine['one'])($t);
                        if ($out !== null && $out !== '') $got[$t] = $out;
                    }
                }
                $next = [];
                foreach ($remaining as $t) {
                    if (isset($got[$t]) && $got[$t] !== '' && $intact($t, $got[$t])) {
                        $save($t, $got[$t]);
                        foreach ($uniq[$t] as $i) $results[$i] = $got[$t];
                    } else {
                        $next[] = $t;
                    }
                }
                $remaining = $next;
            }
            foreach ($remaining as $t) {
                // No engine produced it (or budget ran out):
                // original, not cached.
                foreach ($uniq[$t] as $i) $results[$i] = $t;
            }
        }
    }
}
