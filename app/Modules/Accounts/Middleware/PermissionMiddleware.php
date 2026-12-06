<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Middleware;

use App\Core\Http\HttpException;
use App\Core\Http\Middleware;
use App\Core\Http\ParametrizedMiddleware;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Accounts\User;

/**
 * Route middleware 'perm:code' — checks the signed-in user carries the permission
 * through their roles. Use after 'auth' in a route's middleware list.
 */
final class PermissionMiddleware implements ParametrizedMiddleware
{
    public function __construct(private readonly string $permission = '')
    {
    }

    public function with(string $param): Middleware
    {
        return new self($param);
    }

    public function handle(Request $request, callable $next): Response
    {
        $user = $request->attribute('user');
        if (!$user instanceof User || !$user->hasPermission($this->permission)) {
            throw HttpException::forbidden('You do not have permission to do that.');
        }

        return $next($request);
    }
}
