<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Modules\Accounts\User;

/**
 * The signed-in area's navigation (design §17): which sections an account sees,
 * in what order, with "needs action" badges. Nobody gets a link they would hit a
 * 403 on. Sidebar on desktop; the items marked `tab` form the phone tab bar.
 */
final class Workspace
{
    /** Phone tab bar: at most this many items, Account always last. */
    private const MAX_TABS = 5;

    public function __construct(private readonly WorkspaceRepository $counts)
    {
    }

    /**
     * @return array{label: string, items: list<array{key: string, label: string, href: string, icon: string, badge: int, group: string, tab: bool, active: bool}>}
     */
    public function for(User $user, string $path): array
    {
        $items = $user->isStaff() ? $this->staff($user) : $this->caretaker();
        $items = self::markActive($items, $path);

        return ['label' => $user->isStaff() ? 'Staff' : 'Caretaker', 'items' => self::markTabs($items)];
    }

    /** @return list<array{key: string, label: string, href: string, icon: string, badge: int, group: string}> */
    private function caretaker(): array
    {
        return [
            self::item('overview', 'Overview', '/my', 'home'),
            self::item('listings', 'Listings', '/my/listings', 'file-text'),
            self::item('post', 'Post a vacancy', '/my/listings/new', 'plus'),
            self::item('buildings', 'Buildings', '/my/buildings', 'map-pin'),
            self::item('leads', 'Leads', '/my/leads', 'phone'),
            self::item('account', 'Account', '/my/account', 'user'),
        ];
    }

    /** @return list<array{key: string, label: string, href: string, icon: string, badge: int, group: string}> */
    private function staff(User $user): array
    {
        $items = [];
        $badges = $this->counts->badges($user);
        if ($user->isOfficeStaff()) {
            $items[] = self::item('overview', 'Overview', '/admin', 'home');
        }
        if ($user->hasPermission('listing.moderate')) {
            $items[] = self::item('review', 'Review queue', '/moderation', 'shield-check', $badges['review'] ?? 0);
        }
        if ($user->hasPermission('building.manage')) {
            $items[] = self::item('field', $user->isOfficeStaff() ? 'Field' : 'Today', '/field', 'navigation', $badges['field'] ?? 0);
        }
        if ($user->hasPermission('content.manage')) {
            $items[] = self::item('guides', 'Area guides', '/admin/areas', 'file-text', $badges['guides'] ?? 0);
            $items[] = self::item('landmarks', 'Landmarks', '/admin/landmarks', 'map-pin');
        }
        if ($user->hasPermission('admin.access')) {
            $items[] = self::item('users', 'Users', '/admin/users', 'user');
            $items[] = self::item('audit', 'Audit log', '/admin/audit', 'eye');
        }
        // Staff who also run a building of their own.
        if ($user->hasRole('caretaker') || $user->hasRole('owner') || $user->hasRole('agent')) {
            $items[] = self::item('listings', 'My listings', '/my/listings', 'home');
        }
        if ($user->isOfficeStaff()) {
            $items[] = self::item('security', 'Account security', '/account/security', 'key-round');
        }
        $items[] = self::item('account', 'Account', '/my/account', 'user');

        // Sidebar sections for the office (one long list reads as noise).
        $groups = [
            'overview' => 'Work', 'review' => 'Work', 'field' => 'Work',
            'guides' => 'Content', 'landmarks' => 'Content',
            'users' => 'Administration', 'audit' => 'Administration',
            'listings' => 'You', 'security' => 'You', 'account' => 'You',
        ];
        if (!$user->isOfficeStaff()) {
            return $items; // a field agent's few links need no headings
        }

        return array_values(array_map(static fn (array $item): array => ['group' => $groups[$item['key']] ?? ''] + $item, $items));
    }

    /** @return array{key: string, label: string, href: string, icon: string, badge: int, group: string} */
    private static function item(string $key, string $label, string $href, string $icon, int $badge = 0): array
    {
        return ['key' => $key, 'label' => $label, 'href' => $href, 'icon' => $icon, 'badge' => $badge, 'group' => ''];
    }

    /**
     * The item whose href is the longest prefix of the path (/admin/areas/x → Area guides, not Overview).
     *
     * @param list<array{key: string, label: string, href: string, icon: string, badge: int, group: string}> $items
     * @return list<array{key: string, label: string, href: string, icon: string, badge: int, group: string, active: bool}>
     */
    private static function markActive(array $items, string $path): array
    {
        $best = null;
        $bestLength = -1;
        foreach ($items as $i => $item) {
            $href = $item['href'];
            if (($path === $href || str_starts_with($path, rtrim($href, '/') . '/')) && strlen($href) > $bestLength) {
                // "Post a vacancy" only lights up on its own page, not under Listings.
                $best = $i;
                $bestLength = strlen($href);
            }
        }

        $out = [];
        foreach ($items as $i => $item) {
            $out[] = $item + ['active' => $i === $best];
        }

        return $out;
    }

    /**
     * @param list<array{key: string, label: string, href: string, icon: string, badge: int, group: string, active: bool}> $items
     * @return list<array{key: string, label: string, href: string, icon: string, badge: int, group: string, tab: bool, active: bool}>
     */
    private static function markTabs(array $items): array
    {
        $tabs = [];
        foreach ($items as $item) {
            if ($item['key'] !== 'account' && $item['key'] !== 'security' && count($tabs) < self::MAX_TABS - 1) {
                $tabs[$item['key']] = true;
            }
        }
        $tabs['account'] = true;

        $out = [];
        foreach ($items as $item) {
            $out[] = $item + ['tab' => isset($tabs[$item['key']])];
        }

        return $out;
    }
}
