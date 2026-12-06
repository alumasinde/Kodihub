<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Http\Request;
use App\Core\Http\Response;
use Twig\Environment;

final class SystemController
{
    public function __construct(private readonly Environment $view)
    {
    }

    /** @param array<string, string> $vars */
    public function health(Request $request, array $vars): Response
    {
        return Response::json(['status' => 'ok']);
    }

    /** @param array<string, string> $vars */
    public function home(Request $request, array $vars): Response
    {
        return Response::html($this->view->render('pages/home.twig'));
    }

    /**
     * GET /dev/upload: a page to try the upload flow by hand. The route exists only outside production.
     *
     * @param array<string, string> $vars
     */
    public function devUpload(Request $request, array $vars): Response
    {
        return Response::html($this->view->render('dev/upload.twig'))->withHeader('Cache-Control', 'no-store');
    }
}
