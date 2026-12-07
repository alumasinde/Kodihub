<?php

declare(strict_types=1);

namespace App\Shared\Demo;

use App\Modules\Seo\Area;
use App\Modules\Seo\AreaRepository;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Storage\Storage;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\PublicId;
use App\Shared\Support\Time;
use DateTimeImmutable;
use PDO;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;

/**
 * Fills a development database with believable caretakers, buildings, listings and photos
 * so every screen can be tried with real-looking data. Never runs in production (the
 * console command checks app.env). Demo users are marked by DEMO_EMAIL_DOMAIN, which is
 * also what reset() uses to find and remove everything the seeder made.
 */
final class DemoSeeder
{
    public const DEMO_EMAIL_DOMAIN = 'demo.kodihub.invalid';

    /** Launch-corridor areas get most buildings, so the default map view is busy. */
    private const FOCUS_SLUGS = [
        'ruaka' => 6, 'rosslyn' => 3, 'thindigua' => 3, 'ruiru' => 4, 'kahawa-sukari' => 3,
        'juja' => 3, 'zimmerman' => 3, 'roysambu' => 3, 'kasarani' => 3, 'kileleshwa' => 2,
        'kilimani' => 2, 'westlands' => 2, 'south-b' => 2, 'south-c' => 2, 'embakasi' => 2,
    ];

    /** Rent multipliers for pricier and cheaper parts of town (default 1.0). */
    private const TIERS = [
        'westlands' => 2.0, 'kilimani' => 1.9, 'kileleshwa' => 1.9, 'lavington' => 2.2, 'parklands' => 1.6,
        'rosslyn' => 2.1, 'runda' => 2.4, 'gigiri' => 2.3, 'karen' => 2.2, 'upper-hill' => 1.8,
        'ruaka' => 1.25, 'thindigua' => 1.2, 'south-c' => 1.3, 'south-b' => 1.2, 'langata' => 1.4,
        'kahawa-west' => 0.85, 'githurai' => 0.75, 'kayole' => 0.75, 'umoja' => 0.85, 'juja' => 0.8,
        'kitengela' => 0.85, 'ruiru' => 0.9, 'zimmerman' => 0.9, 'kawangware' => 0.75,
    ];

    /** Base monthly rent (KES) per category code, before the area tier. */
    private const BASE_RENT = [
        'bedsitter' => 7000, 'studio' => 11000, '1br' => 15500, '2br' => 24000, '3br' => 36000,
        'shop' => 17000, 'stall' => 5500, 'office' => 28000, 'godown' => 60000,
    ];

    private const HOUSE_MIX = ['bedsitter' => 4, 'studio' => 3, '1br' => 5, '2br' => 4, '3br' => 2];
    private const SHOP_MIX = ['shop' => 5, 'stall' => 2, 'office' => 3, 'godown' => 1];

