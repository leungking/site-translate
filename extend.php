<?php

use Flarum\Extend;
use Hooey\SiteTranslate\Controller\TranslateController;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__ . '/js/forum.js'),
    (new Extend\Routes('api'))
        ->post('/site-translate', 'site-translate', TranslateController::class),
];
