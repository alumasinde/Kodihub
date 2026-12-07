<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Accounts\User;
use App\Modules\Moderation\ModerationRepository;
use App\Modules\Moderation\ModerationService;
use App\Shared\Audit\AuditActor;
use Twig\Environment;

/**
 * The probation queue (design §8 anti-fraud #1): pending_review listings a
 * moderator approves or rejects. Routes carry perm:listing.moderate.
 */
final class ModerationController
{
    public function __construct(
        private readonly Environment $view,
        private readonly ModerationRepository $flags,
        private readonly ModerationService $service,
        private readonly Hasher $hasher,
    ) {
    }

    /** @param array<string, string> $vars */
    public function index(Request $request, array $vars): Response
    {
        $queue = $this->flags->queue();

        return Response::html($this->view->render('pages/moderation/index.twig', [
            'nav_active' => 'moderation',
            'queue' => $queue,
            'flags' => $this->flags->openFlags(array_map('intval', array_column($queue, 'id'))),
            'done' => $request->input('done', '') ?? '',
        ]));
    }

    /** @param array<string, string> $vars */
    public function approve(Request $request, array $vars): Response
    {
        return $this->decide($request, $vars, ModerationService::APPROVE);
    }

    /** @param array<string, string> $vars */
    public function reject(Request $request, array $vars): Response
    {
        return $this->decide($request, $vars, ModerationService::REJECT);
    }

    /** @param array<string, string> $vars */
    private function decide(Request $request, array $vars, string $decision): Response
    {
        $user = $request->attribute('user');
        assert($user instanceof User); // 'auth' middleware guarantees it

        $outcome = $this->service->review(
            $user,
            $vars['id'],
            $decision,
            $request->input('note'),
            AuditActor::fromRequest($request, $this->hasher, $user->id),
        );

        return Response::redirect('/moderation?done=' . $outcome);
    }
}
