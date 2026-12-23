{{-- Firebase web push: the "Allow notifications" bar and the token
     registration behind it.

     The browser's own prompt may only be opened straight from a click, and a
     visitor who refuses it cannot be asked again. So the site asks first, in a
     bar with a button, and only an "Allow" there opens the real prompt.

     Shared by every theme through theme::partials.push. --}}
@php $firebase = app(\App\Cms\Firebase\FirebaseManager::class); @endphp

@push('scripts')
@if ($firebase->isClientConfigured())
<style>
    .push-bar { position: fixed; left: 16px; right: 16px; bottom: 16px; z-index: 9990; max-width: 420px; margin: 0 auto;
        padding: 16px; border: 1px solid #e2e8f0; border-radius: 12px; background: #fff; color: #1e293b;
        box-shadow: 0 10px 30px rgba(15, 23, 42, .18); font-size: 14px; line-height: 1.5; }
    .push-bar[hidden] { display: none; }
    .push-bar p { margin: 0; color: inherit; }
    .push-bar div { display: flex; justify-content: flex-end; gap: 8px; margin-top: 12px; }
    .push-bar button { padding: 8px 16px; border: 0; border-radius: 8px; background: transparent; color: #475569;
        font: inherit; font-weight: 600; cursor: pointer; }
    .push-bar button[data-push-allow] { background: {{ setting('primary_color', '#2563eb') }}; color: #fff; }
    .push-bar button:disabled { opacity: .6; cursor: default; }
</style>
<div class="push-bar" role="region" aria-label="Notifications" data-push-bar hidden>
    <p data-push-text aria-live="polite">Get a notification when {{ setting('site_name', config('app.name')) }} publishes something new.</p>
    <div>
        <button type="button" data-push-dismiss>Not now</button>
        <button type="button" data-push-allow>Allow</button>
    </div>
</div>
<script type="module">
    const SDK = 'https://www.gstatic.com/firebasejs/10.12.2/';
    const DAY = 86400000;
    const bar = document.querySelector('[data-push-bar]');
    const text = bar.querySelector('[data-push-text]');
    const allow = bar.querySelector('[data-push-allow]');
    const dismiss = bar.querySelector('[data-push-dismiss]');

    // Storage throws in some private windows. Losing it only costs a repeat.
    const remember = (key, value) => { try { localStorage.setItem(key, value); } catch (e) {} };
    const recall = (key) => { try { return localStorage.getItem(key); } catch (e) { return null; } };

    async function subscribe() {
        // Fetched only for visitors who said yes.
        const [{ initializeApp }, { getMessaging, getToken, onMessage }] = await Promise.all([
            import(SDK + 'firebase-app.js'),
            import(SDK + 'firebase-messaging.js'),
        ]);

        await navigator.serviceWorker.register(@json(route('push.sw')));
        // getToken() fails on a worker that has not finished activating.
        const registration = await navigator.serviceWorker.ready;

        const messaging = getMessaging(initializeApp(@json($firebase->clientConfig())));
        const token = await getToken(messaging, {
            vapidKey: @json($firebase->vapidKey()) || undefined,
            serviceWorkerRegistration: registration,
        });

        if (!token) throw new Error('Firebase returned no token.');

        // While the site is open Firebase hands the message to the page
        // instead of showing it.
        onMessage(messaging, (payload) => {
            const n = payload.notification || {};
            const data = payload.data || {};
            registration.showNotification(n.title || data.title || @json(setting('site_name', config('app.name'))), {
                body: n.body || data.body || '',
                icon: n.icon,
                image: n.image,
                data,
            });
        });

        // Once a day is enough to keep the server's copy fresh.
        const [known, sentAt] = (recall('push.registered') || '').split('|');
        if (known === token && Date.now() - Number(sentAt) < DAY) return;

        const response = await fetch(@json(route('push.register')), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({ token, platform: 'web' }),
        });

        if (!response.ok) throw new Error('The site refused the token: HTTP ' + response.status);

        remember('push.registered', token + '|' + Date.now());
    }

    allow.addEventListener('click', async () => {
        // First thing in the click, with nothing awaited before it: Safari and
        // Firefox refuse to open the prompt otherwise.
        const answer = Notification.requestPermission();
        allow.disabled = true;

        try {
            const permission = await answer;

            if (permission === 'granted') {
                await subscribe();
            } else {
                console.info('[push] Permission not granted:', permission);
                remember('push.dismissed', Date.now());
            }

            bar.hidden = true;
        } catch (error) {
            console.warn('[push] Could not subscribe:', error);
            text.textContent = 'Notifications could not be switched on. Please try again later.';
            allow.hidden = true;
            dismiss.textContent = 'Close';
        }
    });

    dismiss.addEventListener('click', () => {
        remember('push.dismissed', Date.now());
        bar.hidden = true;
    });

    if (!window.isSecureContext) {
        console.info('[push] Notifications need HTTPS.');
    } else if (!('serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window)) {
        console.info('[push] This browser does not support web push. On iPhone and iPad the site must be on the Home Screen.');
    } else if (Notification.permission === 'granted') {
        subscribe().catch((error) => console.warn('[push] Could not subscribe:', error));
    } else if (Notification.permission === 'denied') {
        console.info('[push] Notifications are blocked for this site in the browser settings.');
    } else if (Date.now() - Number(recall('push.dismissed') || 0) > 14 * DAY) {
        bar.hidden = false;
    }
</script>
@endif
@endpush
