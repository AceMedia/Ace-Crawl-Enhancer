# Shared Ace AI connection

**Settings → Ace AI connection** is shared by Ace SEO and Adaptive Customer Engagement. On multisite, **Network Admin → Settings → Ace AI connection** supplies the default for every site. A site administrator can inherit it, use their own connection, or switch AI off. These settings belong to the site/network, not the WordPress administrator who saved them; scheduled jobs use the same selection.

## Library 1.5.0: one copy in every plugin

Every Ace plugin that offers AI carries `includes/shared-ai/` byte for byte, described by `includes/shared-ai/MANIFEST.json`. The newest copy present is elected and serves every plugin, in either load order (`tests/shared-ai-election-test.php`). This checkout is the canonical source: change the library here, then run `python3 bin/sync-shared-ai.py --to ../Other-Plugin`. Each plugin's `tests/shared-ai-manifest-test.php` fails if its copy was edited in place. The library names no host plugin; a host changes its behaviour only through `acemedia_ai_*` filters (for example `acemedia_ai_connection_savebar`).

## WordPress AI first

- **WordPress AI Client** (WordPress 7.0+): choose "WordPress AI Client" as the connection to use whatever provider the site has under Settings > Connectors. The connection screen recommends it when a text provider is ready there.
- **Site-wide AI switch:** when `wp_supports_ai()` is false (the `WP_AI_SUPPORT` constant or the `wp_supports_ai` filter), every provider here stops, including API keys, ChatGPT and command-line tools. Status reads `switched_off`.
- **Abilities API:** `acemedia-ai/connection-status` (read-only, `manage_options`) reports the status, scope, provider, whether WordPress AI is ready and which command-line runners exist. It never returns keys or tokens.

## Codex CLI and Claude Code (host-provided runner)

The library never runs programs. A site owner who wants Codex CLI or Claude Code signs the tool in on their own server and registers a runner:

```php
add_filter( 'acemedia_ai_cli_runner', function ( $reply, $cli, $sub, $scope, $stdin, $timeout ) {
	if ( null !== $reply || ! in_array( $cli, array( 'codex', 'claude' ), true ) ) {
		return $reply; // Not ours: leave it for another runner.
	}
	// Call one fixed wrapper as the AI tool's own user; send $stdin on standard input; return the decoded JSON reply.
}, 10, 6 );
```

`$cli` is `codex` or `claude`. `$sub` is `status`, `login-start`, `login-status`, `login-cancel`, `logout`, `models` or `ask`. `$scope` is `site-<id>` or `network-<id>`: keep one tool home per scope so accounts never mix. Replies: `status` / `login-status` return `connected`, `pending`, `account` (plus `url`, `code` during a Codex device sign-in); `ask` receives `{"model","effort","messages"}` and returns `message`, `model`, `usage`; `models` returns `[{"id","label"}]`. Non-interactive modes are `codex exec` and `claude -p`. Claude Code is signed in on the server (`claude`, then `/login`) and chosen from the connection list; Codex can also sign in from the connection screen. The older `acemedia_ai_codex_runner` filter still works for Codex.

The connection screen shows these steps and a fuller example runner (dedicated system user, one `sudoers` line for a single wrapper, `proc_open` with fixed arguments).

## Sign in with ChatGPT (host-provided runner)

This plugin never runs programs on your server. If your host wants to offer "Sign in with ChatGPT" from the settings screen, it registers a runner on the `acemedia_ai_codex_runner` filter:

```php
add_filter( 'acemedia_ai_codex_runner', function ( $reply, $sub, $scope, $stdin, $timeout ) {
    // $sub: login-start | login-status | login-cancel | logout | models | ask
    // $scope: network-<id> or site-<blog_id>, one isolated Codex home each.
    // Return the decoded reply array, or a WP_Error.
}, 10, 5 );
```

With no runner registered the sign-in section says so and nothing else changes. OpenAI documents this login only for Codex's own clients, so use it only with an account you are entitled to use this way. The browser-side helper below needs no runner.

The bridge sends requests to `codex exec` through stdin and reads the structured JSON events. A failed turn returns a short, safe category such as `rate_limited`, `sign_in_required` or `transport_error`; raw Codex stderr, prompts and provider messages are never shown to visitors. A successful `login-status` confirms the connection is signed in, but it does not prove every model request will succeed. If a chat fails, check the bridge version and run one bounded test under the configured service account before asking for another sign-in. Keep the bridge copies in Ace Crawl Enhancer and Adaptive Customer Engagement identical when upgrading either plugin.

## Connect a ChatGPT subscription with the browser-side helper (alternative)

This is the open-source self-hosted route documented by OpenAI for servers without a Codex runner. It is not a direct WordPress OAuth callback, and no account is connected automatically.

