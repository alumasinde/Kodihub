<?php

declare(strict_types=1);

namespace App\Modules\Alerts\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Core\Security\Turnstile;
use App\Modules\Alerts\Alert;
use App\Modules\Alerts\AlertCriteriaFactory;
use App\Modules\Alerts\AlertRepository;
use App\Modules\Alerts\AlertService;
use App\Modules\Alerts\AlertSubscriber;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Shared\Audit\AuditActor;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use InvalidArgumentException;
use Twig\Environment;

/**
 * Renter alerts (design §16):
 *   GET  /alerts/new                         the "Tell me when" form, prefilled from the query
 *   POST /alerts                             Turnstile + honeypot + fill time + rate:alert.signup
 *   GET  /a/{token}                          manage page: matches still live, the alerts, actions
 *   POST /a/{token}/{alert}/{action}         pause | resume | extend | stop (CSRF)
 * The manage pages are no-store, noindex and no-referrer; an unknown token is a plain 404.
 */
final class AlertController
{
    private const MIN_FILL_SECONDS = 3;
    private const NAME_MAX = 60;

    public function __construct(
        private readonly Environment $view,
        private readonly AlertService $service,
        private readonly AlertRepository $alerts,
        private readonly AlertCriteriaFactory $criteria,
        private readonly ListingRepository $listings,
        private readonly LookupService $lookups,
        private readonly Turnstile $turnstile,
        private readonly Hasher $hasher,
        private readonly Clock $clock,
        private readonly bool $whatsappEnabled,
    ) {
    }

    /** @param array<string, string> $vars */
    public function form(Request $request, array $vars): Response
    {
        return $this->formPage($request->query, null);
    }

    /** @param array<string, string> $vars */
    public function subscribe(Request $request, array $vars): Response
    {
        $input = $request->body;
        // Honeypot and fill time: a bot gets the same "check your phone" page and nothing is sent.
        $renderedAt = (int) $request->input('rendered_at', '0');
        $tooFast = $renderedAt <= 0 || $this->clock->now()->getTimestamp() - $renderedAt < self::MIN_FILL_SECONDS;
        if ((string) $request->input('website', '') !== '' || $tooFast) {
            return $this->checkPhone(null);
        }

        $first = self::name($request->input('first_name'));
        $last = self::name($request->input('last_name'));
        if ($first === '' || $last === '') {
            return $this->formPage($input, 'Enter your first and last name.');
        }
        $phone = Phone::tryParse($request->input('phone'));
        if ($phone === null) {
            return $this->formPage($input, 'Enter a valid Kenyan mobile number, e.g. 0712 345 678.');
        }
        try {
            $criteria = $this->criteria->fromInput(self::splitWhat($input));
        } catch (InvalidArgumentException $e) {
            return $this->formPage($input, $e->getMessage());
        }
        if (!$this->turnstile->verify($request->input('cf-turnstile-response'), $request->clientIp())) {
            return $this->formPage($input, 'The anti-bot check failed. Please try again.');
        }
        $channel = $this->whatsappEnabled && $request->input('channel') === 'whatsapp' ? 'whatsapp' : 'sms';

        $this->service->subscribe($first, $last, $phone, $channel, $criteria, AuditActor::fromRequest($request, $this->hasher, null));

        return $this->checkPhone($channel);
    }

    /** @param array<string, string> $vars */
    public function manage(Request $request, array $vars): Response
    {
        $subscriber = $this->subscriber($vars['token']);
        $now = $this->clock->now();
        $cutoff = $now->modify('-' . Listing::LIVE_DAYS . ' days');

        $live = [];
        foreach ($this->alerts->deliveredListingIds($subscriber->id) as $id) {
            $listing = $this->listings->findById($id);
            if ($listing !== null && $listing->isLive($now)) {
                $live[] = ['listing' => $listing, 'path' => ListingService::canonicalPath($listing)];
            }
        }
        $alerts = array_map(static fn (Alert $a): array => ['alert' => $a, 'state' => $a->state($now)], $this->alerts->alertsFor($subscriber->id));

        return $this->private($this->view->render('pages/alerts/manage.twig', [
            'token' => $vars['token'],
            'phone' => $subscriber->maskedPhone(),
            'alerts' => $alerts,
            'matches' => $live,
            'stopped' => $this->alerts->activeConsentId($subscriber->id) === null,
            'done' => in_array($request->input('done'), AlertService::ACTIONS, true) ? $request->input('done') : null,
            'cutoff' => $cutoff,
        ]));
    }

    /** @param array<string, string> $vars */
    public function change(Request $request, array $vars): Response
    {
        $subscriber = $this->subscriber($vars['token']);
        $this->service->change($subscriber, (int) $vars['alert'], $vars['action'], AuditActor::fromRequest($request, $this->hasher, null));

        return Response::redirect('/a/' . $vars['token'] . '?done=' . $vars['action'])
            ->withHeader('Cache-Control', 'no-store');
    }

    private function subscriber(string $token): AlertSubscriber
    {
        return $this->service->subscriberForToken($token) ?? throw HttpException::notFound();
    }

    /** @param array<string, mixed> $input */
    private function formPage(array $input, ?string $error): Response
    {
        $pick = static fn (string $k): string => is_string($input[$k] ?? null) ? mb_substr(trim($input[$k]), 0, 200) : '';
        $html = $this->view->render('pages/alerts/new.twig', [
            'error' => $error,
            'kinds' => $this->lookups->rows(LookupTable::PROPERTY_KINDS),
            'categories' => $this->lookups->rows(LookupTable::PROPERTY_CATEGORIES),
            'values' => [
                'first_name' => $pick('first_name'),
                'last_name' => $pick('last_name'),
                'phone' => $pick('phone'),
                'what' => $pick('what') !== '' ? $pick('what') : ($pick('category') !== '' ? 'category:' . $pick('category') : ($pick('kind') !== '' ? 'kind:' . $pick('kind') : '')),
                'max_move_in' => $pick('max_move_in'),
                'area' => $pick('area'),
                'landmark' => $pick('landmark'),
                'bbox' => $pick('bbox'),
                'from' => $pick('from'),
                'channel' => $pick('channel'),
            ],
            'rendered_at' => $this->clock->now()->getTimestamp(),
            'turnstile_site_key' => $this->turnstile->siteKey(),
            'whatsapp_enabled' => $this->whatsappEnabled,
        ]);

        return Response::html($html, $error === null ? 200 : 422)->withHeader('X-Robots-Tag', 'noindex');
    }

    private function checkPhone(?string $channel): Response
    {
        return Response::html($this->view->render('pages/alerts/check-phone.twig', ['channel' => $channel ?? 'sms']))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    private function private(string $html): Response
    {
        return Response::html($html)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * The form has one "What" select: "kind:house" or "category:1br".
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function splitWhat(array $input): array
    {
        $what = is_string($input['what'] ?? null) ? $input['what'] : '';
        if (str_starts_with($what, 'kind:')) {
            $input['kind'] = substr($what, 5);
            $input['category'] = '';
        } elseif (str_starts_with($what, 'category:')) {
            $input['category'] = substr($what, 9);
        }

        return $input;
    }

    private static function name(mixed $value): string
    {
        $v = is_string($value) ? (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value) : '';

        return mb_substr(trim($v), 0, self::NAME_MAX);
    }
}
