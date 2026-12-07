<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Security\Turnstile;
use App\Modules\Accounts\AuthError;
use App\Modules\Accounts\AuthService;
use App\Modules\Accounts\Totp;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use Twig\Environment;

/**
 * GET  /login          phone form (Turnstile + honeypot + min fill time)
 * POST /login/code     sends the SMS code
 * GET  /login/password staff: email + password form (alternative to the SMS code)
 * POST /login/password checks it; continues to /login/totp
 * GET  /login/verify   code form
 * POST /login/verify   checks the code; staff continue to /login/totp
 * GET  /login/totp     authenticator challenge (or first-time enrollment)
 * POST /login/totp     TOTP confirm → signed in
 * POST /logout
 */
final class LoginController
{
    /** Anti-spam: minimum seconds between rendering and submitting the phone form. */
    private const MIN_FILL_SECONDS = 2;

    public function __construct(
        private readonly Environment $view,
        private readonly AuthService $auth,
        private readonly UserRepository $users,
        private readonly Turnstile $turnstile,
        private readonly Clock $clock,
        private readonly string $appName,
    ) {
    }

    /** @param array<string, string> $vars */
    public function form(Request $request, array $vars): Response
    {
        return $this->page('pages/login.twig', $request, [
            'next' => $this->safeNext($request),
            'rendered_at' => $this->clock->now()->getTimestamp(),
        ]);
    }

    /** @param array<string, string> $vars */
    public function sendCode(Request $request, array $vars): Response
    {
        $session = $this->session($request);
        $next = $this->safeNext($request);
        $fail = fn (string $error): Response => $this->page('pages/login.twig', $request, [
            'error' => $error,
            'next' => $next,
            'phone' => $request->input('phone', ''),
            'rendered_at' => $this->clock->now()->getTimestamp(),
        ], 422);

        // Honeypot: humans never see or fill 'website'.
        if ((string) $request->input('website', '') !== '') {
            return Response::redirect('/login');
        }
        // Bots submit instantly; the form carries the render timestamp.
        $renderedAt = (int) $request->input('rendered_at', '0');
        if ($renderedAt <= 0 || $this->clock->now()->getTimestamp() - $renderedAt < self::MIN_FILL_SECONDS) {
            return $fail('Please wait a moment and try again.');
        }

        $phone = Phone::tryParse($request->input('phone'));
        if ($phone === null) {
            return $fail('Enter a valid Kenyan mobile number, e.g. 0712 345 678.');
        }
        if (!$this->turnstile->verify($request->input('cf-turnstile-response'), $request->clientIp())) {
            return $fail('The anti-bot check failed. Please try again.');
        }

        try {
            $this->auth->requestCode($phone, $request);
        } catch (AuthError $e) {
            return $fail($e->getMessage());
        }

        $session->set('login_phone', $phone->e164());
        $session->set('login_next', $next);

        return Response::redirect('/login/verify');
    }

    /** @param array<string, string> $vars */
    public function passwordForm(Request $request, array $vars): Response
    {
        return $this->page('pages/password.twig', $request, [
            'next' => $this->safeNext($request),
            'rendered_at' => $this->clock->now()->getTimestamp(),
        ]);
    }

    /** @param array<string, string> $vars */
    public function password(Request $request, array $vars): Response
    {
        $next = $this->safeNext($request);
        $email = $request->input('email', '');
        $fail = fn (string $error): Response => $this->page('pages/password.twig', $request, [
            'error' => $error,
            'next' => $next,
            'email' => is_string($email) ? mb_substr($email, 0, 190) : '',
            'rendered_at' => $this->clock->now()->getTimestamp(),
        ], 422);

        if ((string) $request->input('website', '') !== '') {
            return Response::redirect('/login/password');
        }
        $renderedAt = (int) $request->input('rendered_at', '0');
        if ($renderedAt <= 0 || $this->clock->now()->getTimestamp() - $renderedAt < self::MIN_FILL_SECONDS) {
            return $fail('Please wait a moment and try again.');
        }
        if (!$this->turnstile->verify($request->input('cf-turnstile-response'), $request->clientIp())) {
            return $fail('The anti-bot check failed. Please try again.');
        }

        $password = $request->body['password'] ?? '';
        try {
            $user = $this->auth->checkPassword($email, is_string($password) ? $password : '', $request);
        } catch (AuthError $e) {
            return $fail($e->getMessage());
        }

        // Same second step as the SMS route: no session until TOTP passes.
        $session = $this->session($request);
        $session->set('login_next', $next);
        $session->set('login_method', 'password');
        $session->set('totp_user_id', $user->id);
        if (!$user->totpEnrolled) {
            $session->set('totp_enroll_secret', Totp::generateSecret());
        }

        return Response::redirect('/login/totp');
    }

    /** @param array<string, string> $vars */
    public function verifyForm(Request $request, array $vars): Response
    {
        $phone = $this->pendingPhone($request);
        if ($phone === null) {
            return Response::redirect('/login');
        }

        return $this->page('pages/verify.twig', $request, [
            'phone' => $phone->national(),
            'new_user' => $this->users->findByPhone($phone) === null,
        ]);
    }

