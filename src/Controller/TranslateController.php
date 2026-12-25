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

        // Engines are individually switchable and ordered by the
        // admin priority settings (smaller first; default Google >
        // DeepL > LibreTranslate > MyMemory, Google + MyMemory on).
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
            return ($n >= 1 && $n <= 4) ? $n : $default;
        };

        $deepl = function ($t) use ($protect, $restore, $setting) {
            $key = $setting('deepl_key');
            if ($key === '') return null;
            $host = str_ends_with($key, ':fx') ? 'api-free.deepl.com' : 'api.deepl.com';
            $ch = curl_init('https://' . $host . '/v2/translate');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Authorization: DeepL-Auth-Key ' . $key, 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(['text' => [$protect($t)], 'source_lang' => 'ZH', 'target_lang' => 'EN']),
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            $data = $code === 200 && $body ? json_decode($body, true) : null;
            return !empty($data['translations'][0]['text'])
                ? $restore(trim($data['translations'][0]['text'])) : null;
        };

        $libre = function ($t) use ($protect, $restore, $setting) {
            $url = $setting('libretranslate_url');
            if ($url === '') return null;
            $payload = ['q' => $protect($t), 'source' => 'zh', 'target' => 'en', 'format' => 'text'];
            $key = $setting('libretranslate_key');
            if ($key !== '') $payload['api_key'] = $key;
            $ch = curl_init(rtrim($url, '/') . '/translate');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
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

        $mymemoryOne = function ($q) use ($setting) {
            $url = 'https://api.mymemory.translated.net/get?q=' . urlencode($q) . '&langpair=zh-CN|en';
            $email = $setting('mymemory_email');
            if ($email !== '') $url .= '&de=' . urlencode($email);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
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

        $mymemory = function ($t) use ($protect, $restore, $splitForMyMemory, $mymemoryOne) {
            $pieces = $splitForMyMemory($protect($t));
            if (!$pieces) return null;
            $out = [];
            foreach ($pieces as $piece) {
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
        $googleBatch = function (array $chunk) use ($google, $protect, $restore) {
            if (count($chunk) === 1) {
                $out = $google($protect($chunk[0]));
                return $out === null ? [] : [$chunk[0] => $restore(trim($out))];
            }
            $joined = $google(implode("\n@@@\n", array_map($protect, $chunk)));
            if ($joined === null) return [];
            $parts = array_map(fn ($p) => $restore(trim($p)), explode('@@@', $joined));
            if (count($parts) !== count($chunk) || in_array('', $parts, true)) {
                // Segment mismatch: per-string Google instead.
                $map = [];
                foreach ($chunk as $t) {
                    $out = $google($protect($t));
                    if ($out !== null) $map[$t] = $restore(trim($out));
                }
                return $map;
            }
            return array_combine($chunk, $parts);
        };

        $engines = [
            ['id' => 'google', 'prio' => $priority('google', 1),
             'on' => $enabled('google', true), 'batch' => $googleBatch, 'one' => null],
            ['id' => 'deepl', 'prio' => $priority('deepl', 2),
             'on' => $enabled('deepl', $setting('deepl_key') !== ''), 'batch' => null, 'one' => $deepl],
            ['id' => 'libretranslate', 'prio' => $priority('libretranslate', 3),
             'on' => $enabled('libretranslate', $setting('libretranslate_url') !== ''), 'batch' => null, 'one' => $libre],
            ['id' => 'mymemory', 'prio' => $priority('mymemory', 4),
             'on' => $enabled('mymemory', true), 'batch' => null, 'one' => $mymemory],
        ];
        // Stable sort by priority; ties keep the default order above.
        usort($engines, fn ($a, $b) => $a['prio'] <=> $b['prio']);

        foreach ($chunks as $chunk) {
            $remaining = $chunk;
            foreach ($engines as $engine) {
                if (!$remaining) break;
                if (!$engine['on']) continue;
                $got = [];
                if ($engine['batch']) {
                    $got = ($engine['batch'])($remaining);
                } else {
                    foreach ($remaining as $t) {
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
                // No engine produced it: original, not cached.
                foreach ($uniq[$t] as $i) $results[$i] = $t;
            }
        }
    }
}

