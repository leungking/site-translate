<?php

use Flarum\Extend;
use Hooey\SiteTranslate\Controller\AdminSettingsController;
use Hooey\SiteTranslate\Controller\TranslateController;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__ . '/js/forum.js'),
    (new Extend\Frontend('admin'))
        ->js(__DIR__ . '/js/admin.js'),
    (new Extend\Settings())
        ->default('leungking-site-translate.google_enabled', '1')
        ->default('leungking-site-translate.google_priority', '1')
        ->default('leungking-site-translate.deepl_priority', '2')
        ->default('leungking-site-translate.libretranslate_priority', '3')
        ->default('leungking-site-translate.mymemory_enabled', '1')
        ->default('leungking-site-translate.mymemory_priority', '4')
        ->default('leungking-site-translate.deepl_key', '')
        ->default('leungking-site-translate.libretranslate_url', '')
        ->default('leungking-site-translate.libretranslate_key', '')
        ->default('leungking-site-translate.mymemory_email', '')
        ->default('leungking-site-translate.protected_terms', ''),
    (new Extend\Routes('api'))
        ->post('/site-translate', 'site-translate', TranslateController::class)
        ->get('/hooey/admin/site-translate-settings', 'hooey.admin.site-translate-settings', AdminSettingsController::class)
        ->patch('/hooey/admin/site-translate-settings', 'hooey.admin.site-translate-settings.update', AdminSettingsController::class),
];
