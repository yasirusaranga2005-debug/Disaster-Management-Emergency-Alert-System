// Dedicated push scope. No fetch handler and no caching of authenticated pages.
self.addEventListener('push', event => {
    let test=false;
    try { test=event.data?.json()?.kind==='test'; } catch {}
    event.waitUntil(self.registration.showNotification(test?'DMEAS · Test notification':'DMEAS · Local alerts',{
        body:test?'Test notification. No action required.':'Open Local alerts to review an update.',
        tag:test?'dmeas-test':'dmeas-updates',
        renotify:false
    }));
});
self.addEventListener('notificationclick', event => {
    event.notification.close();
    event.waitUntil(self.clients.openWindow(new URL('/alerts',self.location.origin).href));
});
