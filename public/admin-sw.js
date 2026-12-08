// Service worker of the installable admin panel (/admin.webmanifest).
// It caches nothing: the panel always talks to the server. It only exists because some browsers
// (older Chrome on Android) offer "Install" only to sites that have one with a fetch handler.
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()))
self.addEventListener('fetch', () => {})