    private const FIRST_NAMES = [
        'Wanjiru', 'Kamau', 'Achieng', 'Otieno', 'Njeri', 'Mwangi', 'Wambui', 'Kiprono', 'Atieno', 'Mutua',
        'Nyambura', 'Omondi', 'Chebet', 'Kariuki', 'Wairimu', 'Kipchoge', 'Muthoni', 'Ochieng', 'Jepkosgei', 'Gitau',
        'Akinyi', 'Njoroge', 'Wangari', 'Kibet', 'Moraa',
    ];
    private const LAST_NAMES = [
        'Kamau', 'Odhiambo', 'Mwangi', 'Wanjiku', 'Kiptoo', 'Otieno', 'Njoroge', 'Mutiso', 'Ndungu', 'Owino',
        'Gacheru', 'Ruto', 'Kimani', 'Wekesa', 'Maina', 'Onyango', 'Karanja', 'Chege', 'Nyaga', 'Barasa',
    ];
    private const BUILDING_WORDS = [
        'Court', 'Heights', 'Apartments', 'Residence', 'Gardens', 'Plaza', 'Towers', 'Villas', 'Place', 'Suites',
    ];
    private const BUILDING_NAMES = [
        'Baraka', 'Neema', 'Amani', 'Tumaini', 'Jamii', 'Upendo', 'Furaha', 'Zawadi', 'Imani', 'Riziki',
        'Kilele', 'Mwangaza', 'Faraja', 'Bahati', 'Uhuru', 'Kito', 'Mvule', 'Mugumo', 'Jacaranda', 'Sunrise',
        'Greenview', 'Hillcrest', 'Palm', 'Cedar', 'Silverline', 'Valley', 'Ridge', 'Lakeview', 'Oak', 'Maple',
    ];
    private const STREETS = [
        'Limuru Road', 'Kiambu Road', 'Thika Road service lane', 'Kamiti Road', 'Northern Bypass', 'Ngong Road',
        'Mombasa Road', 'Waiyaki Way', 'Jogoo Road', 'Outer Ring Road', 'Kangundo Road', 'Muthaiga North Road',
        null, null, null,
    ];
    private const HOUSE_FEATURES = [
        'tiled floors', 'fitted kitchen', 'spacious balcony', 'hot shower', 'wardrobes in every bedroom',
        'big windows and good light', 'separate kitchen', 'open-plan living', 'ample water storage',
        'quiet top-floor unit', 'lift access', 'rooftop drying area',
    ];
    private const SHOP_FEATURES = [
        'roadside frontage', 'roller shutter', 'high foot traffic', 'own washroom', 'mezzanine storage',
        'loading bay', 'glass front', 'near the stage', 'corner unit',
    ];
    private const NEARBY = [
        '3 minutes to the matatu stage', 'next to a supermarket', 'walking distance to schools',
        '5 minutes to the main road', 'close to a hospital', 'near a shopping centre', 'quiet neighbourhood',
    ];

    private Randomizer $rng;

    public function __construct(
        private readonly PDO $db,
        private readonly SpatialSql $spatial,
        private readonly PublicId $publicIds,
        private readonly LookupService $lookups,
        private readonly AreaRepository $areas,
        private readonly Storage $storage,
        private readonly int $storageDriverId,
        /** @var list<string> Optional real photos (var/tmp-photos); empty → drawn placeholders. */
        private readonly array $photoPool = [],
    ) {
        $this->rng = new Randomizer(new Mt19937(20261206));
    }

    /**
     * Re-encoded pool photos, keyed by source path: decoded once, reused across listings.
     *
     * @var array<string, array{main: string, thumb: string, width: int, height: int}>
     */
    private array $poolCache = [];

    private const PHOTO_WIDTH = 960;
    private const THUMB_WIDTH = 320;
    private const MAX_SOURCE_BYTES = 15 * 1024 * 1024;

    /**
     * @return array{users: int, buildings: int, listings: int, photos: int, areas: int}
     */
    public function seed(int $listingCount, DateTimeImmutable $now, bool $withPhotos = true): array
    {
        if ($listingCount < 1 || $listingCount > 1000) {
            throw new RuntimeException('Listing count must be between 1 and 1000.');
        }
        if (!function_exists('imagewebp')) {
            $withPhotos = false;
        }

        $areas = $this->placedAreas();
        if ($areas === []) {
            throw new RuntimeException('No areas with centres. Run seed (areas) first.');
        }

        $stats = ['users' => 0, 'buildings' => 0, 'listings' => 0, 'photos' => 0, 'areas' => 0];
        $writtenKeys = [];
        $this->db->beginTransaction();
        try {
            $caretakers = $this->createCaretakers(max(8, intdiv($listingCount, 6)), $now);
            $stats['users'] = count($caretakers);

            $usedAreas = [];
            $made = 0;
            while ($made < $listingCount) {
                $area = $this->pickArea($areas);
                $usedAreas[$area->id] = true;
                $commercial = $this->chance(0.2);
                $caretaker = $caretakers[$this->rng->getInt(0, count($caretakers) - 1)];
                $buildingId = $this->createBuilding($area, $caretaker, $commercial, $now);
                $stats['buildings']++;

                $units = min($listingCount - $made, $this->rng->getInt(1, 4));
                $floors = [];
                for ($i = 0; $i < $units; $i++) {
                    $category = $this->weighted($commercial ? self::SHOP_MIX : self::HOUSE_MIX);
                    $floor = $this->rng->getInt(0, $commercial ? 2 : 5);
                    $floors[] = $floor;
                    $listingId = $this->createListing($buildingId, $caretaker, $area, $category, $floor, $now);
                    $stats['listings']++;
                    $made++;

                    if ($withPhotos) {
                        $count = $this->rng->getInt(1, 3);
                        for ($p = 0; $p < $count; $p++) {
                            array_push($writtenKeys, ...$this->createPhoto($listingId, $category, $area->name, $p, $now));
                            $stats['photos']++;
                        }
                    }
                }
            }
            $stats['areas'] = count($usedAreas);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            foreach ($writtenKeys as $key) {
                $this->safeDelete($key);
            }
            throw $e;
        }

        return $stats;
    }

