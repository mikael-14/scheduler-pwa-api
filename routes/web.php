<?php

use Illuminate\Support\Facades\Route;

// Start page: open / install the admin panel, or go to the mobile app (PWA) and install it there
Route::get('/', function () {
    return view('welcome', [
        'pwaUrl' => rtrim((string) config('app.pwa_url'), '/'),
    ]);
})->name('home');

// Makes the admin panel installable (desktop shortcut / home screen icon), see resources/views/welcome.blade.php
// and the HEAD_END hook in AdminPanelProvider. Served by Laravel so the name follows APP_NAME.
Route::get('/admin.webmanifest', function () {
    $manifest = [
        'id' => '/admin',
        'name' => config('app.name') . ' Admin',
        'short_name' => 'Admin',
        'description' => __('Scheduler administration panel'),
        'start_url' => '/admin',
        'scope' => '/',
        'display' => 'standalone',
        'theme_color' => '#c026d3',
        'background_color' => '#f8fafc',
        'icons' => [
            ['src' => '/img/icons/icon-192x192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/img/icons/icon-512x512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/img/icons/icon-maskable-512x512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
        // lets the start page ask Chrome "is the admin already installed?" (getInstalledRelatedApps)
        'related_applications' => [
            ['platform' => 'webapp', 'url' => url('/admin.webmanifest')],
        ],
    ];

    return response()->json($manifest, 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES);
})->name('admin.manifest');
