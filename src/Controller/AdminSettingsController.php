<?php

namespace Hooey\SiteTranslate\Controller;

use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\PermissionDeniedException;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin settings for the translation fallback engines. Google is the
 * primary English engine; when it is unavailable the controller falls
 * back to DeepL (key), a self-hosted LibreTranslate (URL + optional
 * key) and MyMemory (optional contact email raises its daily quota).
 * Values live in the settings table only, never in this repo.
 */
class AdminSettingsController implements RequestHandlerInterface
{
    /** Request field => settings key. */
    private const FIELDS = [
        'google_enabled' => 'leungking-site-translate.google_enabled',
        'google_priority' => 'leungking-site-translate.google_priority',
        'deepl_enabled' => 'leungking-site-translate.deepl_enabled',
        'deepl_priority' => 'leungking-site-translate.deepl_priority',
        'deepl_key' => 'leungking-site-translate.deepl_key',
        'libretranslate_enabled' => 'leungking-site-translate.libretranslate_enabled',
        'libretranslate_priority' => 'leungking-site-translate.libretranslate_priority',
        'libretranslate_url' => 'leungking-site-translate.libretranslate_url',
        'libretranslate_key' => 'leungking-site-translate.libretranslate_key',
        'mymemory_enabled' => 'leungking-site-translate.mymemory_enabled',
        'mymemory_priority' => 'leungking-site-translate.mymemory_priority',
        'mymemory_email' => 'leungking-site-translate.mymemory_email',
        'protected_terms' => 'leungking-site-translate.protected_terms',
    ];

    /** Shown when a switch/priority was never saved: Google and
     *  MyMemory on; DeepL/LibreTranslate on only if already
     *  configured before switches existed. */
    private function defaults(): array
    {
        return [
            'google_enabled' => '1',
            'google_priority' => '1',
            'deepl_enabled' => trim((string) ($this->settings->get('leungking-site-translate.deepl_key') ?? '')) !== '' ? '1' : '0',
            'deepl_priority' => '2',
            'libretranslate_enabled' => trim((string) ($this->settings->get('leungking-site-translate.libretranslate_url') ?? '')) !== '' ? '1' : '0',
            'libretranslate_priority' => '3',
            'mymemory_enabled' => '1',
            'mymemory_priority' => '4',
        ];
    }

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        if ($actor->isGuest() || !$actor->isAdmin()) {
            throw new PermissionDeniedException();
        }

        $method = strtoupper($request->getMethod());
        if ($method === 'GET') {
            return $this->show();
        }
        if ($method !== 'PATCH') {
            return new JsonResponse(['errors' => [['detail' => 'Unsupported method.']]], 405);
        }

        $input = $this->body($request);
        foreach (self::FIELDS as $field => $key) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = trim((string) $input[$field]);
            if (str_ends_with($field, '_enabled')) {
                $value = in_array($value, ['1', 'true', 'on'], true) ? '1' : '0';
            }
            if (str_ends_with($field, '_priority')) {
                $n = (int) $value;
                if ($n < 1 || $n > 4) {
                    return new JsonResponse(['errors' => [['detail' => '优先级须为 1–4。']]], 422);
                }
                $value = (string) $n;
            }
            if (mb_strlen($value) > 2000) {
                return new JsonResponse(['errors' => [['detail' => $field . ' 太长。']]], 422);
            }
            if ($field === 'mymemory_email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                return new JsonResponse(['errors' => [['detail' => 'MyMemory 邮箱格式不对。']]], 422);
            }
            if ($field === 'libretranslate_url' && $value !== '') {
                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
                if (!in_array($scheme, ['http', 'https'], true) || !parse_url($value, PHP_URL_HOST)) {
                    return new JsonResponse(['errors' => [['detail' => 'LibreTranslate 地址须以 http:// 或 https:// 开头。']]], 422);
                }
                $value = rtrim($value, '/');
            }
            $this->settings->set($key, $value);
        }

        return $this->show();
    }

    private function show(): ResponseInterface
    {
        $defaults = $this->defaults();
        $data = [];
        foreach (self::FIELDS as $field => $key) {
            $v = $this->settings->get($key);
            $data[$field] = ($v === null || $v === '') && isset($defaults[$field])
                ? $defaults[$field]
                : (string) ($v ?? '');
        }
        return new JsonResponse(['data' => $data]);
    }

    private function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }
        $raw = (string) $request->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }
}
