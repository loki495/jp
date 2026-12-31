# jp

Delivery: direct push to `upstream` (GitHub), after explicit push confirmation. Commit on the default branch.

## Passkeys (WebAuthn sign-in)

Passkey login uses `laravel/passkeys` (^0.2) directly; the site has no Fortify. The package registers
its own routes (`passkey.login-options`, `passkey.login`, `passkey.registration-options`,
`passkey.store`, `passkey.destroy`, `passkey.confirm*`) and its config (`passkeys.*`) merges from
defaults.

- The relying party id and allowed origin come from `APP_URL`, so `APP_URL` must be the exact
  `https://` URL you browse to. WebAuthn needs https; the host needs a Traefik `websecure` router.
- `User` implements `PasskeyUser` and uses `PasskeyAuthenticatable`; the `passkeys` table comes
  from `database/migrations/*_create_passkeys_table.php` (run `php artisan migrate` on deploy).
- Login page: `<x-passkey-verify />`. Settings > Passkeys (`/settings/passkeys`, Volt
  `settings.passkeys`): list, add (`<x-passkey-registration />`) and delete with a modal. Adding and
  deleting ask for a recent password confirmation (`password.confirm`, 3 hours); `GET /.well-known/passkey-endpoints`
  points password managers at that page.
- Frontend: `resources/js/passkeys.js` is a separate Vite input; run `npm run build` after changes
  (`public/build` is gitignored). `vite.config.js` prints the whole env, so redirect build output.
- `trustProxies` reads `TRUSTED_PROXIES` (comma list, default loopback and Docker `172.16.0.0/12`),
  never `*`. The app forces https URLs outside tests (`AppServiceProvider::configureUrl`); the
  `ForceScheme` option of `config/essentials.php` is off for that reason.
- `AutoLoginForTrustedRequests` (owner auto-login on the LAN or via Cloudflare Access) still runs
  before the `guest` middleware, so on the LAN the owner is already signed in and never sees the
  passkey button. To test the guest flow from the LAN, send a `CF-Ray` header (the request then
  counts as Cloudflare-routed and is not auto-logged-in) or use a different user.
- Tests: `docker exec jp-app php vendor/bin/pest`. `tests/TestCase.php` aborts unless the database
  is sqlite `:memory:`; `phpunit.xml` pins `APP_URL`, `TRUSTED_PROXIES` and the auto-login env.
  Pest cannot run a real WebAuthn ceremony: it covers config, routes, 422 on forged assertions,
  throttling and deletion ownership; the ceremony is checked in Chromium with a CDP virtual
  authenticator on the https host.
