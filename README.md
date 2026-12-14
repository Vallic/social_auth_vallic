# Social Auth Vallic Cloud

Sign in with Vallic Cloud: a [Social Auth](https://www.drupal.org/project/social_auth) network for sites that sign people in with their Vallic Cloud account. The Vallic Cloud console is an OpenID Connect provider; this module is the client half, for Drupal sites. Somebody signs in to the console as they always do, agrees once to what the site receives (an account identifier, their name and their confirmed email address), and comes back signed in.

Machine name: `social_auth_vallic`.

**Not open to the public yet.** Vallic Cloud issues clients only to its own products for now, so a site outside them cannot sign anybody in with this module yet.

## What it checks

Beyond what Social Auth's other networks do:

| Check | Why |
| --- | --- |
| **PKCE (S256)** | The console requires it of every site. The verifier waits in the browser's session between the redirect and the callback. |
| **`iss` on the callback** (RFC 9207) | Must be the configured console exactly. A callback naming another issuer, or none, sends the code nowhere. |
| **The ID token** | Issuer, audience (`azp` when shared), expiry (60 s leeway) and the nonce this browser was given. It comes over TLS straight from the token endpoint, so TLS stands in for the signature (OpenID Connect Core §3.1.3.7, point 6). |
| **Userinfo names the ID token's `sub`** | OpenID Connect Core §5.3.2. |
| **A confirmed address** | Nobody is returned unless userinfo says `email_verified: true`. Social Auth links an existing account by its address, so an unconfirmed one would let somebody take over an account on the site by typing its address into a new Vallic Cloud account. |

The manager implements Social Auth's `OAuth2ManagerInterface` instead of extending Social API's `OAuth2Manager`, whose constructor (4.0.2) raises a PHP 8.4 deprecation whenever the class loads.

## Setup

1. `composer require drupal/social_auth_vallic` and enable the module.
2. Ask Vallic Cloud for a client for the site (not open to the public yet), giving its name and its redirect URL, `https://example.com/user/login/vallic/callback`. You receive a client ID and a secret; the secret is shown only once.
3. Enter the client ID and secret at **Configuration → Web services → Social API → User authentication → Vallic Cloud** (`/admin/config/social-api/social-auth/vallic`). The console defaults to production's, `https://console.vallic.com`.

Keep the secret out of exported configuration. In `settings.php`:

```php
$config['social_auth_vallic.settings']['client_id'] = getenv('VALLIC_CLIENT_ID');
$config['social_auth_vallic.settings']['client_secret'] = getenv('VALLIC_CLIENT_SECRET');
```

## The button

Social Auth's login block shows the network like any other. A site drawing its own buttons uses the `social_auth_vallic.button` service:

```php
$button = \Drupal::service(\Drupal\social_auth_vallic\SignInButton::class);
if ($button->isConfigured()) {
  $form['vallic'] = $button->build(['button', 'button--block']);
}
```

`build()` returns "Continue with Vallic Cloud" with the site's classes, and beside it a **"?"** that opens a native popover. The popover says what signing in with Vallic Cloud is, what the site receives, that Vallic Cloud customers could be eligible for discounts on the site, and links to [the Vallic Cloud handbook](https://docs.vallic.com/sso). It needs no JavaScript. Where the browser supports CSS anchor positioning it opens under the "?"; elsewhere it is centred.

The settings name the site in the popover (empty: the site's name) or turn the "?" off. The CSS is neutral; a theme sets its own colours through custom properties on `.social-auth-vallic`:

| Property | Default |
| --- | --- |
| `--social-auth-vallic-border` | `#cfd4dc` |
| `--social-auth-vallic-surface` | `#fff` |
| `--social-auth-vallic-surface-hover` | `#f2f3f5` |
| `--social-auth-vallic-text` | `#4a4d55` |
| `--social-auth-vallic-text-strong` | `#141518` |
| `--social-auth-vallic-link` | the strong text colour |
| `--social-auth-vallic-focus` | `currentColor` |
| `--social-auth-vallic-radius` | `10px` |
| `--social-auth-vallic-shadow` | a soft drop shadow |

## Configuration

`social_auth_vallic.settings`:

| Key | What |
| --- | --- |
| `client_id`, `client_secret` | The site's client on the console |
| `issuer` | The console, exactly as it names itself, no trailing slash |
| `help` | Show the "?" beside the button |
| `product` | The site's name in the "?"; empty for `system.site:name` |
| `scopes`, `endpoints` | Social Auth's; unused. The module always asks for `openid email profile`. |

## Services and classes

| Class | Service | What |
| --- | --- | --- |
| `Plugin\Network\VallicAuth` | (plugin `social_auth_vallic`) | League's `GenericProvider` at the console's `/oauth/authorize`, `/oauth/token` and `/oauth/userinfo` |
| `VallicAuthManager` | (built by Social Auth's controller) | The authorize URL, the code exchange and who signed in, with the checks above |
| `IdToken` | | The ID token's claims, once they pass |
| `Issuer` | `social_auth_vallic.issuer` | The configured console and its endpoints |
| `SignInButton` | `social_auth_vallic.button` | The button and its "?" |
| `Settings\VallicAuthSettings` | | Social Auth's settings handler, plus the issuer |
| `Form\VallicAuthSettingsForm` | | Social Auth's settings form, plus the issuer and the "?" |

## Tests

| Test | What it pins |
| --- | --- |
| `Kernel\VallicSignInTest` | The authorize URL asks for `openid email profile` with an S256 challenge and a nonce; the callback sends the verifier and the secret, then reads userinfo with the token; another issuer, or none, or no sign-in started, sends the code nowhere; an ID token failing any check, userinfo about somebody else, or an unconfirmed address signs nobody in; the issuer is normalised and defaults to production |
| `Kernel\SignInButtonTest` | The button goes to the network's redirect with the site's classes; the "?" opens its popover, which names the site and links the handbook; the settings rename the site or turn the "?" off; a site is configured once it has a client ID and secret |