1. Open the connection settings at the intended scope. On a multisite network, use **Network Admin**, then test the first AI feature on a development subsite.
2. Download the sign-in helper to the computer running your browser. It requires Node.js 20 or newer. Expand **Set up on a self-hosted server** for the command containing this installation's host ID.
3. Run that command in a private folder, open the one-time link it prints, and approve the requested ChatGPT plan permission. The helper listens on `127.0.0.1` on that computer; running it on a different server will not receive the browser callback.
4. Import the resulting protected credential file in settings and confirm the site/network scope. Never paste credentials into chat or tickets. Remove the transfer file after import. The `.registration` companion contains the issued client/account mapping and can be kept privately for later sign-in; pass it as the optional third helper argument to reuse that registration.
5. Choose a text model from the connected account's catalogue. No inference request is made by import or model selection. Run the first text feature only when ready to use the authorised account's allowance.

The helper validates state, PKCE, issued client registration, signed account identity, nonce and granted plan scopes. Imported identity is verified again against OpenAI's signing keys. Tokens are encrypted in the selected scope's single connection record. The VM/site owns later refreshes; do not run another runtime against the copied refresh token.

**Availability:** eligibility, consent and actual requests still depend on the user's OpenAI account. This integration does not establish commercial partner approval or guarantee that any particular shared-site workload is permitted. OpenAI's [overview](https://developers.openai.com/siwc/token-sharing-open-source) distinguishes open-source/self-hosted tools from paid/remotely hosted apps. A direct website callback requires the [registered partner route](https://developers.openai.com/siwc/request-client-id). We do not borrow Codex credentials or invent a registered client ID.

## Scope and permissions

| Selection | Behaviour |
| --- | --- |
| Network connection | Sites without an override inherit it; only network administrators may change it. |
| Site's own connection | Replaces inheritance for every participating Ace plugin on that site. |
| Switch AI off | Stops managed AI access; no network or old plugin-key fallback. |
| Missing, expired or unreadable override | Requires repair or a successful refresh; never silently charges another account. |
| Installation not yet configured | Preserves existing explicit plugin settings until shared management is saved. |

Subscription access (Codex runner or helper import) currently supports **text only**. It does not grant image generation, audio, web search or Decisions access. An explicitly selected API-key connection is separately billed and offers independent text/image/audio permissions. Existing plugin feature switches still apply. With the Codex runner, an empty model selection means the runner default (`gpt-6-luna` unless `ACE_CODEX_MODEL` says otherwise).

## Refresh and disconnection

Both plugins resolve the same connection on each request, including after `switch_to_blog()`. For helper imports, a database lease serialises refreshes by site/network; compare-and-swap protects reconnects or disconnects from an older worker overwriting their changes. Access and rotating refresh tokens update together. A revoked grant requires reconnection. A transient transport error does not silently switch billing or destroy the refresh token. For the Codex runner, Codex itself refreshes the tokens inside its own home; WordPress stores only the account label and model.

**Disconnect ChatGPT at this scope** attempts to revoke the renewable session, clears local tokens and switches that scope off. If remote revocation cannot be confirmed, the screen says so and directs the administrator to ChatGPT settings. **Sign out of ChatGPT at this scope** (Codex runner) runs `codex logout` in that scope's home and switches the scope off. Merely switching to inheritance/off clears that scope's local connection; use the explicit disconnect action first to request remote revocation. Retain the helper's private registration companion to reuse the same issued client later.

Credentials are authenticated-encrypted using the WordPress authentication salt; site options are not autoloaded. Moving a database without its salts requires reconnecting. Status output contains the account label and chosen model but never tokens. Removing one consumer does not delete the shared record needed by another. Explicit disconnection is the cleanup mechanism.

Both plugins bundle identical `includes/shared-ai` files. A single early `plugins_loaded` hook chooses the highest registered bundle version deterministically. Consumers remain independently installable. Keep bundle files identical when releasing and review compatibility before changing this shared contract.

## Verification and limits

Local verification includes scope/encryption/capability checks, signed identity rejection cases, state/PKCE callback checks, interrupted/failed stream handling, token rotation/concurrency, cross-plugin transport checks, real WordPress multisite inheritance and real database refresh-lock tests with provider HTTP mocked. `tests/shared-ai-codex-test.php` exercises the Codex runner contract against a fake bridge: device code surfaced without saving, adoption on approval, inherited sites asking through the network home, model catalogue, sign-out, capability and command-injection checks. Browser checks cover settings save, required file/scope consent and mobile layout.

No successful real user OAuth consent or live inference is implied by those tests. The first real account sign-in and permitted text request remain an explicit acceptance step. Responses are bounded to 2 MiB and accepted only after a terminal `response.completed` event; an incomplete or failed stream is not returned as a successful partial answer.

Official references: [registration and sign-in](https://developers.openai.com/siwc/token-sharing-open-source/sign-in), [self-hosted VMs](https://developers.openai.com/siwc/token-sharing-open-source/self-hosted-vms), [sessions and refresh](https://developers.openai.com/siwc/token-sharing-open-source/profiles-and-sessions), [models and inference](https://developers.openai.com/siwc/token-sharing-open-source/models-and-inference), [Codex app-server auth](https://developers.openai.com/codex/app-server).
