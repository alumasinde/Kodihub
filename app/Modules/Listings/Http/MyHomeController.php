<?php

declare(strict_types=1);

namespace App\Modules\Listings\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Security\Hasher;
use App\Modules\Accounts\AuthService;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\User;
use App\Modules\Leads\LeadRepository;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Modules\Listings\MyDashboard;
use App\Modules\Renewals\Renewal;
use App\Modules\Renewals\RenewalService;
use App\Shared\Audit\AuditActor;
use App\Shared\Notifications\ReminderSettings;
use App\Shared\Support\Clock;
use Twig\Environment;

/**
 * The caretaker's home (design §17):
 *   GET  /my                              overview: what needs doing today
 *   GET  /my/leads                        renters who asked for the number, per unit
 *   GET  /my/account                      name, phone, devices, reminders by SMS or WhatsApp
 *   POST /my/account/sign-out-others      ends every other session
 *   POST /my/account/reminders            channel=sms|whatsapp (WhatsApp sends a welcome with Stop)
 *   POST /my/listings/{id}/confirm        "Still vacant" (same as an SMS "1")
 *   POST /my/listings/{id}/taken          "Taken" (same as an SMS "2")
 */
final class MyHomeController
{
    /** Where the Still vacant / Taken buttons may send the caretaker back to. */
    private const BACK = ['/my', '/my/listings'];

    public function __construct(
        private readonly Environment $view,
        private readonly ListingRepository $listings,
        private readonly LeadRepository $leads,
        private readonly RenewalService $renewals,
        private readonly AuthService $auth,
        private readonly AuthSessionRepository $sessions,
        private readonly Hasher $hasher,
        private readonly Clock $clock,
        private readonly ?ReminderSettings $reminders = null,
    ) {
    }

    /** @param array<string, string> $vars */
    public function index(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $now = $this->clock->now();
        $listings = $this->listings->forCaretaker($user->id);
        $renters = $this->leads->rentersPerListing(array_map(static fn ($l): int => $l->id, $listings), $now->modify('-7 days'));

        return Response::html($this->view->render('pages/my/home.twig', [
            'dash' => new MyDashboard($listings, $renters, $now),
            'total' => count($listings),
            'probation' => $user->trustScore < ListingService::TRUSTED_SCORE && !$user->isStaff(),
            'trust' => min($user->trustScore, ListingService::TRUSTED_SCORE),
            'trusted_at' => ListingService::TRUSTED_SCORE,
            'done' => self::done($request),
            'now' => $now,
        ]));
    }

    /** @param array<string, string> $vars */
    public function leads(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $now = $this->clock->now();
        $listings = $this->listings->forCaretaker($user->id);
        $summary = $this->leads->summaryPerListing(
            array_map(static fn ($l): int => $l->id, $listings),
            $now->modify('-7 days'),
            $now->modify('-30 days'),
        );
        // Units renters asked about first, then the rest.
        usort($listings, static fn ($a, $b): int => ($summary[$b->id]['month'] ?? 0) <=> ($summary[$a->id]['month'] ?? 0));

        return Response::html($this->view->render('pages/my/leads.twig', [
            'listings' => $listings,
            'summary' => $summary,
            'week' => array_sum(array_column($summary, 'week')),
            'month' => array_sum(array_column($summary, 'month')),
            'now' => $now,
        ]));
    }

    /** @param array<string, string> $vars */
    public function account(Request $request, array $vars): Response
    {
        $user = $this->user($request);

        return Response::html($this->view->render('pages/my/account.twig', [
            'account' => $user,
            'devices' => count($this->sessions->forUser($user->id)),
            'done' => self::done($request),
            'reminders' => $this->reminders?->status($user->id),
            'whatsapp_enabled' => $this->reminders?->whatsappEnabled() ?? false,
        ]));
    }

    /** @param array<string, string> $vars */
    public function reminders(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $channel = (string) $request->input('channel', '');
        if ($this->reminders === null || !in_array($channel, ['sms', 'whatsapp'], true)) {
            throw HttpException::badRequest('Choose SMS or WhatsApp.');
        }
        $done = $this->reminders->choose(
            $user->id, $user->publicId, $user->phone, $channel, AuditActor::fromRequest($request, $this->hasher, $user->id),
        );

        return Response::redirect('/my/account?done=' . $done);
    }

    /** @param array<string, string> $vars */
    public function signOutOthers(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $session = $request->attribute('session');
        assert($session instanceof Session);
        $closed = $this->auth->logoutOthers($user->id, $session);

        return Response::redirect('/my/account?done=' . ($closed > 0 ? 'signed-out' : 'none'));
    }

    /** @param array<string, string> $vars */
    public function confirm(Request $request, array $vars): Response
    {
        return $this->answer($request, $vars, Renewal::VACANT);
    }

    /** @param array<string, string> $vars */
    public function taken(Request $request, array $vars): Response
    {
        return $this->answer($request, $vars, Renewal::TAKEN);
    }

    /** @param array<string, string> $vars */
    private function answer(Request $request, array $vars, string $answer): Response
    {
        $user = $this->user($request);
        // Someone else's unit looks exactly like a missing one.
        $listing = $this->listings->findOwned($vars['id'], $user->id);
        if ($listing === null) {
            throw HttpException::notFound();
        }

        $result = $this->renewals->answerFromWeb($listing, $user->id, $answer, AuditActor::fromRequest($request, $this->hasher, $user->id));
        $done = $result === RenewalService::ANSWERED ? ($answer === Renewal::VACANT ? 'confirmed' : 'taken') : 'unchanged';

        $back = (string) $request->input('back', '/my');

        return Response::redirect((in_array($back, self::BACK, true) ? $back : '/my') . '?done=' . $done);
    }

    private static function done(Request $request): ?string
    {
        $done = $request->input('done', '');

        return in_array($done, ['confirmed', 'taken', 'unchanged', 'signed-out', 'none', ReminderSettings::ON, ReminderSettings::SMS, ReminderSettings::UNAVAILABLE], true) ? $done : null;
    }

    private function user(Request $request): User
    {
        $user = $request->attribute('user');
        assert($user instanceof User); // 'auth' middleware guarantees it

        return $user;
    }
}
