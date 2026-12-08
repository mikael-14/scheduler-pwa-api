{{-- Makes the admin panel installable (start page and every panel page): manifest, icons, service worker --}}
<link rel="manifest" href="{{ url('/admin.webmanifest') }}">
<meta name="theme-color" content="#c026d3">
<link rel="icon" type="image/png" sizes="32x32" href="{{ asset('img/icons/admin-favicon-32x32.png') }}">
<link rel="apple-touch-icon" href="{{ asset('img/icons/admin-apple-touch-icon.png') }}">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Admin">
<script>
    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', () => navigator.serviceWorker.register('/admin-sw.js', { scope: '/' }).catch(() => {}))
    }
</script>
