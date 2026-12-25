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
        'deepl_key' => 'leungking-site-translate.deepl_key',
        'libretranslate_url' => 'leungking-site-translate.libretranslate_url',
        'libretranslate_key' => 'leungking-site-translate.libretranslate_key',
        'mymemory_email' => 'leungking-site-translate.mymemory_email',
        'protected_terms' => 'leungking-site-translate.protected_terms',
    ];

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
        $data = [];
        foreach (self::FIELDS as $field => $key) {
            $data[$field] = (string) ($this->settings->get($key) ?? '');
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
