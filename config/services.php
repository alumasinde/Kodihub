<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Database;
use App\Core\Http\FileSessionStore;
use App\Core\Http\Request;
use App\Core\Http\Session;
use App\Core\Http\SessionMiddleware;
use App\Core\Kernel;
use App\Core\Security\Csrf;
use App\Core\Security\FileRateStore;
use App\Core\Security\Hasher;
use App\Core\Security\SecretBox;
use App\Core\Security\RateLimit;
use App\Core\Security\RateStore;
use App\Core\Security\RedisRateStore;
use App\Core\Security\SecurityHeaders;
use App\Core\Security\TrustedProxy;
use App\Core\Security\Turnstile;
use App\Core\SystemController;
use App\Core\View;
use App\Modules\Accounts\AuthService;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\Http\LoginController;
use App\Modules\Accounts\Http\SecurityController;
use App\Modules\Accounts\LoginCodeRepository;
use App\Modules\Accounts\Middleware\AuthMiddleware;
use App\Modules\Accounts\Middleware\PermissionMiddleware;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Admin\AdminRepository;
use App\Modules\Admin\AdminService;
use App\Modules\Admin\Workspace;
use App\Modules\Admin\WorkspaceRepository;
use App\Modules\Admin\AuditRepository;
use App\Modules\Admin\Http\AdminController;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Buildings\BuildingService;
use App\Modules\Buildings\Http\BuildingsController;
use App\Modules\Buildings\Jobs\ComputePlaceDistancesJob;
use App\Modules\FieldOps\FieldInboundRouter;
use App\Modules\FieldOps\Http\FieldOpsController;
use App\Modules\FieldOps\OnboardingRepository;
use App\Modules\FieldOps\OnboardingService;
use App\Modules\Listings\Http\ListingsController;
use App\Modules\Listings\Http\MyListingsController;
use App\Modules\Listings\Http\MyHomeController;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Modules\Moderation\DuplicateGuard;
use App\Modules\Moderation\Http\ModerationController;
use App\Modules\Moderation\ModerationRepository;
use App\Modules\Moderation\ModerationService;
use App\Modules\Leads\Http\RevealController;
use App\Modules\Leads\LeadRepository;
use App\Modules\Leads\LeadService;
use App\Modules\Renewals\Http\RenewalController;
use App\Modules\Renewals\RenewalInboundRouter;
use App\Modules\Renewals\RenewalRepository;
use App\Modules\Renewals\RenewalService;
use App\Modules\Reports\Http\ReportController;
use App\Modules\Reports\ReportRepository;
use App\Modules\Reports\ReportService;
use App\Modules\Seo\AreaGuideRepository;
use App\Modules\Seo\AreaGuideService;
use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\Http\ContentController;
use App\Modules\Seo\LandmarkRepository;
use App\Modules\Seo\LandmarkService;
use App\Modules\Seo\Http\SeoController;
use App\Modules\Seo\SeoPageRepository;
use App\Modules\Seo\SeoPageResolver;
use App\Modules\Seo\SeoRefresh;
use App\Modules\Seo\SeoVocabulary;
use App\Modules\Seo\Sitemap;
use App\Shared\Audit\AuditLogger;
use App\Shared\Http\CurlHttpClient;
use App\Shared\Http\HttpClient;
use App\Shared\Notifications\Channels\SmsChannel;
use App\Shared\Notifications\Gateways\AfricasTalkingGateway;
use App\Shared\Notifications\Gateways\LogGateway;
use App\Shared\Notifications\Gateways\SmsGateway;
use App\Shared\Notifications\Http\SmsWebhookController;
use App\Shared\Notifications\Http\WebhookGuard;
use App\Shared\Notifications\InboundSmsService;
use App\Shared\Notifications\ButtonPayload;
use App\Shared\Notifications\InboundWhatsAppService;
use App\Shared\Notifications\Jobs\RouteInboundJob;
use App\Shared\Notifications\ReminderSettings;
use App\Shared\Notifications\WelcomePayloadRouter;
use App\Shared\Notifications\Jobs\SendNotificationJob;
use App\Shared\Notifications\NotificationPolicy;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\DevSmsFile;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\QuietHours;
use App\Shared\Notifications\SmsKeywords;
use App\Shared\Notifications\TemplateRenderer;
use App\Shared\Notifications\TemplateRepository;
use App\Shared\Notifications\Channels\WhatsAppChannel;
use App\Shared\Notifications\Gateways\LogWhatsAppGateway;
use App\Shared\Notifications\Gateways\MetaWhatsAppGateway;
use App\Shared\Notifications\Gateways\WhatsAppGateway;
use App\Shared\Notifications\Http\WhatsAppWebhookController;
use App\Shared\Notifications\WhatsAppConfig;
use App\Shared\Notifications\WhatsAppFallback;
use App\Shared\Notifications\WhatsAppPreferences;
use App\Shared\Notifications\WhatsAppRouting;
use App\Shared\Storage\R2\R2Config;
use App\Shared\Storage\R2\R2Storage;
use App\Shared\Storage\R2\SigV4;
use App\Shared\Storage\Http\FileController;
use App\Shared\Storage\Http\UploadController;
use App\Shared\Storage\Image\ImageProcessor;
use App\Shared\Storage\Jobs\ProcessPhotoJob;
use App\Shared\Storage\LocalStorage;
use App\Shared\Storage\MysqlStorage;
use App\Shared\Storage\Storage;
use App\Shared\Storage\StorageManager;
use App\Shared\Storage\Uploads\UploadRepository;
use App\Shared\Storage\Uploads\UploadService;
use App\Shared\Queue\JobRegistry;
use App\Shared\Queue\JobRepository;
use App\Shared\Queue\Jobs\HeartbeatJob;
use App\Shared\Queue\Queue;
use App\Shared\Lookups\FileLookupCache;
use App\Shared\Lookups\LookupCache;
use App\Shared\Lookups\LookupRepository;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\RedisLookupCache;
use App\Shared\Support\Clock;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\PublicId;
use App\Shared\Support\SystemClock;
use Twig\Environment;
use Twig\TwigFunction;

