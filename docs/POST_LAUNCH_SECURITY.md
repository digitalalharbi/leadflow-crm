# Post-launch security hardening

## Move sign-in sessions to HttpOnly cookies

**Status: not done. Session security is not at its highest level yet.**

Sign-in is a Sanctum bearer token in `localStorage`. Script running on the page could read it, so a cross-site scripting bug would expose live sessions. No Secure, HttpOnly or SameSite cookie carries a sign-in today.

Already in place, and limiting the damage: 30-day expiry (12 hours without "remember me"), a device list with sign-out, sessions ended on a password change, CSRF not applying to bearer requests, and React escaping by default. The CSP covers only narrow directives, not script sources.

**Why it was not changed before launch.** Assessed Nov 2026 as high risk to do together with a first release:

- Sessions are tokens throughout: support sessions swap tokens and restore the platform's, workspace switching swaps tokens, and platform sessions depend on token abilities.
- The device list and per-session expiry read token rows, and would need rebuilding on server sessions.
- Realtime authorization, the installable app's offline handling and every browser test assume a bearer header.
- A mistake here locks everybody out or weakens the isolation the audits just verified.

**What it takes.** Same-origin Sanctum stateful mode, CSRF on every write, session regeneration at login and at each token swap above, the device list on server sessions, and the full browser suite. A strict script CSP is worth doing first: it is smaller and lowers the same risk.

## Strict script policy (Content-Security-Policy) for the app

**Status: in place in `docker/nginx/spa.conf`, REPORT-ONLY. Not enforced yet, and not seen on production.**

What it is: `script-src 'self'` plus the few hosts the app loads on purpose (the landing-page tags a workspace switches on,
and the Google file picker), no `'unsafe-inline'`, no `'unsafe-eval'`, `script-src-attr 'none'`, `object-src 'none'`. The
production build has no inline script that runs (one bundle by address and one JSON-LD data block), so an injected
`<script>` or `onclick=""` would not execute once the policy is enforced.

What it does not do: it does not move the session token out of `localStorage`. A bundle-level or allow-listed-host
compromise still reads it. Cookies, CSRF and server sessions above stay open work.

- **Switch.** One word in `spa.conf`: `map $server_port $csp_script_mode { default report; }`. Change `report` to `enforce`,
  `nginx -t`, release. Back to `report` to undo. Exactly one of `Content-Security-Policy` and
  `Content-Security-Policy-Report-Only` carries the policy.
- **Why report-only first.** A source missed by the list shows as a console message and breaks nothing. There is no
  collector (`report-uri` / `report-to` would need an endpoint that does not exist), so violations are read in the browser
  console, or from a real session, before enforcing. Checked: the built app renders `/`, `/login` and `/pricing` with the
  policy ENFORCED in headless Chromium with no violation; a signed-in session, a landing page with tags and the Google picker
  were not exercised.
- **Third-party tags widen it.** A GTM container loads further scripts of its own; those hosts are not all listed. A
  workspace that uses GTM web may need more hosts added before enforcing.
- **Kept in step by a test.** `frontend/src/lib/cspPolicy.test.ts` fails if a tag host in `landingTags.ts` is missing from
  the policy, if the policy gains `unsafe-inline` / `unsafe-eval`, or if `index.html` gains an inline script or event handler.
- **A gap this closed.** `location = /index.html` had its own `add_header`, so nginx dropped every server-level header for the
  app shell: `/` and every in-app route went out with no `X-Frame-Options`, `nosniff` or `frame-ancestors`. Only `/login`,
  `/platform`, `/dashboard` and shared reports had them. They are now repeated there (the app shell is not framed anywhere in
  the product). Shared report pages (`/r/<token>`) still carry only the script policy and `X-Robots-Tag`.
