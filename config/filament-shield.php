<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Shield Resource
    |--------------------------------------------------------------------------
    |
    | Here you may configure the built-in role management resource. You can
    | customize the URL, choose whether to show model paths, group it under
    | a cluster, and decide which permission tabs to display.
    |
    */

    'shield_resource' => [
        'slug' => 'shield/roles',
        'show_model_path' => true,
        'cluster' => null,
        'tabs' => [
            'pages' => true,
            'widgets' => true,
            'resources' => true,
            'custom_permissions' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenancy
    |--------------------------------------------------------------------------
    |
    | When your application supports teams, Shield will automatically detect
    | and configure the tenant model during setup. This enables tenant-scoped
    | roles and permissions throughout your application.
    |
    */

    'tenant_model' => null,

    /*
    |--------------------------------------------------------------------------
    | User Model
    |--------------------------------------------------------------------------
    |
    | This value contains the class name of your user model. This model will
    | be used for role assignments and must implement the HasRoles trait
    | provided by the Spatie\Permission package.
    |
    */

    'auth_provider_model' => 'App\\Models\\User',

    /*
    |--------------------------------------------------------------------------
    | Super Admin
    |--------------------------------------------------------------------------
    |
    | Here you may define a super admin that has unrestricted access to your
    | application. You can choose to implement this via Laravel's gate system
    | or as a traditional role with all permissions explicitly assigned.
    |
    */

    'super_admin' => [
        'enabled' => true,
        // the super admin role (RoleAssignment::isSuperAdmin): its members can do everything
        'name' => 'Developer',
        'define_via_gate' => false,
        'intercept_gate' => 'before',
    ],

    /*
    |--------------------------------------------------------------------------
    | Panel User
    |--------------------------------------------------------------------------
    |
    | When enabled, Shield will create a basic panel user role that can be
    | assigned to users who should have access to your Filament panels but
    | don't need any specific permissions beyond basic authentication.
    |
    */

    'panel_user' => [
        'enabled' => true,
        'name' => 'panel_user',
    ],

    /*
    |--------------------------------------------------------------------------
    | Permission Builder
    |--------------------------------------------------------------------------
    |
    | You can customize how permission keys are generated to match your
    | preferred naming convention and organizational standards. Shield uses
    | these settings when creating permission names from your resources.
    |
    | Supported formats: snake, kebab, pascal, camel, upper_snake, lower_snake
    |
    */

    'permissions' => [
        // Shield 4.3+ refuses "_" with snake case; the keys are still joined with "_" (view_any_schedule)
        // by the builder registered in AppServiceProvider, so every existing permission keeps its name
        'separator' => ':',
        'case' => 'snake',
        'generate' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Policies
    |--------------------------------------------------------------------------
    |
    | Shield can automatically generate Laravel policies for your resources.
    | When merge is enabled, the methods below will be combined with any
    | resource-specific methods you define in the resources section.
    |
    */

    'policies' => [
        'path' => app_path('Policies'),
        // false: a resource listed in resources.manage gets exactly its list (no unused checkboxes)
        'merge' => false,
        'generate' => true,
        'methods' => [
            'viewAny',
            'view',
            'create',
            'update',
            'delete',
            'restore',
            'forceDelete',
            'forceDeleteAny',
            'restoreAny',
        ],
        'single_parameter_methods' => [
            'viewAny',
            'create',
            'deleteAny',
            'forceDeleteAny',
            'restoreAny',
            'reorder',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Localization
    |--------------------------------------------------------------------------
    |
    | Shield supports multiple languages out of the box. When enabled, you
    | can provide translated labels for permissions to create a more
    | localized experience for your international users.
    |
    */

    'localization' => [
        'enabled' => false,
        'key' => 'filament-shield::filament-shield.resource_permission_prefixes_labels',
    ],

    /*
    |--------------------------------------------------------------------------
    | Resources
    |--------------------------------------------------------------------------
    |
    | Here you can fine-tune permissions for specific Filament resources.
    | Use the 'manage' array to override the default policy methods for
    | individual resources, giving you granular control over permissions.
    |
    */

    'resources' => [
        'subject' => 'model',
        // Each resource's full list: only what a policy or rule really checks (see PermissionsSeeder,
        // which deletes permissions no longer listed here)
        'manage' => [
            // the app's Roles screen (Shield's, with RoleManagement's rules)
            App\Filament\Resources\Roles\RoleResource::class => [
                'view_any',
                'view',
                'create',
                'update',
                'delete',
            ],
            App\Filament\Resources\Users\UserResource::class => [
                // the whole list, or only oneself
                'view_any',
                'view_owned',
                'create',
                'update_any',
                'update_owned',
                'delete',
                'restore',
                'restore_any',
                'impersonate',
                'approve',
                // give roles to others (see App\Services\RoleAssignment)
                'assign_role',
            ],
            App\Filament\Resources\Schedules\ScheduleResource::class => [
                'view_any',
                'view',
                'create',
                'update',
                'delete',
                'restore',
                'restore_any',
                'force_delete',
                'force_delete_any',
                // for / of other people
                'create_any',
                'update_any',
                'delete_any',
                'update_past',
                // see rejected / cancelled / completed / not shown schedules of other people
                'view_inactive',
                // join (participate) / leave (cancel_participation) other people's schedules
                'participate',
                'cancel_participation',
                // may go alone on the primary type (see App\Services\PrimaryScheduleRule)
                'independent',
                // may book whole-day schedules, with no hours (see App\Services\AllDayRule)
                'all_day',
                'update_status',
                'approve',
            ],
            App\Filament\Resources\ScheduleTypes\ScheduleTypeResource::class => [
                'view_any',
                'view',
                'create',
                // update / delete (and the scoped schedule permissions) only on the types one manages
                'update',
                'delete',
                // every type, managed or not: see App\Services\ScheduleTypeScope
                'manage_all',
            ],
            // read-only history; restore = put a schedule / type back as it was
            App\Filament\Resources\Audits\AuditResource::class => [
                'view_any',
                'view',
                'restore',
            ],
            // the jobs monitor: see it (and retry from it), delete its records
            App\Filament\Resources\QueueMonitors\QueueMonitorResource::class => [
                'view_any',
                'delete',
            ],
            App\Filament\Resources\NotificationLogs\NotificationLogResource::class => [
                'view_any',
                'view',
                'send',
            ],
            // the API plugin's tokens page
            \Rupadana\ApiService\Resources\TokenResource::class => [
                'view_any',
                'view',
                'create',
                'update',
                'delete',
            ],
        ],
        'exclude' => [
            Tapp\FilamentAuthenticationLog\Resources\AuthenticationLogResource::class,
           // Tapp\FilamentAuditing\Filament\Resources\Audits\AuditResource::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | Most Filament pages only require view permissions. Pages listed in the
    | exclude array will be skipped during permission generation and won't
    | appear in your role management interface.
    |
    */

    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            \Filament\Pages\Dashboard::class,
            \App\Filament\Pages\Dashboard::class,
            \App\Filament\Pages\PendingApproval::class,
            // Access is `view_any_schedule`, checked in the page itself
            \App\Filament\Pages\ScheduleCalendar::class,
            // Access is approve_schedule / update_status_schedule, checked in the page itself
            \App\Filament\Pages\Approvals::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Widgets
    |--------------------------------------------------------------------------
    |
    | Like pages, widgets typically only need view permissions. Add widgets
    | to the exclude array if you don't want them to appear in your role
    | management interface.
    |
    */

    'widgets' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            \Filament\Widgets\AccountWidget::class,
            \Filament\Widgets\FilamentInfoWidget::class,
            // Dashboard widgets decide their own visibility in canView() from the schedule/user permissions
            \App\Filament\Widgets\TodaySchedulesWidget::class,
            \App\Filament\Widgets\ScheduleHeadcountChart::class,
            \App\Filament\Widgets\PendingSchedulesWidget::class,
            \App\Filament\Widgets\DashboardCounters::class,
            \App\Filament\Widgets\WeekOverviewWidget::class,
            // the Coverage alerts page's two tables: shown with the page (its view_coverage_alerts)
            \App\Filament\Widgets\CoveragePreviewWidget::class,
            \App\Filament\Widgets\SentCoverageAlertsWidget::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Permissions
    |--------------------------------------------------------------------------
    |
    | Sometimes you need permissions that don't map to resources, pages, or
    | widgets. Define any custom permissions here and they'll be available
    | when editing roles in your application.
    |
    */

    'custom_permissions' => [],

    /*
    |--------------------------------------------------------------------------
    | Entity Discovery
    |--------------------------------------------------------------------------
    |
    | By default, Shield only looks for entities in your default Filament
    | panel. Enable these options if you're using multiple panels and want
    | Shield to discover entities across all of them.
    |
    */

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets' => false,
        'discover_all_pages' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Role Policy
    |--------------------------------------------------------------------------
    |
    | Shield can automatically register a policy for role management itself.
    | This lets you control who can manage roles using Laravel's built-in
    | authorization system. Requires a RolePolicy class in your app.
    |
    */

    'register_role_policy' => true,

];
