# Hitobito Authentication Plugin (plg_hitobito_oauth)
Authentication and Login to Joomla! CMS using OAuth2 interface of [Hitobito](https://github.com/hitobito/hitobito).
For more info visit the [project website](https://tech.spuur.ch/en/downloads/download/2-joomla-extensions/10-hitobito-authentication-plugin.html).

## Credits
Big thanks to [PBS](https://github.com/scout-ch) and everybody involved in helping me with advice and testing of this plugin.

## Donate
If you like this extension, donate a cup of tee or coffee to the developer, so that he may continue programming for you...

[![](https://www.paypalobjects.com/de_DE/CH/i/btn/btn_donateCC_LG.gif)](https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=C28HUM53S6EC2)


## Login security

OAuth login uses a random, session-bound state with a ten-minute lifetime. A new
login attempt replaces the previous pending attempt in the same session. A matched
callback consumes the transaction before the token exchange, including denied
consent and failed exchanges. Expired, missing, mismatched and reused state values
cannot authenticate. Login attempts already in progress during an upgrade must be
started again.

Every authorization request includes an S256 PKCE challenge. The corresponding
verifier stays in the Joomla session and is sent only to the token endpoint,
alongside the client secret. The plugin does not retry without PKCE. The provider
must support and enforce PKCE for that additional protection to take effect;
Hitobito's OAuth documentation does not explicitly guarantee PKCE support for every
instance/version. Confirm compatibility against the intended instance before
production deployment. Keep the OAuth application registered as a confidential
client and retain the existing callback URL.

The Hitobito ID is read-only in frontend profile forms and omitted from frontend
registration. A user-save event rejects frontend attempts to change the link,
including forged submissions. Backend editing and this plugin's own OAuth account
provisioning remain available. Existing links and duplicates are not migrated.

## Provider and synchronization failures

Token and profile requests use an explicit 15-second timeout and do not follow
HTTP redirects. Only successful HTTP responses are accepted. Token responses must
contain a nonempty, header-safe Bearer token and, when supplied, a valid positive
expiry. Malformed JSON, OAuth error responses and unusably short-lived tokens stop
login.

Profiles must be JSON objects with a positive integer ID, a valid email address,
string first/last names forming a nonempty name, and a roles array. Every role must
have a positive integer group ID and a nonempty role class. An empty roles array
is valid and is still subject to the configured allowed-group policy. Failed
profile retrieval never reaches account lookup or synchronization. The
administrator credential check also requires a valid profile.

When automatic creation or updating is enabled, a rejected save or an exception
stops login before login events are dispatched. Transient identity/token data is
cleared and a translated error is shown without raw upstream responses or exception
details. The temporary identity-link write permission is always reset. Disabling
automatic updates still permits login without synchronizing groups. These checks
run during login; they do not poll the provider or revalidate active sessions.

## Optional Hitobito logout

Allow both `openid` and `with_roles` in the Hitobito OAuth application's scopes.
The plugin now requests both scopes: `with_roles` still supplies the profile and
role mapping, while `openid` supplies the ID token required by Hitobito logout.
Keep the existing Joomla site-root callback URL registered for this application.
Users must complete a new OAuth login after installing this change; existing
Joomla sessions and local-password logins do not have the required logout tokens.

For these OAuth sessions, the plugin adds a checked checkbox next to the submit
button of the frontend `com_users` logout form and standard `mod_login` logout
forms. Change its text under the plugin's **Design > Logout checkbox text** setting;
an empty setting uses the translated default, "Logout from Hitobito" in English.
No Joomla core/template edits or JavaScript are required. Direct logout links and
forms without this checkbox retain their existing local-only logout behavior.

An unchecked box performs only the normal Joomla logout. A checked, CSRF-valid
POST captures the session-bound credentials before Joomla destroys its session.
Only after Joomla reports successful logout does the plugin refresh the ID token,
using a 15-second request with redirects disabled. The browser is then redirected
to the configured Hitobito instance's `/oidc/logout` with the fresh `id_token_hint`.
The refresh token remains server-side. The provider returns through the registered
callback; an expiring, single-use guest-session state restores Joomla's original
internal logout destination. Other Joomla logout plugins still run.

Hitobito requires a valid ID token and may reject expired tokens, which is why a
fresh token is obtained only when logging out, without background polling. If
refresh fails or no usable ID token is returned, Joomla logout remains complete
and a warning asks the user to log out of Hitobito directly. Provider downtime,
expired/revoked refresh tokens, and browser connectivity can prevent provider
logout. No provider-success message is inferred from a redirect alone.

The upstream [Hitobito logout controller](https://github.com/hitobito/hitobito/blob/master/app/controllers/doorkeeper/hitobito/oidc_sessions_controller.rb)
also clears its remembered login and removes active tokens for this user and OAuth
application. Backend logout behavior is unchanged.

## Security regression checks

Run the isolated checks with PHP compatible with your Joomla installation:

```text
php tests/security.php /path/to/joomla
```

The checks use Joomla's actual event/form libraries with in-memory application and
HTTP doubles. They do not start Joomla, access its database, or contact a provider.
They cover state/session binding, expiry, replay, PKCE parameters, failed exchanges,
callback context, frontend identity protection, backend editing, profile validation,
request timeouts, full callback behavior when account saves fail or throw, logout
form rendering, opt-out/CSRF protection, refresh failures, and safe logout returns. An actual
provider login and the administrator credential-check popup still require a
browser integration check.


## Development and releases

The Joomla extension lives in `plugin/`. Run `composer install` from the repository
root to install the development tools.

- `composer cs-check` checks formatting and `composer cs-fix` applies PHP-CS-Fixer.
- `composer phpcs` checks the PHPCS rules and `composer phpcbf` applies fixable rules.
  Both formatters use `header.txt` for PHP file headers.
- `composer phpstan` runs static analysis and `composer rector` previews Rector
  changes. Place an unpacked Joomla installation with its bundled dependencies
  in `joomla/` before running these commands.
- `php tools/fixindent.php` checks indentation. Add `fix` to apply changes.

Pull requests build an installable ZIP as a workflow artifact. Pushing a version
tag such as `v2.1.0` builds the same package and attaches it to a GitHub release.
The ZIP contains the contents of `plugin/`, with `hitobitoauth.xml` at its root.
