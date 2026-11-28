<?php

use BookStack\Facades\Theme;
use BookStack\Permissions\Permission;
use BookStack\Theming\ThemeEvents;
use BookStack\Theming\ThemeViews;
use Illuminate\Routing\Router;
use DocxExport\ExportController;

require_once __DIR__ . '/src/Registry.php';
require_once __DIR__ . '/src/SafeHtml.php';
require_once __DIR__ . '/src/ExportController.php';

Theme::listen(ThemeEvents::ROUTES_REGISTER_WEB_AUTH, function (Router $router): void {
    $router->middleware([Permission::ContentExport->middleware(), 'throttle:exports'])->group(function () use ($router): void {
        $router->post('/books/{bookSlug}/export/docx', [ExportController::class, 'book']);
        $router->post('/books/{bookSlug}/chapter/{chapterSlug}/export/docx', [ExportController::class, 'chapter']);
        $router->post('/books/{bookSlug}/page/{pageSlug}/export/docx', [ExportController::class, 'page']);
    });
});

Theme::listen(ThemeEvents::THEME_REGISTER_VIEWS, function (ThemeViews $views): void {
    $views->renderAfter('entities.export-menu', 'docx-export.menu');
});
