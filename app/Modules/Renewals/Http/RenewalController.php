<?php

declare(strict_types=1);

namespace App\Modules\Renewals\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Renewals\Renewal;
use App\Modules\Renewals\RenewalService;
use App\Shared\Audit\AuditActor;
use Twig\Environment;

/**
 * The link in the renewal SMS (design §10 flow B).
 *   GET  /r/{token}   shows the question; never changes anything (link previews and scanners fetch it)
 *   POST /r/{token}   answer=vacant|taken, CSRF-checked, then 303 back to the GET
 *
 * The token is the only credential: 256 random bits, stored as sha256, so the
 * page is no-store and noindex.
 */
final class RenewalController
{
    public function __construct(
        private readonly Environment $view,
        private readonly RenewalService $renewals,
        private readonly Hasher $hasher,
    ) {
    }

    /** @param array<string, string> $vars */
    public function show(Request $request, array $vars): Response
    {
        $renewal = $this->renewal($vars);

        return $this->page($renewal, $vars['token'], $request->input('done'));
    }

    /** @param array<string, string> $vars */
    public function answer(Request $request, array $vars): Response
    {
        $renewal = $this->renewal($vars);
        $answer = (string) $request->input('answer', '');
        if (!in_array($answer, Renewal::ANSWERS, true)) {
            throw HttpException::badRequest('Pick "Still vacant" or "Taken".');
        }

        $result = $this->renewals->answerFromLink($renewal, $answer, AuditActor::fromRequest($request, $this->hasher));

        return Response::redirect('/r/' . $vars['token'] . '?done=' . rawurlencode($result));
    }

    private function page(Renewal $renewal, string $token, ?string $done): Response
    {
        $html = $this->view->render('pages/renewal.twig', [
            'renewal' => $renewal,
            'token' => $token,
            'expired' => $this->renewals->linkExpired($renewal),
            'done' => in_array($done, [RenewalService::ANSWERED, RenewalService::ALREADY, RenewalService::INACTIVE, RenewalService::EXPIRED], true) ? $done : null,
        ]);

        return Response::html($html)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @param array<string, string> $vars */
    private function renewal(array $vars): Renewal
    {
        $renewal = $this->renewals->findByToken($vars['token'] ?? '');
        if ($renewal === null) {
            throw HttpException::notFound();
        }

        return $renewal;
    }
}
