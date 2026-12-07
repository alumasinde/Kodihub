<?php

declare(strict_types=1);

namespace App\Modules\Leads\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Leads\LeadService;
use App\Modules\Listings\ListingRepository;
use App\Shared\Support\Clock;
use App\Shared\Support\PublicId;
use Twig\Environment;

/**
 * POST /l/{public_id}/reveal — channel=call|whatsapp. Returns the fragment with
 * the number (design §8). CSRF + rate:reveal; never cached.
 */
final class RevealController
{
    public function __construct(
        private readonly Environment $view,
        private readonly LeadService $leads,
        private readonly ListingRepository $listings,
        private readonly Hasher $hasher,
        private readonly Clock $clock,
    ) {
    }

    /** @param array<string, string> $vars */
    public function reveal(Request $request, array $vars): Response
    {
        $publicId = PublicId::normalize($vars['id'] ?? '');
        $listing = $publicId === null ? null : $this->listings->findByPublicId($publicId);
        // Not live (pending, disputed, taken, stale): the number is not handed out.
        if ($listing === null || !$listing->isLive($this->clock->now())) {
            throw HttpException::notFound();
        }

        $channel = $request->input('channel') === 'whatsapp' ? 'whatsapp' : 'call';
        $phone = $this->leads->reveal(
            $listing,
            $channel,
            $this->hasher->visitor($request->clientIp(), $request->header('User-Agent') ?? ''),
        );

        return Response::html($this->view->render('fragments/phone.twig', ['phone' => $phone, 'channel' => $channel]))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