// Explicit factories; every dependency of the app is visible in this one file.
return [
    'db' => static function (Container $c): PDO {
        return Database::connect($c->get('config')->section('database'));
    },

    'redis' => static function (Container $c): Redis {
        if (!extension_loaded('redis')) {
            throw new RuntimeException('The redis extension is required when RATE_STORE=redis.');
        }
        $config = $c->get('config');
        $redis = new Redis();
        $redis->connect(
            $config->string('redis.host', '127.0.0.1'),
            $config->int('redis.port', 6379),
        );

        return $redis;
    },

    'view' => static function (Container $c): Environment {
        $kernel = $c->get(Kernel::class);
        assert($kernel instanceof Kernel);
        $twig = View::create($c->get('config'), $kernel->basePath());

        // csrf_token() and csp_nonce() read per-request state at render time.
        $twig->addFunction(new TwigFunction('csrf_token', static function () use ($c): string {
            $request = $c->has('request') ? $c->get('request') : null;
            $session = $request instanceof Request ? $request->attribute('session') : null;

            return $session instanceof Session ? $session->csrfToken() : '';
        }));
        // Hidden CSRF input for POST forms. Calling it starts a session, so only
        // render it inside forms that actually submit (anonymous GETs stay cookieless).
        $twig->addFunction(new TwigFunction('csrf_field', static function () use ($c): string {
            $request = $c->has('request') ? $c->get('request') : null;
            $session = $request instanceof Request ? $request->attribute('session') : null;
            $token = $session instanceof Session ? $session->csrfToken() : '';

            return '<input type="hidden" name="_token" value="' . htmlspecialchars($token, ENT_QUOTES) . '">';
        }, ['is_safe' => ['html']]));

        // viewer(): the signed-in user for nav chrome — null for guests. Lazily
        // resolved so public pages without a session cost nothing.
        $twig->addFunction(new TwigFunction('viewer', static function () use ($c): ?User {
            $request = $c->has('request') ? $c->get('request') : null;
            if (!$request instanceof Request) {
                return null;
            }
            $resolved = $request->attribute('user');
            if ($resolved instanceof User) {
                return $resolved; // an 'auth' route already ran the full check
            }
            $session = $request->attribute('session');
            $userId = $session instanceof Session ? $session->get('user_id') : null;
            if (!is_scalar($userId)) {
                return null;
            }
            $row = $c->get('accounts.sessions')->find($session->id());
            if (!is_array($row) || (int) $row['user_id'] !== (int) $userId) {
                return null; // signed out on another device
            }
            $user = $c->get('accounts.users')->find((int) $userId);

            // Same rules as the 'auth' middleware (idle, absolute age, staff
            // browser binding), so an expired session shows no account chrome.
            return $user !== null && !$user->isSuspended() && $c->get('auth')->sessionIsValid($user, $row, $request) ? $user : null;
        }));


        // workspace_nav(viewer): the signed-in area's sections and badges for app.twig (design §17).
        $twig->addFunction(new TwigFunction('workspace_nav', static function (User $user) use ($c): array {
            $request = $c->has('request') ? $c->get('request') : null;
            $workspace = $c->get('admin.workspace');
            assert($workspace instanceof Workspace);

            return $workspace->for($user, $request instanceof Request ? $request->path : '/');
        }));

        $twig->addFunction(new TwigFunction('csp_nonce', static function () use ($c): string {
            $request = $c->has('request') ? $c->get('request') : null;
            $nonce = $request instanceof Request ? $request->attribute('csp_nonce') : null;

            return is_string($nonce) ? $nonce : '';
        }));

        // Form options and labels from lookup tables: {% for w in lookups('water_sources') %}.
        $twig->addFunction(new TwigFunction('lookups', static function (string $table) use ($c): array {
            $lookups = $c->get('lookups');
            assert($lookups instanceof LookupService);

            return $lookups->rows($table);
        }));
        $twig->addFunction(new TwigFunction('lookup_label', static function (string $table, string $code) use ($c): string {
            $lookups = $c->get('lookups');
            assert($lookups instanceof LookupService);

            return $lookups->find($table, $code)->label ?? $code;
        }));

        return $twig;
    },

    'clock' => static fn (): Clock => new SystemClock(),

    'public_id' => static function (Container $c): PublicId {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new PublicId($clock);
    },

    // Engine-aware spatial SQL; reads the server version from the open connection.
    'spatial' => static function (Container $c): SpatialSql {
        $db = $c->get('db');
        assert($db instanceof PDO);

        return SpatialSql::detect($db);
    },

    // ---- SEO (design §15) -------------------------------------------------------------------

    'seo.areas' => static function (Container $c): AreaRepository {
        return new AreaRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'seo.vocabulary' => static function (Container $c): SeoVocabulary {
        $lookups = $c->get('lookups');
        assert($lookups instanceof LookupService);

        return new SeoVocabulary($c->get('config')->section('seo'), $lookups);
    },

    'seo.pages' => static function (Container $c): SeoPageRepository {
        return new SeoPageRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'seo.resolver' => static fn (Container $c): SeoPageResolver => new SeoPageResolver(
        $c->get('seo.vocabulary'),
        $c->get('seo.areas'),
    ),

    'seo.refresh' => static function (Container $c): SeoRefresh {
        $seo = $c->get('config')->section('seo');
        $gate = is_array($seo['index'] ?? null) ? $seo['index'] : [];

        return new SeoRefresh(
            static function () use ($c): PDO {
                $db = $c->get('db');
                assert($db instanceof PDO);

                return $db;
            },
            $c->get('seo.vocabulary'),
            $c->get('seo.areas'),
            $c->get('seo.pages'),
            (int) ($gate['min_live'] ?? 3),
            (int) ($gate['drop_after_days'] ?? 14),
        );
    },

    'seo.sitemap' => static function (Container $c): Sitemap {
        return new Sitemap(
            static function () use ($c): PDO {
                $db = $c->get('db');
                assert($db instanceof PDO);

                return $db;
            },
            $c->get('seo.vocabulary'),
            $c->get('seo.areas'),
            $c->get('seo.pages'),
            $c->get('seo.guides'),
            $c->get('seo.landmarks'),
            $c->get('listings.repository'),
            (int) ($c->get('config')->section('seo')['index']['min_live'] ?? 3),
        );
    },

    'controller.seo' =>static function (Container $c): SeoController {
        $config = $c->get('config');
        $kernel = $c->get(Kernel::class);
        assert($kernel instanceof Kernel);

        return new SeoController(
            $c->get('view'),
            $c->get('seo.resolver'),
            $c->get('seo.vocabulary'),
            $c->get('seo.areas'),
            $c->get('seo.pages'),
            $c->get('listings.repository'),
            $c->get('seo.sitemap'),
            $c->get('clock'),
            rtrim($config->string('app.url'), '/'),
            $config->string('app.env'),
            $kernel->basePath() . '/var/cache/sitemap.xml',
            $config->string('app.map.center', '-1.2085,36.7880'),
            $config->string('app.map.tile_url'),
            $c->get('seo.guides'),
            $c->get('seo.landmarks'),
            $c->get('seo.landmark_service'),
            (int) ($config->section('seo')['index']['min_live'] ?? 3),
        );
    },

    // ---- Content: area guides + landmarks (S3) ---------------------------------------------

    'seo.guides' => static function (Container $c): AreaGuideRepository {
        return new AreaGuideRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'seo.guide_service' => static function (Container $c): AreaGuideService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new AreaGuideService($c->get('seo.guides'), $c->get('audit'), $clock);
    },

    'seo.landmarks' => static function (Container $c): LandmarkRepository {
        return new LandmarkRepository(
            static function () use ($c): PDO {
                $db = $c->get('db');
                assert($db instanceof PDO);

                return $db;
            },
            $c->get('spatial'),
        );
    },

    'seo.landmark_service' => static function (Container $c): LandmarkService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);
        $gate = $c->get('config')->section('seo')['index'] ?? [];
        $gate = is_array($gate) ? $gate : [];

        return new LandmarkService(
            $c->get('seo.landmarks'),
            $c->get('listings.repository'),
            $c->get('seo.areas'),
            $c->get('lookups'),
            $c->get('audit'),
            $clock,
            (int) ($gate['min_live'] ?? 3),
            (int) ($gate['drop_after_days'] ?? 14),
        );
    },

    'controller.content' => static function (Container $c): ContentController {
        $config = $c->get('config');
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new ContentController(
            $c->get('view'),
            $c->get('seo.areas'),
            $c->get('seo.guides'),
            $c->get('seo.guide_service'),
            $c->get('seo.landmarks'),
            $c->get('seo.landmark_service'),
            $c->get('listings.repository'),
            $c->get('hasher'),
            $clock,
            $config->string('app.map.center', '-1.2085,36.7880'),
            $config->string('app.map.tile_url'),
        );
    },

    // Audit rows join the caller's transaction (same connection).
    'audit' => static function (Container $c): AuditLogger {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new AuditLogger(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $clock);
    },

    'queue.store' => static function (Container $c): JobRepository {
        return new JobRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    // Allow-list of job names from config/queue.php; handlers are built on first use.
    'queue.registry' => static function (Container $c): JobRegistry {
        /** @var array<string, array{handler: string, max_attempts?: int}> $jobs */
        $jobs = $c->get('config')->get('queue.jobs', []);

        return new JobRegistry($jobs, static fn (string $id): mixed => $c->get($id));
    },

    'queue' => static function (Container $c): Queue {
        $config = $c->get('config');
        $clock = $c->get('clock');
        assert($clock instanceof Clock);
        /** @var list<string> $queues */
        $queues = $config->get('queue.queues', ['default']);

        return new Queue(
            $c->get('queue.store'),
            $c->get('queue.registry'),
            $clock,
            $queues,
            $config->string('queue.default_queue', 'default'),
            $config->int('queue.max_payload_bytes', 65536),
        );
    },

    'job.system.heartbeat' => static function (Container $c): HeartbeatJob {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new HeartbeatJob($c->get('audit'), $clock);
    },

    // ---- Notifications (design §9) ------------------------------------------------------

    'secretbox' => static fn (Container $c): SecretBox => new SecretBox($c->get('config')->string('app.key')),

    'http.client' => static fn (): HttpClient => new CurlHttpClient(),

    // SMS_GATEWAY=log writes var/notifications.log; it is refused in production so codes never end up in a file.
    'sms.gateway' => static function (Container $c): SmsGateway {
        $config = $c->get('config');
        $gateway = $config->string('notifications.sms_gateway', 'log');

        if ($gateway === 'africastalking') {
            return new AfricasTalkingGateway(
                $c->get('http.client'),
                $config->string('notifications.africastalking.username'),
                $config->string('notifications.africastalking.api_key'),
                $config->string('notifications.africastalking.sender_id'),
            );
        }
        if ($gateway !== 'log') {
            throw new RuntimeException("Unknown SMS_GATEWAY '{$gateway}' (log | africastalking).");
        }
        if ($config->string('app.env') === 'production') {
            throw new RuntimeException('SMS_GATEWAY=log is not allowed in production.');
        }
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new LogGateway($config->string('notifications.log_file'), $clock);
    },

    'notifications.repository' => static function (Container $c): NotificationRepository {
        return new NotificationRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $c->get('lookups'));
    },

    'notifications.policy' => static function (Container $c): NotificationPolicy {
        /** @var array<string, array{critical?: bool, queue?: string, ttl?: int, whatsapp?: array<string, mixed>}> $templates */
        $templates = $c->get('config')->get('notifications.templates', []);

        return new NotificationPolicy($templates);
    },

    'notifications.keywords' => static fn (Container $c): SmsKeywords => new SmsKeywords($c->get('config')->string('app.sms.keyword')),

    'notifications' => static function (Container $c): NotificationService {
        $config = $c->get('config');
        $clock = $c->get('clock');
        assert($clock instanceof Clock);
        $whatsapp = $c->get('whatsapp.config');
        assert($whatsapp instanceof WhatsAppConfig);

        return new NotificationService(
            $c->get('notifications.repository'),
            new TemplateRenderer($c->get('notifications.templates'), ['app.name' => $config->string('app.name', 'KodiHub')]),
            $c->get('notifications.policy'),
            $c->get('notifications.quiet_hours'),
            $c->get('queue'),
            $c->get('secretbox'),
            $clock,
            $config->int('notifications.daily_cap', 5),
            $config->int('notifications.sms_max_segments', 3),
            $c->get('notifications.dev_file'),
            $whatsapp->enabled() ? $c->get('whatsapp.routing') : null,
        );
    },

    'notifications.templates' => static function (Container $c): TemplateRepository {
        /** @var array<string, string> $messages */
        $messages = $c->get('config')->section('messages');

        return new TemplateRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $messages);
    },

    'notifications.quiet_hours' => static fn (Container $c): QuietHours => new QuietHours(
        $c->get('config')->int('notifications.quiet_hours.start', 21),
        $c->get('config')->int('notifications.quiet_hours.end', 7),
    ),

    // ---- WhatsApp (design §18): off unless WHATSAPP_GATEWAY says otherwise ---------------

    'whatsapp.config' => static function (Container $c): WhatsAppConfig {
        $config = $c->get('config');
        /** @var array<string, mixed> $settings */
        $settings = $config->get('notifications.whatsapp', []);
        $whatsapp = new WhatsAppConfig($settings, $config->string('app.env'));
        $whatsapp->validate();

        return $whatsapp;
    },

    'whatsapp.gateway' => static function (Container $c): WhatsAppGateway {
        $whatsapp = $c->get('whatsapp.config');
        assert($whatsapp instanceof WhatsAppConfig);
        if ($whatsapp->gateway() === 'meta') {
            return new MetaWhatsAppGateway(
                $c->get('http.client'),
                $whatsapp->string('phone_number_id'),
                $whatsapp->string('waba_id'),
                $whatsapp->string('token'),
                $whatsapp->string('graph_version'),
            );
        }
        if ($whatsapp->gateway() !== 'log') {
            throw new RuntimeException('WhatsApp is off (WHATSAPP_GATEWAY=off).');
        }
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new LogWhatsAppGateway($c->get('config')->string('notifications.log_file'), $clock);
    },

    'whatsapp.preferences' => static function (Container $c): WhatsAppPreferences {
        $whatsapp = $c->get('whatsapp.config');
        assert($whatsapp instanceof WhatsAppConfig);

        return new WhatsAppPreferences(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $c->get('lookups'), $whatsapp->int('unreachable_after', 3), $whatsapp->int('unreachable_for', 2592000));
    },

    'whatsapp.routing' => static function (Container $c): WhatsAppRouting {
        $whatsapp = $c->get('whatsapp.config');
        assert($whatsapp instanceof WhatsAppConfig);

        return new WhatsAppRouting(
            $c->get('notifications.policy'),
            $c->get('notifications.templates'),
            $c->get('whatsapp.preferences'),
            $c->get('notifications.repository'),
            $c->get('whatsapp.payloads'),
            $c->get('config')->string('app.url'),
            $whatsapp->languages(),
            // Header photos must be ours: the public photo bucket, or the app itself (local storage).
            array_values(array_filter([$c->get('config')->string('storage.r2.public_url', ''), $c->get('config')->string('app.url', '')])),
        );
    },

    // Signs WhatsApp button payloads; the key is derived from APP_KEY.
    'whatsapp.payloads' => static fn (Container $c): ButtonPayload => new ButtonPayload($c->get('config')->string('app.key')),

    'whatsapp.inbound' => static function (Container $c): InboundWhatsAppService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new InboundWhatsAppService(
            $c->get('notifications.repository'),
            $c->get('notifications'),
            $c->get('whatsapp.preferences'),
            $c->get('notifications.keywords'),
            $c->get('queue'),
            $c->get('audit'),
            $clock,
        );
    },

    'whatsapp.fallback' => static function (Container $c): WhatsAppFallback {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new WhatsAppFallback(
            $c->get('notifications.repository'),
            $c->get('notifications.policy'),
            $c->get('whatsapp.preferences'),
            $c->get('notifications.quiet_hours'),
            $c->get('queue'),
            $clock,
        );
    },

    'controller.whatsapp_webhook' => static function (Container $c): WhatsAppWebhookController {
        $whatsapp = $c->get('whatsapp.config');
        assert($whatsapp instanceof WhatsAppConfig);
        if (!$whatsapp->enabled()) {
            throw \App\Core\Http\HttpException::notFound();
        }
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new WhatsAppWebhookController(
            $c->get('notifications.repository'),
            $c->get('whatsapp.fallback'),
            $c->get('whatsapp.preferences'),
            $c->get('whatsapp.inbound'),
            $clock,
            $whatsapp->string('app_secret'),
            $whatsapp->string('verify_token'),
            $whatsapp->string('phone_number_id'),
        );
    },

    // Dev only: every SMS also lands in sms.txt at once (codes readable without a worker). Never in production.
    'notifications.dev_file' => static function (Container $c): ?DevSmsFile {
        $config = $c->get('config');
        $file = $config->string('notifications.dev_file', '');
        if ($file === '' || $config->string('app.env') === 'production') {
            return null;
        }

        return new DevSmsFile($file);
    },

    'notifications.inbound' => static function (Container $c): InboundSmsService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new InboundSmsService(
            $c->get('notifications.repository'),
            $c->get('notifications'),
            $c->get('notifications.keywords'),
            $c->get('queue'),
            $c->get('audit'),
            $clock,
        );
    },

    // Modules that claim inbound replies, in order: FieldOps consent YES/NO (M12),
    // Renewals 1/2 (M13). Unclaimed replies get the help SMS.
    'notifications.routers' => static function (Container $c): array {
        // Order matters: a caretaker's YES to a consent ask is FieldOps', never an alert's.
        return [$c->get('fieldops.inbound_router'), $c->get('renewals.inbound_router'), $c->get('alerts.inbound_router')];
    },

    // WhatsApp button taps, one router per payload kind (ButtonPayload).
    'notifications.payload_routers' => static function (Container $c): array {
        return [
            $c->get('fieldops.inbound_router'),
            $c->get('renewals.inbound_router'),
            $c->get('alerts.inbound_router'),
            new WelcomePayloadRouter($c->get('whatsapp.inbound')),
        ];
    },

    'job.notification.send' => static function (Container $c): SendNotificationJob {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        $whatsapp = $c->get('whatsapp.config');
        assert($whatsapp instanceof WhatsAppConfig);
        $channels = ['sms' => new SmsChannel($c->get('sms.gateway'))];
        if ($whatsapp->enabled()) {
            $channels['whatsapp'] = new WhatsAppChannel($c->get('whatsapp.gateway'));
        }

        return new SendNotificationJob(
            $c->get('notifications.repository'),
            $c->get('notifications.policy'),
            $channels,
            $c->get('secretbox'),
            $clock,
            $c->get('config')->int('queue.jobs.notification.send.max_attempts', 5),
            $whatsapp->enabled() ? $c->get('whatsapp.fallback') : null,
            $whatsapp->int('fallback_after', 900),
        );
    },

    'job.notification.inbound' => static function (Container $c): RouteInboundJob {
        /** @var list<\App\Shared\Notifications\InboundRouter> $routers */
        $routers = $c->get('notifications.routers');
        /** @var list<\App\Shared\Notifications\PayloadRouter> $payloadRouters */
        $payloadRouters = $c->get('notifications.payload_routers');

        return new RouteInboundJob(
            $c->get('notifications.repository'),
            $c->get('notifications'),
            $c->get('notifications.keywords'),
            $routers,
            $payloadRouters,
            $c->get('whatsapp.payloads'),
        );
    },

    'webhook.guard' => static function (Container $c): WebhookGuard {
        $config = $c->get('config');
        /** @var list<string> $ips */
        $ips = $config->get('security.webhooks.allowed_ips', []);

        return new WebhookGuard($ips, $config->string('security.webhooks.secret'), $config->string('app.env'));
    },

    'controller.sms_webhook' => static function (Container $c): SmsWebhookController {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new SmsWebhookController(
            $c->get('webhook.guard'),
            $c->get('notifications.inbound'),
            $c->get('notifications.repository'),
            $clock,
        );
    },

    // ---- Storage and uploads (design §7) -------------------------------------------------

    // Every driver stays reachable: each file remembers the driver it was written to.
    // R2 joins when it is configured (or chosen; then a missing value fails here, at first use).
    'storage.manager' => static function (Container $c): StorageManager {
        $config = $c->get('config');
        $clock = $c->get('clock');
        assert($clock instanceof Clock);
        $default = $config->string('storage.driver', 'local');

        $factories = [
            'local' => static fn (): Storage => new LocalStorage($config->string('storage.local.path')),
            'mysql' => static fn (): Storage => new MysqlStorage(static function () use ($c): PDO {
                $db = $c->get('db');
                assert($db instanceof PDO);

                return $db;
            }, $clock),
        ];
        $r2 = $c->get('storage.r2.config');
        assert($r2 instanceof R2Config);
        if ($default === 'r2' || $r2->configured()) {
            $r2->validate();
            $factories['r2'] = static fn (): Storage => new R2Storage(
                new CurlHttpClient(5, $config->int('storage.r2.timeout', 60)),
                new SigV4($r2->string('access_key_id'), $r2->string('secret_access_key')),
                $clock,
                $r2->string('account_id'),
                $r2->string('bucket'),
                $r2->string('incoming_bucket'),
                $r2->string('public_url'),
            );
        }
        // Default first, so /files/{key} looks there first.
        if (isset($factories[$default])) {
            $factories = [$default => $factories[$default]] + $factories;
        }

        return new StorageManager($factories, $default);
    },

    'storage.r2.config' => static function (Container $c): R2Config {
        $config = $c->get('config');
        /** @var array<string, mixed> $settings */
        $settings = $config->get('storage.r2', []);

        return new R2Config($settings, $config->string('app.env'));
    },

    'storage' => static function (Container $c): Storage {
        $manager = $c->get('storage.manager');
        assert($manager instanceof StorageManager);

        return $manager->default();
    },

    'image.processor' => static function (Container $c): ImageProcessor {
        $config = $c->get('config');
        /** @var list<string> $mimes */
        $mimes = $config->get('storage.upload.mimes', ['image/jpeg', 'image/png', 'image/webp']);

        return new ImageProcessor(
            $config->int('storage.upload.max_bytes', 8388608),
            $mimes,
            $config->int('storage.upload.max_megapixels', 40),
            $config->int('storage.upload.max_side', 1280),
            $config->int('storage.upload.thumb_side', 320),
            $config->int('storage.upload.webp_quality', 80),
        );
    },

    'uploads.repository' => static function (Container $c): UploadRepository {
        return new UploadRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $c->get('lookups'));
    },

    'uploads' => static function (Container $c): UploadService {
        $config = $c->get('config');
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        /** @var list<string> $mimes */
        $mimes = $config->get('storage.upload.mimes', ['image/jpeg', 'image/png', 'image/webp']);

        return new UploadService(
            $c->get('uploads.repository'),
            $c->get('storage.manager'),
            $c->get('image.processor'),
            $c->get('queue'),
            $c->get('audit'),
            $c->get('public_id'),
            $clock,
            $config->int('storage.upload.ttl', 300),
            $config->int('storage.upload.max_open', 20),
            $config->int('storage.upload.max_bytes', 8388608),
            $mimes,
        );
    },

    'job.photo.process' => static fn (Container $c): ProcessPhotoJob => new ProcessPhotoJob($c->get('uploads')),

    'controller.uploads' => static function (Container $c): UploadController {
        $config = $c->get('config');
        /** @var list<string> $mimes */
        $mimes = $config->get('storage.upload.mimes', []);

        return new UploadController(
            $c->get('uploads'),
            $config->int('storage.upload.max_bytes', 8388608),
            $mimes,
        );
    },

    'controller.files' => static fn (Container $c): FileController => new FileController($c->get('storage.manager')),

    'lookups.cache' => static function (Container $c): LookupCache {
        $config = $c->get('config');

        if ($config->string('lookups.cache', 'file') === 'redis') {
            return new RedisLookupCache($c->get('redis'));
        }

        return new FileLookupCache($config->string('lookups.file'));
    },

    // The database connection opens only on a cache miss.
    'lookups' => static function (Container $c): LookupService {
        $cache = $c->get('lookups.cache');
        assert($cache instanceof LookupCache);

        return new LookupService(
            new LookupRepository(static function () use ($c): PDO {
                $db = $c->get('db');
                assert($db instanceof PDO);

                return $db;
            }),
            $cache,
            $c->get('config')->int('lookups.ttl', 3600),
        );
    },

    'hasher' => static fn (Container $c): Hasher => new Hasher($c->get('config')->string('app.key')),

    'turnstile' => static function (Container $c): Turnstile {
        $config = $c->get('config');

        return new Turnstile(
            $config->string('security.turnstile.secret'),
            $config->string('security.turnstile.site_key'),
            $config->string('app.env'),
        );
    },

    'rate.store' => static function (Container $c): RateStore {
        $kernel = $c->get(Kernel::class);
        assert($kernel instanceof Kernel);

        if ($c->get('config')->string('security.rate_store', 'file') === 'redis') {
            return new RedisRateStore($c->get('redis'));
        }

        return new FileRateStore($kernel->basePath() . '/var/ratelimit');
    },

    'session.store' => static function (Container $c): FileSessionStore {
        $kernel = $c->get(Kernel::class);
        assert($kernel instanceof Kernel);

        return new FileSessionStore($kernel->basePath() . '/var/sessions');
    },

    'middleware.trusted_proxy' => static function (Container $c): TrustedProxy {
        return new TrustedProxy($c->get('config')->section('security')['trusted_proxies'] ?? []);
    },

    'middleware.security_headers' => static function (Container $c): SecurityHeaders {
        $config = $c->get('config');
        $tileUrl = $config->string('app.map.tile_url');
        $host = parse_url(str_replace('{s}.', '', $tileUrl), PHP_URL_HOST);
        // R2: photos load from R2_PUBLIC_URL; with STORAGE_DRIVER=r2 the browser also PUTs to the R2 API.
        $r2 = $c->get('storage.r2.config');
        assert($r2 instanceof R2Config);
        $imgHosts = $r2->configured() && $r2->publicOrigin() !== '' ? [$r2->publicOrigin()] : [];
        $connectHosts = $config->string('storage.driver') === 'r2' && $r2->configured() ? ['https://' . $r2->apiHost()] : [];

        return new SecurityHeaders(
            str_starts_with($config->string('app.url'), 'https://'),
            is_string($host) ? $host : '',
            $config->string('security.turnstile.site_key') !== '',
            $config->string('app.env') !== 'production',
            $imgHosts,
            $connectHosts,
        );
    },

    'middleware.rate' => static function (Container $c): RateLimit {
        $policies = $c->get('config')->section('security')['rate_limits'] ?? [];

        return new RateLimit($c->get('rate.store'), $c->get('hasher'), is_array($policies) ? $policies : []);
    },

    'middleware.session' => static function (Container $c): SessionMiddleware {
        $session = $c->get('config')->section('security')['session'] ?? [];

        return new SessionMiddleware(
            $c->get('session.store'),
            is_string($session['cookie'] ?? null) ? $session['cookie'] : 'KH_SID',
            (bool) ($session['secure'] ?? true),
            (int) ($session['lifetime'] ?? 604800),
        );
    },

    'middleware.csrf' => static function (Container $c): Csrf {
        $csrf = $c->get('config')->section('security')['csrf'] ?? [];

        $skip = is_array($csrf['skip_prefixes'] ?? null) ? $csrf['skip_prefixes'] : ['/hooks/'];

        return new Csrf(
            is_string($csrf['field'] ?? null) ? $csrf['field'] : '_token',
            array_values(array_filter($skip, 'is_string')),
        );
    },

    // ---- Accounts (design §8) -------------------------------------------------------------

    'accounts.users' => static function (Container $c): UserRepository {
        return new UserRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $c->get('lookups'));
    },

    'accounts.login_codes' => static function (Container $c): LoginCodeRepository {
        return new LoginCodeRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'accounts.sessions' => static function (Container $c): AuthSessionRepository {
        return new AuthSessionRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'auth' => static function (Container $c): AuthService {
        $config = $c->get('config');
        $clock = $c->get('clock');
        assert($clock instanceof Clock);
        $loginCode = $config->section('security')['login_code'] ?? [];
        $session = $config->section('security')['session'] ?? [];

        return new AuthService(
            $c->get('accounts.users'),
            $c->get('accounts.login_codes'),
            $c->get('accounts.sessions'),
            $c->get('notifications'),
            $c->get('hasher'),
            $c->get('secretbox'),
            $c->get('public_id'),
            $c->get('audit'),
            $clock,
            (int) ($loginCode['ttl'] ?? 300),
            (int) ($loginCode['max_attempts'] ?? 5),
            (int) ($loginCode['lockout'] ?? 1800),
            (int) ($session['idle_timeout_staff'] ?? 1800),
            (int) ($session['idle_timeout_caretaker'] ?? 604800),
            (int) ($session['max_age_staff'] ?? 43200),
            (int) ($session['max_age_caretaker'] ?? 2592000),
        );
    },

    'middleware.auth' => static function (Container $c): AuthMiddleware {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new AuthMiddleware($c->get('accounts.users'), $c->get('accounts.sessions'), $c->get('auth'), $clock);
    },

    // Same resolution, but anonymous requests pass through (listing previews for owners).
    'middleware.auth_optional' => static function (Container $c): AuthMiddleware {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new AuthMiddleware($c->get('accounts.users'), $c->get('accounts.sessions'), $c->get('auth'), $clock, required: false);
    },

    'middleware.perm' => static fn (): PermissionMiddleware => new PermissionMiddleware(),

    'controller.login' => static function (Container $c): LoginController {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new LoginController(
            $c->get('view'),
            $c->get('auth'),
            $c->get('accounts.users'),
            $c->get('turnstile'),
            $clock,
            $c->get('config')->string('app.name', 'KodiHub'),
        );
    },

    'controller.security' => static fn (Container $c): SecurityController => new SecurityController($c->get('view'), $c->get('auth')),

    // ---- Buildings (design §5, §10 flow D) -----------------------------------------------

    'buildings.repository' => static function (Container $c): BuildingRepository {
        return new BuildingRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $c->get('spatial'));
    },

    'buildings.service' => static function (Container $c): BuildingService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new BuildingService(
            $c->get('buildings.repository'),
            $c->get('queue'),
            $c->get('public_id'),
            $c->get('audit'),
            $clock,
        );
    },

    'controller.buildings' => static function (Container $c): BuildingsController {
        $config = $c->get('config');

        return new BuildingsController(
            $c->get('view'),
            $c->get('buildings.service'),
            $c->get('buildings.repository'),
            $c->get('lookups'),
            $c->get('seo.areas'),
            $c->get('hasher'),
            $config->string('app.map.center', '-1.2085,36.7880'),
            $config->string('app.map.tile_url'),
        );
    },

    // Nearest place per type (design flow D); queued by BuildingService on every save.
    'job.buildings.place_distances' => static function (Container $c): ComputePlaceDistancesJob {
        return new ComputePlaceDistancesJob($c->get('buildings.repository'), $c->get('lookups'));
    },

    // ---- Listings (design §6 live rule, §11 public routes) --------------------------------

    'listings.repository' => static function (Container $c): ListingRepository {
        return new ListingRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $c->get('spatial'), $c->get('lookups'));
    },

    'listings.service' => static function (Container $c): ListingService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new ListingService(
            $c->get('listings.repository'),
            $c->get('uploads.repository'),
            $c->get('moderation.duplicates'),
            $c->get('lookups'),
            $c->get('public_id'),
            $c->get('audit'),
            $clock,
        );
    },

    'controller.listings' => static function (Container $c): ListingsController {
        $config = $c->get('config');

        return new ListingsController(
            $c->get('view'),
            $c->get('listings.repository'),
            $c->get('buildings.repository'),
            $c->get('seo.pages'),
            $c->get('seo.areas'),
            $c->get('seo.vocabulary'),
            $c->get('lookups'),
            $c->get('clock'),
            $config->string('app.map.center', '-1.2085,36.7880'),
            $config->string('app.map.tile_url'),
            rtrim($config->string('app.url'), '/'),
            (int) ($config->section('seo')['taken_grace_days'] ?? 30),
            $c->get('seo.guides'),
            (int) ($config->section('seo')['index']['min_live'] ?? 3),
        );
    },

    'controller.my_listings' => static function (Container $c): MyListingsController {
        return new MyListingsController(
            $c->get('view'),
            $c->get('listings.repository'),
            $c->get('buildings.repository'),
            $c->get('listings.service'),
            $c->get('lookups'),
            $c->get('hasher'),
            $c->get('clock'),
            $c->get('leads.repository'),
        );
    },

    'controller.my_home' => static function (Container $c): MyHomeController {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new MyHomeController(
            $c->get('view'),
            $c->get('listings.repository'),
            $c->get('leads.repository'),
            $c->get('renewals.service'),
            $c->get('auth'),
            $c->get('accounts.sessions'),
            $c->get('hasher'),
            $clock,
            $c->get('notifications.reminders'),
        );
    },

    // ---- Alerts (design §16) ----------------------------------------------------------------

    'alerts.repository' => static function (Container $c): \App\Modules\Alerts\AlertRepository {
        return new \App\Modules\Alerts\AlertRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        }, $c->get('spatial'), $c->get('lookups'));
    },

    'alerts.service' => static function (Container $c): \App\Modules\Alerts\AlertService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new \App\Modules\Alerts\AlertService(
            $c->get('alerts.repository'),
            $c->get('notifications'),
            $c->get('notifications.repository'),
            $c->get('audit'),
            $clock,
            $c->get('config')->string('app.url'),
            $c->get('config')->string('app.key'),
        );
    },

    'alerts.matcher' => static function (Container $c): \App\Modules\Alerts\AlertMatcher {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new \App\Modules\Alerts\AlertMatcher(
            $c->get('alerts.repository'),
            $c->get('alerts.service'),
            $c->get('listings.repository'),
            $c->get('notifications'),
            $c->get('storage'),
            $clock,
            $c->get('config')->string('app.url'),
        );
    },

    'alerts.inbound_router' => static fn (Container $c): \App\Modules\Alerts\AlertsInboundRouter
        => new \App\Modules\Alerts\AlertsInboundRouter($c->get('alerts.service')),

    'controller.alerts' => static function (Container $c): \App\Modules\Alerts\Http\AlertController {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new \App\Modules\Alerts\Http\AlertController(
            $c->get('view'),
            $c->get('alerts.service'),
            $c->get('alerts.repository'),
            new \App\Modules\Alerts\AlertCriteriaFactory($c->get('lookups'), $c->get('seo.areas'), $c->get('seo.landmarks')),
            $c->get('listings.repository'),
            $c->get('lookups'),
            $c->get('turnstile'),
            $c->get('hasher'),
            $clock,
            $c->get('whatsapp.config')->enabled(),
        );
    },

    'notifications.reminders' => static function (Container $c): ReminderSettings {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);
        $whatsapp = $c->get('whatsapp.config');
        assert($whatsapp instanceof WhatsAppConfig);

        return new ReminderSettings(
            $c->get('whatsapp.preferences'),
            $c->get('notifications.repository'),
            $c->get('notifications'),
            $c->get('notifications.templates'),
            $c->get('audit'),
            $clock,
            $whatsapp->enabled(),
        );
    },

    // ---- FieldOps (design §10 flow A) ---------------------------------------------------------

    'fieldops.onboardings' => static function (Container $c): OnboardingRepository {
        return new OnboardingRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'fieldops.service' => static function (Container $c): OnboardingService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new OnboardingService(
            $c->get('accounts.users'),
            $c->get('buildings.repository'),
            $c->get('listings.repository'),
            $c->get('listings.service'),
            $c->get('fieldops.onboardings'),
            $c->get('lookups'),
            $c->get('notifications'),
            $c->get('public_id'),
            $c->get('audit'),
            $clock,
            $c->get('whatsapp.config')->enabled() ? $c->get('whatsapp.preferences') : null,
        );
    },

    'fieldops.inbound_router' => static function (Container $c): FieldInboundRouter {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);
        $db = $c->get('db');
        assert($db instanceof PDO);

        return new FieldInboundRouter(
            $c->get('fieldops.onboardings'),
            $c->get('listings.repository'),
            $c->get('lookups'),
            $c->get('audit'),
            $clock,
            $db,
        );
    },

    'controller.fieldops' => static function (Container $c): FieldOpsController {
        $config = $c->get('config');

        return new FieldOpsController(
            $c->get('view'),
            $c->get('fieldops.service'),
            $c->get('fieldops.onboardings'),
            $c->get('lookups'),
            $c->get('seo.areas'),
            $c->get('hasher'),
            $config->string('app.map.center', '-1.2085,36.7880'),
            $config->string('app.map.tile_url'),
            $c->get('whatsapp.config')->enabled(),
        );
    },

    // Design pipeline order: TrustedProxy -> SecurityHeaders -> RateLimit -> Session -> Csrf.
    // Auth and Permission are route middleware (M9), not global.
    'middleware.global' => static fn (Container $c): array => [
        $c->get('middleware.trusted_proxy'),
        $c->get('middleware.security_headers'),
        $c->get('middleware.rate'),
        $c->get('middleware.session'),
        $c->get('middleware.csrf'),
    ],

    'renewals.repository' => static function (Container $c): RenewalRepository {
        return new RenewalRepository(static fn (): PDO => $c->get('db'), $c->get('lookups'));
    },

    'renewals.service' => static function (Container $c): RenewalService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);
        $config = $c->get('config');
        $cfg = $config->section('renewals');

        return new RenewalService(
            $c->get('renewals.repository'),
            $c->get('listings.repository'),
            $c->get('reports.repository'),
            $c->get('accounts.users'),
            $c->get('notifications'),
            $c->get('audit'),
            $clock,
            rtrim($config->string('app.url'), '/'),
            (int) ($cfg['ask_after_days'] ?? 6),
            (int) ($cfg['give_up_after_days'] ?? 14),
            (int) ($cfg['open_hours'] ?? 72),
            (int) ($cfg['link_ttl_days'] ?? 7),
        );
    },

    'renewals.inbound_router' => static function (Container $c): RenewalInboundRouter {
        return new RenewalInboundRouter($c->get('renewals.service'));
    },

    'controller.renewals' => static function (Container $c): RenewalController {
        return new RenewalController($c->get('view'), $c->get('renewals.service'), $c->get('hasher'));
    },

    'reports.repository' => static function (Container $c): ReportRepository {
        return new ReportRepository(static fn (): PDO => $c->get('db'), $c->get('lookups'));
    },

    'reports.service' => static function (Container $c): ReportService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new ReportService(
            $c->get('reports.repository'),
            $c->get('listings.repository'),
            $c->get('accounts.users'),
            $c->get('renewals.service'),
            $c->get('lookups'),
            $c->get('audit'),
            $clock,
        );
    },

    'controller.reports' => static function (Container $c): ReportController {
        return new ReportController($c->get('view'), $c->get('reports.service'), $c->get('listings.repository'), $c->get('hasher'));
    },

    'leads.repository' => static function (Container $c): LeadRepository {
        return new LeadRepository(static fn (): PDO => $c->get('db'), $c->get('lookups'));
    },

    'leads.service' => static function (Container $c): LeadService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new LeadService($c->get('leads.repository'), $clock);
    },

    'controller.leads' => static function (Container $c): RevealController {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new RevealController($c->get('view'), $c->get('leads.service'), $c->get('listings.repository'), $c->get('hasher'), $clock);
    },

    // ---- Moderation (design §8 anti-fraud: probation queue, content filter, duplicates) ---

    'moderation.repository' => static function (Container $c): ModerationRepository {
        return new ModerationRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'moderation.duplicates' => static fn (Container $c): DuplicateGuard => new DuplicateGuard($c->get('moderation.repository')),

    'moderation.service' => static function (Container $c): ModerationService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new ModerationService(
            $c->get('moderation.repository'),
            $c->get('listings.repository'),
            $c->get('accounts.users'),
            $c->get('notifications'),
            $c->get('audit'),
            $clock,
        );
    },

    'controller.moderation' => static fn (Container $c): ModerationController => new ModerationController(
        $c->get('view'),
        $c->get('moderation.repository'),
        $c->get('moderation.service'),
        $c->get('hasher'),
    ),

    // ---- Admin (design §11 /admin: back office, suspend, audit views) --------------------------

    'admin.repository' => static function (Container $c): AdminRepository {
        return new AdminRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'admin.workspace_counts' => static fn (Container $c): WorkspaceRepository => new WorkspaceRepository(static function () use ($c): PDO {
        $db = $c->get('db');
        assert($db instanceof PDO);

        return $db;
    }),

    'admin.workspace' => static fn (Container $c): Workspace => new Workspace($c->get('admin.workspace_counts')),

    'admin.audit' => static function (Container $c): AuditRepository {
        return new AuditRepository(static function () use ($c): PDO {
            $db = $c->get('db');
            assert($db instanceof PDO);

            return $db;
        });
    },

    'admin.service' => static function (Container $c): AdminService {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new AdminService(
            $c->get('accounts.users'),
            $c->get('accounts.sessions'),
            $c->get('notifications'),
            $c->get('audit'),
            $c->get('lookups'),
            $clock,
        );
    },

    'controller.admin' => static function (Container $c): AdminController {
        $clock = $c->get('clock');
        assert($clock instanceof Clock);

        return new AdminController(
            $c->get('view'),
            $c->get('admin.repository'),
            $c->get('admin.audit'),
            $c->get('admin.service'),
            $c->get('accounts.users'),
            $c->get('listings.repository'),
            $c->get('hasher'),
            $clock,
            $c->get('admin.workspace_counts'),
        );
    },

    'controller.system' => static function (Container $c): SystemController {
        return new SystemController($c->get('view'));
    },
];
