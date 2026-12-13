<?php

namespace App\Services;

class RbacService
{
    public const ROLES = [
        'Super Admin',
        'Admin',
        'Manager',
        'Team Lead',
        'Agent',
        'Finance',
        'Finance Team',
        'Visa Officer',
    ];

    public const RESOURCE_PERMISSIONS = [
        'Super Admin' => ['*' => ['read', 'create', 'update', 'delete']],
        'Admin' => ['*' => ['read', 'create', 'update']],
        'Manager' => [
            'dashboard' => ['read'],
            'global-search' => ['read'],
            'file-vault' => ['read', 'create', 'update'],
            'activity' => ['read'],
            'leads' => ['read', 'create', 'update'],
            'inquiries' => ['read', 'create', 'update'],
            'customers' => ['read', 'create', 'update'],
            'packages' => ['read', 'create', 'update'],
            'visa-cases' => ['read', 'create', 'update'],
            'bookings' => ['read', 'create', 'update'],
            'all-bookings' => ['read'],
            'pending-receipts' => ['read'],
            'tasks' => ['read', 'create', 'update'],
            'payments' => ['read'],
            'commissions' => ['read'],
            'reports' => ['read'],
            'performance' => ['read'],
            'timeline' => ['read', 'create'],
            'whatsapp' => ['read', 'create', 'update'],
            'whatsapp.view_conversations' => ['read'],
            'whatsapp.view_messages' => ['read'],
            'whatsapp.send_message' => [],
            'drafts' => ['read', 'create', 'update'],
            'notifications' => ['read', 'update'],
        ],
        'Team Lead' => [
            'dashboard' => ['read'],
            'global-search' => ['read'],
            'file-vault' => ['read', 'create', 'update'],
            'activity' => ['read'],
            'leads' => ['read', 'create', 'update'],
            'inquiries' => ['read', 'create', 'update'],
            'customers' => ['read', 'create', 'update'],
            'packages' => ['read', 'create', 'update'],
            'visa-cases' => ['read', 'create', 'update'],
            'bookings' => ['read', 'create', 'update'],
            'all-bookings' => ['read'],
            'pending-receipts' => ['read'],
            'tasks' => ['read', 'create', 'update'],
            'payments' => ['read'],
            'payment-link-requests' => ['read', 'create', 'update'],
            'commissions' => ['read'],
            'reports' => ['read'],
            'performance' => ['read'],
            'timeline' => ['read', 'create'],
            'whatsapp' => ['read', 'create', 'update'],
            'whatsapp.view_conversations' => ['read'],
            'whatsapp.view_messages' => ['read'],
            'whatsapp.send_message' => [],
            'drafts' => ['read', 'create', 'update'],
            'esign' => ['read', 'create'],
            'notifications' => ['read', 'update'],
        ],
        'Agent' => [
            'dashboard' => ['read'],
            'global-search' => ['read'],
            'file-vault' => ['read'],
            'leads' => ['read', 'create', 'update'],
            'inquiries' => ['read', 'update'],
            'customers' => ['read', 'create', 'update'],
            'packages' => ['read'],
            'visa-cases' => ['read'],
            'bookings' => ['read', 'create', 'update'],
            'all-bookings' => ['read'],
            'pending-receipts' => ['read'],
            'tasks' => ['read', 'create', 'update'],
            'payments' => ['read'],
            'payment-link-requests' => ['read', 'create', 'update'],
            'invoices' => ['read'],
            'whatsapp' => ['read', 'create', 'update'],
            'whatsapp.view_conversations' => ['read'],
            'whatsapp.view_messages' => ['read'],
            'whatsapp.send_message' => ['create'],
            'drafts' => ['read', 'create', 'update'],
            'esign' => ['read', 'create'],
        ],
        'Finance' => [
            // FINANCE_INQUIRY_ACCESS_V1
            'inquiries' => ['read', 'create', 'update'],
            'customers' => ['read'],
            'bookings' => ['read'],
            'pending-receipts' => ['read'],
            'payments' => ['read', 'create', 'update'],
            'payment-link-requests' => ['read', 'create', 'update'],
            'invoices' => ['read'],
            'reports' => ['read'],
            'drafts' => ['read'],
            'finance.view' => ['read'],
            'finance.create' => ['create'],
            'finance.update' => ['update'],
            'finance.approve' => ['update'],
            'finance.reports' => ['read'],
            'finance.export' => ['read'],
            'finance.suppliers' => ['read', 'create', 'update'],
            'esign' => ['read', 'create', 'update'],
            'booking.finance.view' => ['read'],
            'booking.finance.update' => ['update'],
            'supplier.payment.manage' => ['read', 'create', 'update'],
            'customer.receipt.manage' => ['read', 'create', 'update'],
            'finance-dashboard' => ['read'],
            'finance-pending-task' => ['read'],
            'finance-client-bookings' => ['read'],
            'finance-accounts' => ['read'],
            'finance-reports' => ['read'],
            'manage-suppliers' => ['read', 'create', 'update'],
        ],
        'Finance Team' => [
            // FINANCE_INQUIRY_ACCESS_V1
            'inquiries' => ['read', 'create', 'update'],
            'customers' => ['read'],
            'bookings' => ['read', 'create', 'update'],
            'pending-receipts' => ['read'],
            'payments' => ['read', 'create', 'update'],
            'payment-link-requests' => ['read', 'create', 'update'],
            'invoices' => ['read'],
            'reports' => ['read'],
            'drafts' => ['read'],
            'finance.view' => ['read'],
            'finance.create' => ['create'],
            'finance.update' => ['update'],
            'finance.approve' => ['update'],
            'finance.reports' => ['read'],
            'finance.export' => ['read'],
            'finance.suppliers' => ['read', 'create', 'update'],
            'esign' => ['read', 'create', 'update'],
            'booking.finance.view' => ['read'],
            'booking.finance.update' => ['update'],
            'supplier.payment.manage' => ['read', 'create', 'update'],
            'customer.receipt.manage' => ['read', 'create', 'update'],
            'finance-dashboard' => ['read'],
            'finance-pending-task' => ['read'],
            'finance-client-bookings' => ['read'],
            'finance-accounts' => ['read'],
            'finance-reports' => ['read'],
            'manage-suppliers' => ['read', 'create', 'update'],
        ],
        'Visa Officer' => [
            'dashboard' => ['read'],
            'global-search' => ['read'],
            'file-vault' => ['read', 'create', 'update'],
            'customers' => ['read', 'update'],
            'visa-cases' => ['read', 'create', 'update'],
            'tasks' => ['read', 'create', 'update'],
            'timeline' => ['read', 'create'],
            'notifications' => ['read', 'update'],
            'activity' => ['read'],
            'drafts' => ['read', 'create', 'update'],
        ],
    ];

