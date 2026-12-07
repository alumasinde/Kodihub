<?php

declare(strict_types=1);

namespace App\Modules\Reports\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Listings\ListingRepository;
use App\Modules\Reports\ReportService;
use App\Shared\Audit\AuditActor;
use App\Shared\Support\PublicId;
use Twig\Environment;

/**
 * POST /l/{public_id}/report — reason + optional note from the listing page's
 * dialog; answers with a fragment swapped into it (design §8).
 */
final class ReportController
{
    public function __construct(
        private readonly Environment $view,
        private readonly ReportService $reports,
        private readonly ListingRepository $listings,
        private readonly Hasher $hasher,
    ) {
    }

    /** @param array<string, string> $vars */
    public function store(Request $request, array $vars): Response
    {
        $publicId = PublicId::normalize($vars['id'] ?? '');
        $listing = $publicId === null ? null : $this->listings->findByPublicId($publicId);
        if ($listing === null) {
            throw HttpException::notFound();
        }

        $outcome = $this->reports->report(
            $listing,
            trim((string) $request->input('reason', '')),
            $this->hasher->visitor($request->clientIp(), $request->header('User-Agent') ?? ''),
            $request->input('note'),
            AuditActor::fromRequest($request, $this->hasher),
        );

        return Response::html($this->view->render('fragments/report-thanks.twig', ['outcome' => $outcome]))
            ->withHeader('Cache-Control', 'no-store');
    }
}
