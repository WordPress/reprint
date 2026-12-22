# Authorize the Reprint client

Use this page when a Reprint client has given you a Migration Token to paste into WordPress. If you have not started a copy yet, follow [Clone your site](https://developer.wordpress.org/reprint/getting-started/copy-a-site/); it includes these steps.

Authorizing the client lets it download the site's database and files, including private content.

## Install the plugin

1. Sign in to the site as an administrator.
2. Open **Plugins → Add New Plugin** and search for **Reprint**.
3. Install and activate the [Reprint plugin from WordPress.org](https://wordpress.org/plugins/reprint/).
4. Open **Tools → Reprint Server**.

Activation alone does not authorize a client or start a transfer. If your host prevents plugin installation, ask the host or site administrator to install it.

## Authorize the client

1. Copy the Migration Token printed by the client.
2. In **Tools → Reprint Server**, find **Authorize a client to copy this site**.
3. Paste the token into **Migration Token** and choose **Authorize client**.
4. Run the same client command again to start the copy.

The WordPress confirmation means the token was saved. Check copy progress in your terminal.

## If the screen asks for a connection token

Some hosts use a shared connection token instead of a Migration Token. Follow the form shown in the plugin settings.

Choose **Generate new token**, then **Save connection token**. This token acts as a password for downloads; keep it private.

Replace `--private-key-path=...` with `--secret='TOKEN'` on commands that contact the source. Replace `TOKEN` with the saved value and include it again when resuming. Your shell history may retain the token.

## From the command line

With shell access to the source site, you can authorize a client through WP-CLI instead of signing in to wp-admin. Install and activate the Reprint server plugin first, then run these commands from the WordPress directory or supply WP-CLI's `--path` option.

```sh
wp reprint status
wp reprint status --format=json
```

Status reports the site's Reprint API URL, the required authentication scheme (`key` or `hmac`), whether access is configured, whether an effective connection token exists, whether credentials come from files, and whether the server runtime is available. For `key` authentication, supply the public key printed by your Reprint client, either as a quoted argument or on stdin:

```sh
wp reprint key add 'PUBLIC_KEY_FROM_CLIENT'
wp reprint key add - < /path/to/reprint-client.pub
ssh source-host wp --path=/path/to/wordpress reprint key add - < ~/.reprint/id.pub
wp reprint key list
wp reprint key list --format=json
wp reprint key remove KEY_ID
```

`key add` prints the enrolled key ID. The public key must be a Reprint Migration Token or a `BEGIN PUBLIC KEY` PEM block containing an RSA key of at least 3072 bits. An SSH-format public key is not accepted.

`key list` reports `key_id` and `added_at`. Table dates are UTC; `unknown` means the enrollment date is unavailable. JSON uses integer Unix timestamps, with `0` for an unknown date. CSV, YAML, and count formats are also supported.

For `hmac` authentication, store a connection token supplied by your client, or generate a new one:

```sh
wp reprint token set - < /path/to/protected-connection-token
wp reprint token generate
wp reprint token remove
```

`token set TOKEN` also accepts an argument, but shell history and process listings may expose it. Stdin avoids putting it in the command arguments. Token input must be nonempty and unchanged by WordPress text sanitization, with no control characters or surrounding whitespace. Stdin may end with one newline; embedded newlines are rejected. Use `token remove` to remove the stored token.

`token generate` stores a new token and prints it once. Copy it into your client's `--secret` option and keep it private. Avoid CI logs, shell tracing, and shared terminal recordings when handling tokens. No command displays an existing token. Storing or generating a token does not change the required authentication scheme.

The commands work without an admin browser session, but WordPress and the plugin must still load successfully. A fatal error during bootstrap can prevent them from running.

## Remove access

In **Tools → Reprint Server**, find the client's Migration Token ID and choose **Remove Migration Token**. For connection-token access, clear or replace the connection token; this disconnects clients using the old value.

If the screen says your host manages credentials through `public-keys.php` or `secret.php`, ask the host to change them. This screen cannot edit those files. Previously downloaded copies stay on the destination computer.

## Multisite networks

A network administrator must network-activate the plugin and manage access in the network's Reprint Server settings. Client access can cover multiple sites in that network. The cloning guide covers single-site installations only.

Next: [Clone your site](https://developer.wordpress.org/reprint/getting-started/copy-a-site/), or [Troubleshooting](https://developer.wordpress.org/reprint/guides/troubleshooting/).
