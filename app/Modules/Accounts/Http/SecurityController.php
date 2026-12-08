<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Modules\Accounts\AuthError;
use App\Modules\Accounts\AuthService;
use App\Modules\Accounts\Password;
use App\Modules\Accounts\User;
use Twig\Environment;

/**
 * GET  /account/security   staff: sign-in email + password status and form
 * POST /account/security   set or change them (fresh authenticator code required)
 */
final class SecurityController
{
    public function __construct(
        private readonly Environment $view,
        private readonly AuthService $auth,
    ) {
    }

    /** @param array<string, string> $vars */
    public function form(Request $request, array $vars): Response
    {
        $user = $this->staff($request);
        $done = $request->input('done', '');

        return $this->page($user, ['done' => in_array($done, ['saved', 'unchanged'], true) ? $done : null]);
    }

    /** @param array<string, string> $vars */
    public function save(Request $request, array $vars): Response
    {
        $user = $this->staff($request);
        $email = $request->body['email'] ?? '';
        $password = $request->body['password'] ?? '';
        $confirm = $request->body['password_confirm'] ?? '';

        try {
            $outcome = $this->auth->updateCredentials(
                $user,
                $email,
                is_string($password) ? $password : '',
                is_string($confirm) ? $confirm : '',
                trim((string) $request->input('code', '')),
                $this->session($request),
                $request,
            );
        } catch (AuthError $e) {
            // Passwords are never echoed back into the form.
            return $this->page($user, [
                'error' => $e->getMessage(),
                'email' => is_string($email) ? mb_substr($email, 0, 190) : '',
            ], 422);
        }

        return Response::redirect('/account/security?done=' . $outcome);
    }

    /** @param array<string, mixed> $params */
    private function page(User $user, array $params, int $status = 200): Response
    {
        return Response::html($this->view->render('pages/security.twig', $params + [
            'done' => null,
            'error' => null,
            'account' => $user,
            'email' => $user->email ?? '',
            'min_length' => Password::MIN,
        ]), $status)->withHeader('Cache-Control', 'no-store');
    }

    private function staff(Request $request): User
    {
        $user = $request->attribute('user');
        assert($user instanceof User);
        if (!$user->isOfficeStaff()) {
            throw HttpException::forbidden('Only office staff sign in with a password. Caretakers and field agents use the SMS code.');
        }

        return $user;
    }

    private function session(Request $request): Session
    {
        $session = $request->attribute('session');
        assert($session instanceof Session);

        return $session;
    }
}
