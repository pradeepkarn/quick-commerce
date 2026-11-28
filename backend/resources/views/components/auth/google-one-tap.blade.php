{{--
    Google One Tap: the small "Continue as …" popup in the corner for signed-out visitors (docs/google-login.md).
    Only on store pages (not the sign-in pages themselves), only when Google sign-in is set up. Google's script loads
    a few seconds after the page, so it never slows the first view. Google decides when to show it and stops showing it
    for a while after the visitor closes it.
--}}
@php
    $show = \App\Http\Controllers\Auth\GoogleLoginController::oneTapEnabled()
        && ! auth()->guard('web')->check()
        && ! request()->routeIs('login', 'login.*', 'register', 'password.*', 'two-factor.*', 'verification.*', 'seller.*', 'checkout.*');
@endphp

@if ($show)
    <script data-test="google-one-tap">
        (() => {
            const clientId = @js((string) config('services.google.client_id'));
            const endpoint = @js(route('login.google.one-tap'));
            const token = @js(csrf_token());

            async function onCredential(response) {
                try {
                    const res = await fetch(endpoint, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                        body: JSON.stringify({ credential: response.credential, return: location.pathname + location.search }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.redirect) {
                        location.assign(data.redirect);
                    } else if (data.message) {
                        alert(data.message);
                    }
                } catch (e) {}
            }

            function start() {
                if (window.__khOneTap) return;
                window.__khOneTap = true;
                const s = document.createElement('script');
                s.src = 'https://accounts.google.com/gsi/client';
                s.async = true;
                s.defer = true;
                s.onload = () => {
                    if (!window.google?.accounts?.id) return;
                    google.accounts.id.initialize({
                        client_id: clientId,
                        callback: onCredential,
                        auto_select: false,
                        cancel_on_tap_outside: true,
                        context: 'signin',
                        itp_support: true,
                        use_fedcm_for_prompt: true,
                    });
                    google.accounts.id.prompt();
                };
                document.head.appendChild(s);
            }

            // After the page has settled, so it never competes with the page's own loading
            const later = () => setTimeout(start, 3000);
            if (document.readyState === 'complete') later(); else window.addEventListener('load', later, { once: true });
        })();
    </script>
@endif
