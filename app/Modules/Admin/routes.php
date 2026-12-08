<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Search pages run LIKE scans: bounded per account. Writes share the back-office budget.
    $read = ['auth', 'perm:admin.access', 'rate:admin.read'];
    $write = ['auth', 'perm:user.manage', 'rate:admin.write'];

    // Back office (design §11 /admin/…). Staff already passed login code + TOTP;
    // reads need admin.access, writes the narrower user.manage — admin-only today.
    // The staff Overview (design §17): every office staff role; the controller shows each only its own tasks.
    $r->get('/admin', 'controller.admin@index', ['auth']);
    $r->get('/admin/users', 'controller.admin@users', $read);
    $r->get('/admin/users/{id:[0-9A-Za-z]{26}}', 'controller.admin@user', $read);
    $r->post('/admin/users/{id:[0-9A-Za-z]{26}}/suspend', 'controller.admin@suspend', $write);
    $r->post('/admin/users/{id:[0-9A-Za-z]{26}}/unsuspend', 'controller.admin@unsuspend', $write);
    // Caretaker-side roles only; office roles (admin, moderator, editor) come from `staff:create` / `staff:roles`.
    $r->post('/admin/users/{id:[0-9A-Za-z]{26}}/roles', 'controller.admin@setRoles', $write);
    $r->get('/admin/audit', 'controller.admin@audit', $read);
};