    /**
     * Removes everything the seeder made: demo caretakers, their buildings, listings and photo files.
     *
     * @return array{users: int, buildings: int, listings: int, photos: int}
     */
    public function reset(): array
    {
        $users = $this->ids('SELECT id FROM users WHERE email LIKE :pattern', ['pattern' => '%@' . self::DEMO_EMAIL_DOMAIN]);
        if ($users === []) {
            return ['users' => 0, 'buildings' => 0, 'listings' => 0, 'photos' => 0];
        }
        $userIn = $this->in($users);
        $buildings = $this->ids("SELECT id FROM buildings WHERE caretaker_user_id IN ({$userIn})");
        $buildingIn = $buildings === [] ? '0' : $this->in($buildings);
        $listings = $this->ids("SELECT id FROM listings WHERE building_id IN ({$buildingIn}) OR posted_by IN ({$userIn})");
        $listingIn = $listings === [] ? '0' : $this->in($listings);

        $stmt = $this->db->prepare("SELECT storage_key FROM listing_photos WHERE listing_id IN ({$listingIn})");
        $stmt->execute();
        $keys = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->db->beginTransaction();
        try {
            foreach (['listing_photos', 'renewals', 'reports', 'lead_events'] as $table) {
                $this->db->exec("DELETE FROM {$table} WHERE listing_id IN ({$listingIn})");
            }
            $this->db->exec("DELETE FROM listings WHERE id IN ({$listingIn})");
            foreach (['building_fibre_providers', 'building_place_distances'] as $table) {
                $this->db->exec("DELETE FROM {$table} WHERE building_id IN ({$buildingIn})");
            }
            $this->db->exec("DELETE FROM buildings WHERE id IN ({$buildingIn})");
            foreach (['user_roles', 'sessions', 'consents', 'contact_preferences', 'notifications', 'upload_sessions'] as $table) {
                $this->db->exec("DELETE FROM {$table} WHERE user_id IN ({$userIn})");
            }
            $this->db->exec("DELETE FROM users WHERE id IN ({$userIn})");
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // Files go after the rows commit, so a failed reset never leaves rows pointing at nothing.
        foreach ($keys as $key) {
            $this->safeDelete((string) $key);
            $this->safeDelete(self::thumbKey((string) $key));
        }

        return ['users' => count($users), 'buildings' => count($buildings), 'listings' => count($listings), 'photos' => count($keys)];
    }

    /** @return list<Area> Active areas below county level that have a centre. */
    private function placedAreas(): array
    {
        return array_values(array_filter(
            $this->areas->all(),
            static fn (Area $a): bool => $a->isActive && $a->centre !== null && $a->level !== 'county',
        ));
    }

    /** @param list<Area> $areas */
    private function pickArea(array $areas): Area
    {
        // Half the buildings land in the launch corridor; the rest spread across every placed area.
        if ($this->chance(0.55)) {
            $bySlug = [];
            foreach ($areas as $a) {
                $bySlug[$a->slug] = $a;
            }
            $weights = array_intersect_key(self::FOCUS_SLUGS, $bySlug);
            if ($weights !== []) {
                return $bySlug[$this->weighted($weights)];
            }
        }

        return $areas[$this->rng->getInt(0, count($areas) - 1)];
    }

    /** @return list<int> */
    private function createCaretakers(int $count, DateTimeImmutable $now): array
    {
        $role = $this->lookups->id(LookupTable::ROLES, 'caretaker');
        $insert = $this->db->prepare(
            'INSERT INTO users (public_id, first_name, last_name, phone_e164, email, phone_verified_at, trust_score, created_at)
             VALUES (:public_id, :first, :last, :phone, :email, :verified, :trust, :created)'
        );
        $addRole = $this->db->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:user, :role)');

        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $n = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $insert->execute([
                'public_id' => $this->publicIds->generate(),
                'first' => self::FIRST_NAMES[($i - 1) % count(self::FIRST_NAMES)],
                'last' => self::LAST_NAMES[($i * 7) % count(self::LAST_NAMES)],
                // 0700 000 xxx is unallocated; demo numbers never reach a real phone.
                'phone' => '+254700000' . $n,
                'email' => "caretaker{$n}@" . self::DEMO_EMAIL_DOMAIN,
                'verified' => Time::toDb($now),
                'created' => Time::toDb($now),
                'trust' => $this->rng->getInt(3, 9),
            ]);
            $id = (int) $this->db->lastInsertId();
            $addRole->execute(['user' => $id, 'role' => $role]);
            $ids[] = $id;
        }