    /** @param array<string, string> $vars */
    public function verify(Request $request, array $vars): Response
    {
        $phone = $this->pendingPhone($request);
        if ($phone === null) {
            return Response::redirect('/login');
        }

        $newUser = $this->users->findByPhone($phone) === null;
        $fail = fn (string $error): Response => $this->page('pages/verify.twig', $request, [
            'error' => $error,
            'phone' => $phone->national(),
            'new_user' => $newUser,
        ], 422);

        $code = trim((string) $request->input('code', ''));
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return $fail('The code is the 6 digits in the SMS.');
        }

        try {
            $user = $this->auth->verify(
                $phone,
                $code,
                $request,
                (string) $request->input('first_name', ''),
                (string) $request->input('last_name', ''),
            );
        } catch (AuthError $e) {
            return $fail($e->getMessage());
        }

        if ($user->isStaff()) {
            // Second factor: staff can't be signed in until TOTP passes.
            $this->session($request)->set('login_method', 'sms');
            $this->session($request)->set('totp_user_id', $user->id);
            if (!$user->totpEnrolled) {
                $this->session($request)->set('totp_enroll_secret', Totp::generateSecret());
            }

            return Response::redirect('/login/totp');
        }

        $this->auth->login($user, $this->session($request), $request);

        return Response::redirect($this->consumeNext($request, $user));
    }

    /** @param array<string, string> $vars */
    public function totpForm(Request $request, array $vars): Response
    {
        $pending = $this->pendingTotpUser($request);
        if ($pending === null) {
            return Response::redirect('/login');
        }

        return $this->totpPage($request, $pending);
    }

    /** @param array<string, string> $vars */
    public function totp(Request $request, array $vars): Response
    {
        $user = $this->pendingTotpUser($request);
        if ($user === null) {
            return Response::redirect('/login');
        }

        $session = $this->session($request);
        $code = trim((string) $request->input('code', ''));

        try {
            if ($user->totpEnrolled) {
                $this->auth->verifyTotp($user, $code, $request);
            } else {
                // First sign-in: confirm the freshly generated secret before saving it.
                $secret = $session->get('totp_enroll_secret');
                if (!is_string($secret) || $secret === '') {
                    return Response::redirect('/login');
                }
                $this->auth->enrollTotp($user, $secret, $code, $request);
            }
        } catch (AuthError $e) {
            return $this->totpPage($request, $user, $e->getMessage(), 422);
        }

        $method = $session->get('login_method') === 'password' ? 'password' : 'sms';
        $session->remove('totp_user_id');
        $session->remove('totp_enroll_secret');
        $session->remove('login_method');
        $this->auth->login($user, $session, $request, $method);

        return Response::redirect($this->consumeNext($request, $user));
    }

    /** @param array<string, string> $vars */
    public function logout(Request $request, array $vars): Response
    {
        $this->auth->logout($this->session($request), $request);

        return Response::redirect('/login');
    }

    /** Renders the TOTP step: challenge when enrolled, QR-style enrollment when not. */
    private function totpPage(Request $request, User $user, ?string $error = null, int $status = 200): Response
    {
        $params = ['error' => $error];
        if (!$user->totpEnrolled) {
            $secret = $this->session($request)->get('totp_enroll_secret');
            if (!is_string($secret) || $secret === '') {
                return Response::redirect('/login');
            }
            $params['secret'] = $secret;
            $params['uri'] = Totp::provisioningUri($secret, $user->phone->e164(), $this->appName);
        }

        return $this->page('pages/totp.twig', $request, $params, $status);
    }

    /** @param array<string, mixed> $params */
    private function page(string $template, Request $request, array $params = [], int $status = 200): Response
    {
        return Response::html($this->view->render($template, $params + [
            'turnstile_site_key' => $this->turnstile->siteKey(),
        ]), $status)->withHeader('Cache-Control', 'no-store');
    }

    private function session(Request $request): Session
    {
        $session = $request->attribute('session');
        assert($session instanceof Session);

        return $session;
    }

    /** The phone mid-login: stored at code-send, cleared by Session::regenerate on login. */
    private function pendingPhone(Request $request): ?Phone
    {
        return Phone::tryParse($this->session($request)->get('login_phone'));
    }

    private function pendingTotpUser(Request $request): ?User
    {
        $id = $this->session($request)->get('totp_user_id');
        if (!is_scalar($id)) {
            return null;
        }

        return $this->users->find((int) $id);
    }

    /** Login destination — internal paths only, never off-site. */
    private function safeNext(Request $request): string
    {
        $next = (string) $request->input('next', '/');
        // Browsers read "/\evil.com" as "//evil.com": backslashes and control characters never pass.
        if (!str_starts_with($next, '/') || str_starts_with($next, '//') || strpbrk($next, "\\\r\n\t") !== false || strlen($next) > 512) {
            return '/';
        }

        return $next;
    }

    /**
     * The page that sent them to sign in, if it was a real internal page; otherwise
     * (no page, or just the home page) their own home: workspace, field queue or /my.
     */
    private function consumeNext(Request $request, User $user): string
    {
        $session = $this->session($request);
        $next = $session->get('login_next');
        $session->remove('login_next');
        $session->remove('login_phone');

        $safe = is_string($next) && str_starts_with($next, '/') && !str_starts_with($next, '//') && !str_contains($next, '\\');

        return $safe && $next !== '/' ? $next : $user->homePath();
    }
}
