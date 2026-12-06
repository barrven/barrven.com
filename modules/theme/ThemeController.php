<?php

declare(strict_types=1);

namespace Modules\Theme;

use Core\HttpException;
use Core\Request;
use Core\Response;
use Core\Theme;

/**
 * POST /theme: the header's theme picker (theme=<id>|system). core/theme.js
 * posts it with fetch and gets 204; without JavaScript the picker is a plain
 * form and this redirects back to the page it was on.
 */
final class ThemeController
{
    public function save(): Response
    {
        if (!Theme::save(Request::post('theme'))) {
            throw new HttpException(400, 'Unknown theme.');
        }

        return Request::wantsJson()
            ? new Response('', 204, ['Cache-Control' => 'no-store'])
            : Response::redirect(Request::post('return', '/'));
    }
}