        return $ids;
    }

    private function createBuilding(Area $area, int $caretaker, bool $commercial, DateTimeImmutable $now): int
    {
        assert($area->centre !== null);
        $point = $this->scatter($area->centre, (int) round(($area->radiusM ?? 1000) * 0.6));
        $name = self::BUILDING_NAMES[$this->rng->getInt(0, count(self::BUILDING_NAMES) - 1)] . ' '
            . ($commercial ? $this->pick(['Plaza', 'Arcade', 'Centre', 'Business Park', 'Mall']) : $this->pick(self::BUILDING_WORDS));
        $water = $this->pick(['county', 'borehole', 'mixed']);

        $this->db->prepare(
            'INSERT INTO buildings
                (public_id, name, location, area_id, street, caretaker_user_id, water_source_id, water_days_per_week,
                 has_gate, has_guard, has_cctv, has_parking, created_at, created_by)
             VALUES
                (:public_id, :name, ' . $this->spatial->geometryFromText(':location') . ', :area, :street, :caretaker,
                 :water, :days, :gate, :guard, :cctv, :parking, :now, :actor)'
        )->execute([
            'public_id' => $this->publicIds->generate(),
            'name' => $name,
            'location' => $this->spatial->pointWkt($point),
            'area' => $area->id,
            'street' => $this->pick(self::STREETS),
            'caretaker' => $caretaker,
            'water' => $this->lookups->id(LookupTable::WATER_SOURCES, $water),
            'days' => $water === 'county' ? $this->rng->getInt(2, 7) : 7,
            'gate' => (int) $this->chance(0.8),
            'guard' => (int) $this->chance(0.55),
            'cctv' => (int) $this->chance(0.4),
            'parking' => (int) $this->chance($commercial ? 0.7 : 0.5),
            'now' => Time::toDb($now->modify('-' . $this->rng->getInt(10, 120) . ' days')),
            'actor' => $caretaker,
        ]);
        $id = (int) $this->db->lastInsertId();

        if (!$commercial || $this->chance(0.5)) {
            $fibre = $this->db->prepare('INSERT IGNORE INTO building_fibre_providers (building_id, fibre_provider_id) VALUES (:b, :f)');
            foreach (['safaricom', 'zuku', 'faiba'] as $code) {
                if ($this->chance(0.45)) {
                    $fibre->execute(['b' => $id, 'f' => $this->lookups->id(LookupTable::FIBRE_PROVIDERS, $code)]);
                }
            }
        }

        return $id;
    }

    private function createListing(int $buildingId, int $caretaker, Area $area, string $category, int $floor, DateTimeImmutable $now): int
    {
        $isShop = in_array($category, ['shop', 'stall', 'office', 'godown'], true);
        $tier = self::TIERS[$area->slug] ?? self::TIERS[$area->parentSlug ?? ''] ?? 1.0;
        $rent = (int) (round(self::BASE_RENT[$category] * $tier * $this->float(0.85, 1.25) / 500) * 500);

        // Mostly live; a few stale, pending or taken so every badge and filter has something to show.
        $roll = $this->float(0, 1);
        [$status, $verifiedDaysAgo] = match (true) {
            $roll < 0.80 => ['active', $this->rng->getInt(0, 6)],
            $roll < 0.88 => ['active', $this->rng->getInt(8, 14)],
            $roll < 0.94 => ['pending_review', $this->rng->getInt(0, 2)],
            default => ['taken', $this->rng->getInt(1, 10)],
        };
        $verifiedAt = $now->modify("-{$verifiedDaysAgo} days")->modify('-' . $this->rng->getInt(0, 600) . ' minutes');
        $direct = $this->chance(0.65);

        $this->db->prepare(
            'INSERT INTO listings
                (public_id, building_id, category_id, status_id, floor, rent, deposit_months,
                 water_deposit, power_deposit, agent_fee, viewing_fee, power_type_id, has_three_phase,
                 frontage_m, description, posted_by, last_verified_at, field_verified_at, created_at, created_by)
             VALUES
                (:public_id, :building, :category, :status, :floor, :rent, :deposit,
                 :water_deposit, :power_deposit, :agent_fee, :viewing_fee, :power, :three_phase,
                 :frontage, :description, :poster, :verified, :field, :created, :actor)'
        )->execute([
            'public_id' => $this->publicIds->generate(),
            'building' => $buildingId,
            'category' => $this->lookups->id(LookupTable::PROPERTY_CATEGORIES, $category),
            'status' => $this->lookups->id(LookupTable::LISTING_STATUSES, $status),
            'floor' => $floor,
            'rent' => $rent,
            'deposit' => $isShop ? $this->rng->getInt(2, 3) : $this->rng->getInt(1, 2),
            'water_deposit' => $this->chance(0.5) ? $this->pick([1000, 1500, 2000, 2500]) : 0,
            'power_deposit' => $this->chance(0.4) ? $this->pick([1000, 2000, 3000]) : 0,
            'agent_fee' => $direct ? 0 : (int) (round($rent * $this->pick([0.5, 1.0]) / 500) * 500),
            'viewing_fee' => $direct || $this->chance(0.6) ? 0 : $this->pick([200, 300, 500]),
            'power' => $this->lookups->id(LookupTable::POWER_TYPES, $this->chance(0.75) ? 'token' : 'postpaid'),
            'three_phase' => (int) ($isShop && $this->chance(0.35)),
            'frontage' => $isShop && $category !== 'office' ? $this->rng->getInt(2, 12) : null,
            'description' => $this->describe($category, $isShop, $floor, $area->name),
            'poster' => $caretaker,
            'actor' => $caretaker,
            'verified' => Time::toDb($verifiedAt),
            'field' => $this->chance(0.4) ? Time::toDb($verifiedAt) : null,
            'created' => Time::toDb($verifiedAt->modify('-' . $this->rng->getInt(0, 30) . ' days')),
        ]);

        return (int) $this->db->lastInsertId();
    }

    private function describe(string $category, bool $isShop, int $floor, string $area): string
    {
        $label = $this->lookups->label(LookupTable::PROPERTY_CATEGORIES, $category);
        $where = $floor === 0 ? 'on the ground floor' : 'on floor ' . $floor;
        $features = $this->sample($isShop ? self::SHOP_FEATURES : self::HOUSE_FEATURES, 3);

        return sprintf(
            '%s %s in %s. %s. %s. Demo listing for testing, not a real vacancy.',
            $this->pick(['Clean', 'Spacious', 'Newly painted', 'Well kept', 'Bright']),
            $label . ' ' . $where,
            $area,
            ucfirst(implode(', ', $features)),
            ucfirst($this->pick(self::NEARBY)),
        );
    }

    /**
     * Stores one photo plus its gallery thumbnail (photos/{id}.webp, photos/{id}_thumb.webp,
     * the keys FileController serves) and its listing_photos row. A real pool photo when
     * there is one, otherwise a drawn placeholder.
     *
     * @return list<string> the storage keys written
     */
    private function createPhoto(int $listingId, string $category, string $area, int $sortOrder, DateTimeImmutable $now): array
    {
        $photo = $this->photoPool !== []
            ? $this->poolPhoto($this->photoPool[$this->rng->getInt(0, count($this->photoPool) - 1)])
            : $this->encode($this->placeholder($category, $area));

        $key = 'photos/' . $this->publicIds->generate() . '.webp';
        $this->storage->put($key, $photo['main'], 'image/webp');
        $this->storage->put(self::thumbKey($key), $photo['thumb'], 'image/webp');

        $this->db->prepare(
            'INSERT INTO listing_photos (listing_id, storage_driver_id, storage_key, mime, bytes, width, height, sort_order, created_at)
             VALUES (:listing, :driver, :key, :mime, :bytes, :width, :height, :sort, :now)'
        )->execute([
            'listing' => $listingId,
            'driver' => $this->storageDriverId,
            'key' => $key,
            'mime' => 'image/webp',
            'bytes' => strlen($photo['main']),
            'width' => $photo['width'],
            'height' => $photo['height'],
            'sort' => $sortOrder,
            'now' => Time::toDb($now),
        ]);

        return [$key, self::thumbKey($key)];
    }

    /**
     * A pool file re-encoded through GD (drops EXIF and anything else riding in the file),
     * cached so each source is decoded once.
     *
     * @return array{main: string, thumb: string, width: int, height: int}
     */
    private function poolPhoto(string $path): array
    {
        if (isset($this->poolCache[$path])) {
            return $this->poolCache[$path];
        }
        $size = @filesize($path);
        $info = @getimagesize($path);
        if ($size === false || $size > self::MAX_SOURCE_BYTES || $info === false
            || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('Not a usable photo (JPEG, PNG or WebP under 15 MB): ' . basename($path));
        }
        $img = @imagecreatefromstring((string) file_get_contents($path));
        if ($img === false) {
            throw new RuntimeException('Could not decode ' . basename($path));
        }

        return $this->poolCache[$path] = $this->encode($img);
    }

    /**
     * Main image (at most PHOTO_WIDTH wide) and thumbnail, both WebP.
     *
     * @return array{main: string, thumb: string, width: int, height: int}
     */
    private function encode(\GdImage $img): array
    {
        if (imagesx($img) > self::PHOTO_WIDTH) {
            $scaled = imagescale($img, self::PHOTO_WIDTH);
            imagedestroy($img);
            if ($scaled === false) {
                throw new RuntimeException('GD could not scale a photo.');
            }
            $img = $scaled;
        }
        $thumb = imagescale($img, self::THUMB_WIDTH);
        if ($thumb === false) {
            throw new RuntimeException('GD could not make a thumbnail.');
        }
        $out = ['main' => self::webp($img, 80), 'thumb' => self::webp($thumb, 75), 'width' => imagesx($img), 'height' => imagesy($img)];
        imagedestroy($img);
        imagedestroy($thumb);

        return $out;
    }

    private static function webp(\GdImage $img, int $quality): string
    {
        ob_start();
        imagewebp($img, null, $quality);

        return (string) ob_get_clean();
    }

    private static function thumbKey(string $key): string
    {
        return (string) preg_replace('/\.webp$/', '_thumb.webp', $key);
    }

    /** Draws a simple placeholder photo: sky, building, windows and a "Demo photo" caption. */
    private function placeholder(string $category, string $area): \GdImage
    {
        $w = 960;
        $h = 640;
        $img = imagecreatetruecolor($w, $h);
        if ($img === false) {
            throw new RuntimeException('GD could not allocate an image.');
        }

        $skyTop = [$this->rng->getInt(90, 140), $this->rng->getInt(150, 190), $this->rng->getInt(215, 245)];
        for ($y = 0; $y < $h; $y++) {
            $t = $y / $h;
            $c = imagecolorallocate($img, (int) ($skyTop[0] + 90 * $t), (int) ($skyTop[1] + 50 * $t), min(255, (int) ($skyTop[2] + 10 * $t)));
            imageline($img, 0, $y, $w, $y, (int) $c);
        }

        $palette = [[234, 88, 12], [180, 83, 9], [148, 163, 184], [214, 211, 209], [120, 113, 108], [245, 222, 179]];
        [$r, $g, $b] = $palette[$this->rng->getInt(0, count($palette) - 1)];
        $wall = (int) imagecolorallocate($img, $r, $g, $b);
        $shade = (int) imagecolorallocate($img, (int) ($r * 0.75), (int) ($g * 0.75), (int) ($b * 0.75));
        $glass = (int) imagecolorallocate($img, 40, 60, 80);
        $ground = (int) imagecolorallocate($img, 96, 125, 70);

        $left = $this->rng->getInt(120, 260);
        $right = $w - $this->rng->getInt(120, 260);
        $top = $this->rng->getInt(90, 220);
        imagefilledrectangle($img, 0, $h - 90, $w, $h, $ground);
        imagefilledrectangle($img, $left, $top, $right, $h - 90, $wall);
        imagefilledrectangle($img, $right - 40, $top, $right, $h - 90, $shade);

        $cols = max(3, intdiv($right - $left - 60, 70));
        $rows = max(2, intdiv($h - 90 - $top - 40, 80));
        for ($row = 0; $row < $rows; $row++) {
            for ($col = 0; $col < $cols; $col++) {
                $x = $left + 25 + $col * 70;
                $y = $top + 25 + $row * 80;
                imagefilledrectangle($img, $x, $y, $x + 40, $y + 50, $glass);
            }
        }

        $band = (int) imagecolorallocatealpha($img, 15, 23, 42, 40);
        $white = (int) imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, $h - 44, $w, $h, $band);
        $caption = strtoupper('Demo photo  ' . $this->lookups->label(LookupTable::PROPERTY_CATEGORIES, $category) . '  ' . $area);
        imagestring($img, 5, 18, $h - 30, substr($caption, 0, 100), $white);

        return $img;
    }

    /** A random point within $radiusM of $centre (uniform over the disc). */
    private function scatter(GeoPoint $centre, int $radiusM): GeoPoint
    {
        $d = sqrt($this->float(0, 1)) * max(150, $radiusM);
        $angle = $this->float(0, 2 * M_PI);
        $dLat = ($d * cos($angle)) / 111_320;
        $dLng = ($d * sin($angle)) / (111_320 * max(cos(deg2rad($centre->lat)), 0.01));

        return new GeoPoint(round($centre->lat + $dLat, 7), round($centre->lng + $dLng, 7));
    }

    /** Uniform float in [$min, $max) (Randomizer::getFloat needs PHP 8.3). */
    private function float(float $min, float $max): float
    {
        return $min + ($max - $min) * ($this->rng->getInt(0, PHP_INT_MAX - 1) / PHP_INT_MAX);
    }

    private function chance(float $p): bool
    {
        return $this->float(0, 1) < $p;
    }

    /**
     * @template T
     * @param non-empty-list<T> $items
     * @return T
     */
    private function pick(array $items): mixed
    {
        return $items[$this->rng->getInt(0, count($items) - 1)];
    }

    /**
     * @param list<string> $items
     * @return list<string>
     */
    private function sample(array $items, int $n): array
    {
        return array_slice($this->rng->shuffleArray($items), 0, $n);
    }

    /** @param array<string, int> $weights */
    private function weighted(array $weights): string
    {
        $roll = $this->rng->getInt(1, max(1, array_sum($weights)));
        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return (string) $key;
            }
        }

        return (string) array_key_first($weights);
    }

    /**
     * @param array<string, scalar> $params
     * @return list<int>
     */
    private function ids(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @param non-empty-list<int> $ids Integers only, so inlining them is safe. */
    private function in(array $ids): string
    {
        return implode(',', array_map('intval', $ids));
    }

    private function safeDelete(string $key): void
    {
        try {
            $this->storage->delete($key);
        } catch (Throwable) {
            // A missing file is fine; the row is what mattered.
        }
    }
}
