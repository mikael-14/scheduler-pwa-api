<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ config('app.name') }}</title>
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('img/icons/favicon-32x32.png') }}">
    @include('partials.admin-pwa-head')
    <style>
        :root { --accent: #c026d3; --accent-dark: #a21caf; --ink: #0f172a; --muted: #64748b; --line: #e2e8f0; --bg: #f8fafc; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink);
               background: radial-gradient(circle at top, #fae8ff 0, var(--bg) 55%); display: flex; flex-direction: column; align-items: center; padding: 48px 20px; }
        header { text-align: center; margin-bottom: 36px; }
        header img { width: 64px; height: 64px; border-radius: 16px; box-shadow: 0 6px 20px rgba(192, 38, 211, .25); }
        h1 { font-size: 1.75rem; margin: 16px 0 6px; }
        header p { margin: 0; color: var(--muted); }
        main { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 24px; width: 100%; max-width: 820px; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 20px; padding: 28px; display: flex; flex-direction: column;
                box-shadow: 0 1px 3px rgba(15, 23, 42, .06); }
        .card .icon { width: 48px; height: 48px; border-radius: 12px; background: #fae8ff; color: var(--accent); display: grid; place-items: center; }
        .card h2 { margin: 18px 0 6px; font-size: 1.25rem; }
        .card p { margin: 0 0 24px; color: var(--muted); line-height: 1.5; flex: 1; }
        .actions { display: flex; flex-direction: column; gap: 10px; }
        .btn { display: flex; align-items: center; justify-content: center; gap: 8px; padding: 12px 16px; border-radius: 12px; font: inherit;
               font-weight: 600; text-decoration: none; cursor: pointer; border: 1px solid transparent; transition: background .15s, border-color .15s; }
        .btn-primary { background: var(--accent); color: #fff; }
        .btn-primary:hover { background: var(--accent-dark); }
        .btn-secondary { background: #fff; color: var(--accent); border-color: #f0abfc; }
        .btn-secondary:hover { background: #fdf4ff; }
        .btn svg { width: 20px; height: 20px; }
        .actions .status { font-size: .9rem; color: var(--muted); text-align: center; margin: 4px 0 0; flex: none; min-height: 1.2em; }
        .actions .status.ok { color: #15803d; }
        .hint { font-size: .9rem; background: #fdf4ff; border: 1px solid #f5d0fe; border-radius: 12px; padding: 12px 14px; color: #701a75; line-height: 1.45; }
        [hidden] { display: none !important; }
    </style>
</head>
<body>
    <header>
        <img src="{{ asset('img/icons/icon-192x192.png') }}" alt="">
        <h1>{{ config('app.name') }}</h1>
        <p>{{ __('Choose where you want to go') }}</p>
    </header>

    <main>
        {{-- Admin panel: open it here, or install it on this computer / phone --}}
        <section class="card">
            <div class="icon">
                <svg width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 0 1-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0 1 15 18.257V17.25m6-12V15a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 15V5.25m18 0A2.25 2.25 0 0 0 18.75 3H5.25A2.25 2.25 0 0 0 3 5.25m18 0V12a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 12V5.25"/></svg>
            </div>
            <h2>{{ __('Admin panel') }}</h2>
            <p>{{ __('Manage users, schedules, types and settings. Install it to open it from a desktop or home screen shortcut.') }}</p>
            <div class="actions">
                <a class="btn btn-primary" href="{{ url('/admin') }}">{{ __('Open admin panel') }}</a>
                <button type="button" class="btn btn-secondary" id="admin-install">
                    <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3"/></svg>
                    {{ __('Install shortcut') }}
                </button>
                <div class="hint" id="admin-hint" hidden></div>
                <p class="status" id="admin-status"></p>
            </div>
        </section>

        {{-- Mobile app (PWA): lives on its own address, so it is installed from its own page (/install) --}}
        <section class="card">
            <div class="icon">
                <svg width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 1.5H8.25A2.25 2.25 0 0 0 6 3.75v16.5a2.25 2.25 0 0 0 2.25 2.25h7.5A2.25 2.25 0 0 0 18 20.25V3.75a2.25 2.25 0 0 0-2.25-2.25H13.5m-3 0V3h3V1.5m-3 0h3m-3 18.75h3"/></svg>
            </div>
            <h2>{{ __('Mobile app') }}</h2>
            <p>{{ __('Book, see the calendar and get notifications on your phone. Install it to use it like a regular app.') }}</p>
            <div class="actions">
                <a class="btn btn-primary" href="{{ $pwaUrl }}/">{{ __('Open app') }}</a>
                <a class="btn btn-secondary" href="{{ $pwaUrl }}/install">
                    <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3"/></svg>
                    {{ __('Install app') }}
                </a>
            </div>
        </section>
    </main>

    <script>
        (() => {
            @php
                $installText = [
                    'installed' => __('Already installed on this device.'),
                    'standalone' => __('You are using the installed admin app.'),
                    'done' => __('Installed! You will find the shortcut on your desktop or home screen.'),
                    'ios' => __('On iPhone / iPad: tap Share and then "Add to Home Screen".'),
                    'android' => __('Open the browser menu (⋮) and choose "Install app" or "Add to Home screen".'),
                    'macSafari' => __('In Safari: File menu → "Add to Dock".'),
                    'desktop' => __('Use the install icon in the address bar, or the browser menu → "Install" / "Apps". If there is none, open this page in Chrome or Edge.'),
                ];
            @endphp
            const text = @json($installText);

            const button = document.getElementById('admin-install');
            const hint = document.getElementById('admin-hint');
            const status = document.getElementById('admin-status');
            const agent = navigator.userAgent;
            const ios = /iPhone|iPad|iPod/.test(agent) || (/Macintosh/.test(agent) && navigator.maxTouchPoints > 1);
            const android = /Android/i.test(agent);
            const macSafari = /Macintosh/.test(agent) && /Safari/.test(agent) && !/Chrome|Chromium|Edg|Firefox/.test(agent);
            let deferredPrompt = null;

            const markInstalled = (message) => {
                button.hidden = true;
                hint.hidden = true;
                status.textContent = message;
                status.classList.add('ok');
            };

            if (matchMedia('(display-mode: standalone)').matches || navigator.standalone === true) {
                markInstalled(text.standalone);
                return;
            }

            // Chrome / Edge: the browser's own install dialog, opened from the button
            window.addEventListener('beforeinstallprompt', (event) => {
                event.preventDefault();
                deferredPrompt = event;
            });
            window.addEventListener('appinstalled', () => markInstalled(text.done));

            // Chrome can tell whether the admin app is already installed
            if (navigator.getInstalledRelatedApps) {
                navigator.getInstalledRelatedApps()
                    .then((apps) => { if (apps.some((app) => app.platform === 'webapp')) markInstalled(text.installed); })
                    .catch(() => {});
            }

            button.addEventListener('click', async () => {
                if (deferredPrompt) {
                    const event = deferredPrompt;
                    deferredPrompt = null;
                    await event.prompt();
                    const { outcome } = await event.userChoice;
                    if (outcome === 'accepted') markInstalled(text.done);
                    return;
                }
                // no dialog available here: explain how this browser does it
                hint.textContent = ios ? text.ios : android ? text.android : macSafari ? text.macSafari : text.desktop;
                hint.hidden = false;
            });
        })();
    </script>
</body>
</html>