    public const MODULES = [
        'dashboard',
        'global-search',
        'file-vault',
        'activity',
        'leads',
        'inquiries',
        'customers',
        'packages',
        'visa-cases',
        'bookings',
        'all-bookings',
        'pending-receipts',
        'drafts',
        'tasks',
        'payments',
        'payment-link-requests',
        'commissions',
        'invoices',
        'reports',
        'performance',
        'timeline',
        'whatsapp',
        'notifications',
        'audit',
        'errors',
        'security',
        'staff',
        'backup',
        'finance-dashboard',
        'finance-pending-task',
        'finance-client-bookings',
        'finance-accounts',
        'finance-reports',
        'manage-suppliers',
        'esign',
    ];

    public static function roles(): array
    {
        return self::ROLES;
    }

    public static function can(?string $role, string $resource, string $action = 'read'): bool
    {
        $role = self::normalizeRole($role);

        if (! $role || ! in_array($role, self::ROLES, true)) {
            return false;
        }

        $permissions = self::RESOURCE_PERMISSIONS[$role] ?? [];

        if (array_key_exists($resource, $permissions)) {
            return self::allowedBy($permissions[$resource], $action);
        }

        if (self::allowedBy($permissions['*'] ?? null, $action)) {
            return true;
        }

        return false;
    }

    public static function allowedRoles(string $resource, string $action = 'read'): array
    {
        return array_values(array_filter(self::ROLES, fn (string $role) => self::can($role, $resource, $action)));
    }

    public static function moduleAccess(?string $role): array
    {
        return array_values(array_filter(self::MODULES, fn (string $module) => self::can($role, $module, 'read')));
    }

    public static function matrix(): array
    {
        return collect(self::ROLES)
            ->mapWithKeys(fn (string $role) => [$role => collect(self::MODULES)
                ->mapWithKeys(fn (string $module) => [$module => [
                    'read' => self::can($role, $module, 'read'),
                    'create' => self::can($role, $module, 'create'),
                    'update' => self::can($role, $module, 'update'),
                    'delete' => self::can($role, $module, 'delete'),
                ]])
                ->all()])
            ->all();
    }

    public static function normalizeRole(?string $role): ?string
    {
        if (! $role) {
            return null;
        }

        return match (strtolower(str_replace(['-', ' '], '_', trim($role)))) {
            'super_admin' => 'Super Admin',
            'admin' => 'Admin',
            'manager' => 'Manager',
            'team_lead' => 'Team Lead',
            'agent' => 'Agent',
            'finance' => 'Finance',
            'finance_team' => 'Finance Team',
            'visa_officer' => 'Visa Officer',
            default => $role,
        };
    }

    private static function allowedBy(?array $actions, string $action): bool
    {
        if (! $actions) {
            return false;
        }

        return in_array($action, $actions, true);
    }
}
