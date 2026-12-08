<?php

declare(strict_types=1);

namespace App\Modules\FieldOps;

use App\Core\Http\HttpException;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Buildings\BuildingData;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\Recipient;
use App\Shared\Notifications\WhatsAppPreferences;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;

/**
 * Field onboarding (design §10 flow A). One transaction: find-or-create the
 * caretaker, save the GPS-pinned building, post the unit as pending_review
 * (it is not live until consent), record the onboarding, then SMS the
 * caretaker asking for a YES. FieldInboundRouter handles the reply.
 */
final class OnboardingService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly BuildingRepository $buildings,
        private readonly ListingRepository $listings,
        private readonly ListingService $listingService,
        private readonly OnboardingRepository $onboardings,
        private readonly LookupService $lookups,
        private readonly NotificationService $notifications,
        private readonly PublicId $publicIds,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly ?WhatsAppPreferences $whatsapp = null,
    ) {
    }

    /** @return array{onboarding: Onboarding, listing: Listing, caretaker: User, sms_sent: bool} */
    public function onboard(User $agent, BuildingData $building, ListingData $unit, string $firstName, string $lastName, Phone $phone, AuditActor $actor, bool $prefersWhatsApp = false): array
    {
        if (!$agent->hasPermission('building.manage')) {
            throw HttpException::forbidden('Only field agents can onboard caretakers.');
        }

        $now = $this->clock->now();

        $result = $this->onboardings->transaction(function () use ($agent, $building, $unit, $firstName, $lastName, $phone, $now, $actor): array {
            $caretaker = $this->users->findByPhone($phone);
            if ($caretaker === null) {
                $caretaker = $this->users->create($this->publicIds->generate(), $firstName, $lastName, $phone, null, $now);
            }
            $this->users->addRole($caretaker->id, 'caretaker');

            $newBuilding = $this->buildings->create($this->publicIds->generate(), $building, $caretaker->id, $agent->id, $now);

            // Not live yet: the unit waits for the caretaker's consent YES.
            $categoryId = $this->lookups->id(LookupTable::PROPERTY_CATEGORIES, $unit->categoryCode);
            $listing = $this->listings->create(
                $this->publicIds->generate(), $newBuilding->id, $categoryId, 'pending_review', $unit, $caretaker->id, $now, false,
            );
            $this->listingService->attachPhotos($listing->id, $agent->id, $unit->photoIds, $now);

            $onboarding = $this->onboardings->create($agent->id, $caretaker->id, $newBuilding->id, $listing->id, $phone->e164(), $now);

            $this->audit->record('field.onboarded', 'field_onboarding', (string) $onboarding->id, [
                'caretaker' => $caretaker->id,
                'phone' => $phone->e164(),
                'building_id' => $newBuilding->id,
                'listing' => $listing->publicId,
            ], $actor);

            return ['onboarding' => $onboarding, 'listing' => $listing, 'caretaker' => $caretaker];
        });

        // The caretaker told the agent they prefer WhatsApp: the consent ask (Yes/No buttons)
        // and later reminders go there once the templates are approved; SMS otherwise. A
        // number that sent STOP on WhatsApp stays on SMS (routing checks the suppression).
        if ($prefersWhatsApp && $this->whatsapp !== null) {
            $this->whatsapp->optIn($result['caretaker']->id, $now);
            $this->audit->record('contact.whatsapp_opt_in', 'user', $result['caretaker']->publicId, ['via' => 'field_agent'], $actor);
        }

        // After commit — a rolled-back onboarding must never have an SMS out.
        $outcome = $this->notifications->send(
            Recipient::phone($phone, $result['caretaker']->id),
            'consent',
            // 'ref' names the onboarding on the WhatsApp Yes/No buttons (not in the SMS copy).
            ['agent' => $agent->fullName(), 'building' => $building->name, 'ref' => $result['onboarding']->id],
        );

        $result['sms_sent'] = $outcome->queued();
        $this->audit->record('field.consent_asked', 'field_onboarding', (string) $result['onboarding']->id, [
            'sent' => $outcome->queued(),
            'reason' => $outcome->reason,
        ], $actor);

        return $result;
    }
}
