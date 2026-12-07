<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Back office (design §11 /admin/…). Staff already passed login code + TOTP;
    // reads need admin.access, writes the narrower user.manage — admin-only today.
    // The staff Overview (design §17): every office staff role; the controller shows each only its own tasks.
    $r->get('/admin', 'controller.admin@index', ['auth']);
    $r->get('/admin/users', 'controller.admin@users', ['auth', 'perm:admin.access']);
    $r->get('/admin/users/{id:[0-9A-Za-z]{26}}', 'controller.admin@user', ['auth', 'perm:admin.access']);
    $r->post('/admin/users/{id:[0-9A-Za-z]{26}}/suspend', 'controller.admin@suspend', ['auth', 'perm:user.manage']);
    $r->post('/admin/users/{id:[0-9A-Za-z]{26}}/unsuspend', 'controller.admin@unsuspend', ['auth', 'perm:user.manage']);
    $r->post('/admin/users/{id:[0-9A-Za-z]{26}}/password/remove', 'controller.admin@removePassword', ['auth', 'perm:user.manage']);
    $r->post('/admin/users/{id:[0-9A-Za-z]{26}}/roles', 'controller.admin@setRoles', ['auth', 'perm:user.manage']);
    $r->get('/admin/audit', 'controller.admin@audit', ['auth', 'perm:admin.access']);
};
