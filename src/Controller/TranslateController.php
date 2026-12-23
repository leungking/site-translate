<?php

namespace Hooey\SiteTranslate\Controller;

use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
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
 */
class TranslateController implements RequestHandlerInterface
{
    public function __construct(private Paths $paths, private SettingsRepositoryInterface $settings)
    {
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

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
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

        // Rate limit: 90 requests / minute / IP.
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? 'unknown';
        $rlFile = $cacheDir . '/rl-' . hash('sha256', $ip) . '.json';
        $now = time();
        $rl = @json_decode(@file_get_contents($rlFile), true) ?: [];
        $rl = array_values(array_filter($rl, fn ($ts) => $ts > $now - 60));
        if (count($rl) >= 90) {
            return new JsonResponse(['error' => 'rate'], 429);
        }
        $rl[] = $now;
        @file_put_contents($rlFile, json_encode($rl), LOCK_EX);

        $db = new \PDO('sqlite:' . $cacheDir . '/cache.sqlite');
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec('PRAGMA synchronous=NORMAL');
        $db->exec('CREATE TABLE IF NOT EXISTS translations (hash TEXT, target TEXT, source TEXT, translated TEXT, created INTEGER, PRIMARY KEY (hash, target))');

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
                foreach (array_keys($uniq) as $t) {
                    $translated = $this->opencc($t);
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
                $this->translateEnglish(array_keys($uniq), $uniq, $results, $save);
            }
        }

        return new JsonResponse(['translations' => $results]);
    }

    private function opencc(string $text): ?string
    {
        $proc = @proc_open(
            ['opencc', '-c', 's2twp.json'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            return null;
        }
        fwrite($pipes[0], $text);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return $out === false ? null : trim($out);
    }

    /**
     * English via Google, with configured proper names protected by
     * placeholders (longest first). If a placeholder does not survive
     * the round trip, the string is returned untranslated and not
     * cached, so a mangled term is never shown or stored.
     */
    private function translateEnglish(array $pending, array $uniq, array &$results, callable $save): void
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

        $google = function ($q) {
            $url = 'https://translate.googleapis.com/translate_a/single?client=at&sl=zh-CN&tl=en&dt=t&q=' . urlencode($q);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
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

        foreach ($chunks as $chunk) {
            $done = false;
            if (count($chunk) > 1) {
                $joined = $google(implode("\n@@@\n", array_map($protect, $chunk)));
                if ($joined === null) {
                    // Upstream unavailable/rate-limited: return originals
                    // fast, do not hammer with per-string retries.
                    foreach ($chunk as $t) {
                        foreach ($uniq[$t] as $i) $results[$i] = $t;
                    }
                    $done = true;
                } else {
                    $parts = array_map(fn ($p) => $restore(trim($p)), explode('@@@', $joined));
                    if (count($parts) === count($chunk) && !in_array('', $parts, true)) {
                        foreach ($chunk as $k => $t) {
                            if ($intact($t, $parts[$k])) {
                                $save($t, $parts[$k]);
                                foreach ($uniq[$t] as $i) $results[$i] = $parts[$k];
                            } else {
                                foreach ($uniq[$t] as $i) $results[$i] = $t;
                            }
                        }
                        $done = true;
                    }
                }
            }
            if (!$done) {
                foreach ($chunk as $t) {
                    $translated = $google($protect($t));
                    if ($translated !== null) {
                        $translated = $restore(trim($translated));
                    }
                    if ($translated === null || $translated === '' || !$intact($t, $translated)) {
                        $translated = $t; // fallback: original, not cached
                    } else {
                        $save($t, $translated);
                    }
                    foreach ($uniq[$t] as $i) $results[$i] = $translated;
                }
            }
        }
    }
}
