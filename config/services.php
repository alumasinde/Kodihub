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
use App\Core\Security\RateLimit;
use App\Core\Security\RateStore;
use App\Core\Security\RedisRateStore;
use App\Core\Security\SecurityHeaders;
use App\Core\Security\TrustedProxy;
use App\Core\Security\Turnstile;
use App\Core\SystemController;
use App\Core\View;
use App\Shared\Audit\AuditLogger;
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

        return new SecurityHeaders(
            str_starts_with($config->string('app.url'), 'https://'),
            is_string($host) ? $host : '',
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

    // Design pipeline order: TrustedProxy -> SecurityHeaders -> RateLimit -> Session -> Csrf.
    // Auth and Permission are route middleware (M9), not global.
    'middleware.global' => static fn (Container $c): array => [
        $c->get('middleware.trusted_proxy'),
        $c->get('middleware.security_headers'),
        $c->get('middleware.rate'),
        $c->get('middleware.session'),
        $c->get('middleware.csrf'),
    ],

    'controller.system' => static function (Container $c): SystemController {
        return new SystemController($c->get('view'));
    },
];
