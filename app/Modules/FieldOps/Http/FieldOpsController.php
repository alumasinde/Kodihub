<?php

declare(strict_types=1);

namespace App\Modules\FieldOps\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Accounts\User;
use App\Modules\Buildings\BuildingData;
use App\Modules\FieldOps\OnboardingRepository;
use App\Modules\FieldOps\OnboardingService;
use App\Modules\Listings\ListingData;
use App\Modules\Seo\AreaRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Phone;
use Twig\Environment;

/**
 * Field team pages (design §11: GET /field/…, staff + TOTP enforced at login).
 *   GET  /field            this agent's onboardings and their consent state
 *   GET  /field/onboard    the onboarding form (GPS pin, building, caretaker, unit)
 *   POST /field/onboard    create everything and SMS the caretaker for consent
 *
 * Middleware: auth + perm:building.manage (field agents and admins carry it).
 */
final class FieldOpsController
{
    public function __construct(
        private readonly Environment $view,
        private readonly OnboardingService $service,
        private readonly OnboardingRepository $onboardings,
        private readonly LookupService $lookups,
        private readonly AreaRepository $areas,
        private readonly Hasher $hasher,
        private readonly string $mapCenter,
        private readonly string $mapTileUrl,
        private readonly bool $whatsappEnabled = false,
    ) {
    }

    /** @param array<string, string> $vars */
    public function index(Request $request, array $vars): Response
    {
        return $this->page('pages/field/index.twig', [
            'onboardings' => $this->onboardings->forAgent($this->user($request)->id),
            'sent' => $request->input('sent') === '1',
            'sms_ok' => $request->input('sms') === '1',
        ]);
    }

    /** @param array<string, string> $vars */
    public function onboardForm(Request $request, array $vars): Response
    {
        return $this->page('pages/field/onboard.twig', [
            'categories' => $this->lookups->rows(LookupTable::PROPERTY_CATEGORIES),
            'area_groups' => $this->areas->pickerGroups(),
            'map_center' => $this->mapCenter,
            'tile_url' => $this->mapTileUrl,
            'whatsapp_enabled' => $this->whatsappEnabled,
        ]);
    }

    /** @param array<string, string> $vars */
    public function onboard(Request $request, array $vars): Response
    {
        $agent = $this->user($request);

        $firstName = trim((string) $request->input('first_name', ''));
        $lastName = trim((string) $request->input('last_name', ''));
        if ($firstName === '' || mb_strlen($firstName) > 60 || mb_strlen($lastName) > 60) {
            throw HttpException::badRequest('The caretaker\'s first name is required.');
        }
        $phone = Phone::tryParse($request->input('phone'));
        if ($phone === null) {
            throw HttpException::badRequest('Enter a valid Kenyan mobile number, e.g. 0712 345 678.');
        }

        $building = BuildingData::fromInput($request->body, $this->lookups, $this->areas);
        $unit = ListingData::fromInput($request->body, $this->lookups);

        $result = $this->service->onboard(
            $agent, $building, $unit, $firstName, $lastName, $phone,
            AuditActor::fromRequest($request, $this->hasher, $agent->id),
            $request->input('prefers_whatsapp') === '1',
        );

        return Response::redirect('/field?sent=1&sms=' . ($result['sms_sent'] ? '1' : '0'));
    }

    /** @param array<string, mixed> $params */
    private function page(string $template, array $params = []): Response
    {
        return Response::html($this->view->render($template, $params + ['nav_active' => 'field']));
    }

    private function user(Request $request): User
    {
        $user = $request->attribute('user');
        assert($user instanceof User);

        return $user;
    }
}
