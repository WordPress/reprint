# File transfer reference

Examples use `$URL`, `$STATE_DIR`, `$FS_ROOT`, and an authorized `./reprint-key.pem` as described in [Conventions](https://developer.wordpress.org/reprint/reference/commands/#conventions). Run [preflight](https://developer.wordpress.org/reprint/reference/preflight/) with the same source address and state directory before downloading data.

This first builds a full index of the remote directory tree, then streams every file. It can be interrupted and resumed at any time — just re-run the same command:

```bash
php reprint.phar files-pull "$URL" \
  --private-key-path=./reprint-key.pem --state-dir="$STATE_DIR" --fs-root="$FS_ROOT"
```

After an interruption, the resumed pull can download again up to about 16 MiB of files it had already received.

Read [Progress, results, and exit codes](https://developer.wordpress.org/reprint/reference/progress-and-results/) for completion, continuation, and temporary-failure handling.

## File pull modes

`files-pull`, `pull-files`, and `pull` use `--mode=catch-up` by default. Catch-up applies paths whose remote index entries changed since the previous completed pull. A local edit remains when that remote path did not change, and a path found only in the local tree remains in place.

Use mirror mode when paths inside today's pull selection must match today's remote index:

```bash
php reprint.phar files-pull "$URL" \
  --private-key-path=./reprint-key.pem --state-dir="$STATE_DIR" --fs-root="$FS_ROOT" \
    --mode=mirror
```

For example, suppose `wp-content/themes/example/style.css` still contains `blue` remotely but contains `red` locally, and `debug.log` exists only locally. Catch-up leaves both paths alone when the remote index did not change. Mirror downloads the remote `style.css` and removes `debug.log` when both paths are inside the current pull selection.

The normal path options define that selection. This includes `--include`, `--exclude`, `--filter`, and `--remap`. Mirror does not change paths outside the selection. `--on-fs-root-nonempty=preserve-local` also keeps pre-existing local paths which were not recorded by the first pull.

File pulls always omit paths matched by the built-in default skip rules. These rules cover known generated backup archives, cache, log, upgrade, and temporary paths, plus version-control metadata, IDE and package-manager caches, operating-system metadata, and editor scratch files. `--include`, `--exclude`, `--filter`, and `--remap` cannot override these omissions.

`node_modules` directories are included by default because plugins and themes may bundle runtime PHP, JavaScript, and CSS dependencies there. Use `--exclude` to omit a specific directory when you know the site does not need it.

## Host platform plugins

New pulls keep host platform plugins, MU plugins, and host cache drop-ins. Reprint does not infer whether the destination needs them or whether the local copy will later be pushed back to the source host.

To request Reprint's host-plugin cleanup, pass `--exclude-host-plugins` before the pull starts:

```bash
php reprint.phar pull-files "$URL" \
  --private-key-path=./reprint-key.pem \
    --state-dir="$STATE_DIR" --fs-root="$FS_ROOT" --exclude-host-plugins
```

Cleanup skips listed host platform paths, including WP Engine and WP Cloud MU plugins, even when they are leftovers from an earlier host. Portable plugins stay: this includes Redis Cache, WP Rocket, SiteGround's Speed and Security Optimizers, and Force Strong Passwords. Generic cache drop-ins are excluded only when current preflight paths identify WP Cloud or WP Engine.

The pull choice is saved for that remote in the state directory. Later pulls use the same selection, and `db-apply` deactivates excluded regular plugins. `--include-host-plugins` selects preservation again. Existing state keeps its saved choice; only new state defaults to preservation. Changing the choice during an unfinished pull requires `--abort` first. Neither flag overrides explicit `--exclude` paths or the generated-file skip rules above.

**Local runtime cleanup is separate.** `apply-runtime` removes the listed local copies by default, including plugins that were downloaded by a preserving pull. Portable plugins stay. Pass `apply-runtime --include-host-plugins` to leave the local copies in place for that invocation. `apply-runtime --exclude-host-plugins` explicitly requests the default cleanup. Neither flag changes the saved pull selection, and the two flags cannot be combined.

The high-level `pull` command prepares a local runtime and uses this default cleanup regardless of its download selection. Product integrations can download files unchanged, then run `apply-runtime` before starting WordPress. A hosting platform can instead keep the plugins and perform its own setup without running `apply-runtime`. Preserved host plugins may prevent WordPress from booting without the source host's services.

For push-capable integrations, `files-diff` and `files-push` exclude paths removed by runtime cleanup and host plugins skipped by `--exclude-host-plugins`, so a later push does not delete the source host's plugins, even when you remove every other plugin from their directory. Later pushes keep leaving those paths unchanged on the source after a pull with `--include-host-plugins` downloads them. Skipping a later cleanup does not restore files already removed. Finish an interrupted files-push, or finish or abort an interrupted files-pull, before applying runtime cleanup. This does not make other local runtime or database changes suitable for production.

To fetch plugins skipped by a completed pull, start another `pull-files` with `--include-host-plugins`, or abort the completed `files-pull` and run it again with that flag. This cannot restore plugin activation removed by an earlier import. Runtime setup itself does not connect to or edit the database.

File pulls require `--state-dir` to be outside `--fs-root` in both modes. Downloaded files must not replace the state used to resume a pull. The selected mode is saved when `files-pull` starts. To switch modes, first run the same command with `--abort`, then start it again with the other `--mode` value.

## Non-empty local fs-root

By default, `files-pull` refuses to start if `--fs-root` is non-empty. If you need to use a non-empty local fs-root, the `--on-fs-root-nonempty` flag controls this behavior. It takes the following values:

- `--on-fs-root-nonempty=error` (default): throw an error and abort.
- `--on-fs-root-nonempty=preserve-local`: import into the non-empty directory while preserving all existing local content. Files and symlinks that an earlier pull wrote are Reprint's own: a later pull updates them when they change on the source, such as a host-managed plugin link that moves to another version directory. A symlink replaces only a link that an earlier pull created; directories that already exist are never replaced.

## Selecting files

Use repeatable source prefixes to include or exclude files. WordPress tokens expand from the saved preflight report:

```bash
php reprint.phar pull-files "$URL" \
  --private-key-path=./reprint-key.pem --state-dir="$STATE_DIR" --fs-root="$FS_ROOT" \
  --include=:wp-content: --exclude=:wp-uploads:
```

`--include=SOURCE` supplies an included source prefix and `--exclude=SOURCE` supplies an excluded prefix. Both accept WordPress tokens or absolute source paths; exclusions win when they overlap. A source prefix can select a directory or one file. `--remap SOURCE TARGET` changes where a selected source prefix is placed; use a target inside the filesystem root.

To download only uploads in a later high-level file pull:

```bash
php reprint.phar pull-files "$URL" \
  --private-key-path=./reprint-key.pem --state-dir="$STATE_DIR" --fs-root="$FS_ROOT" \
  --include=:wp-uploads:
```

To download WordPress content and only the WordPress core the site runs:

```bash
php reprint.phar pull-files "$URL" \
  --private-key-path=./reprint-key.pem --state-dir="$STATE_DIR" --fs-root="$FS_ROOT" \
  --include=:wp-content: --include=:wp-core:
```

`:wp-core:` selects `wp-admin`, `wp-includes`, and the core files directly in ABSPATH, such as `index.php`, `wp-load.php`, and `xmlrpc.php`. It leaves out `wp-config.php` and every other site file next to core, such as `.htaccess`, `robots.txt`, or a `wp-salt.php` that `wp-config.php` requires: core is the fixed set of files WordPress ships, not every `wp-*.php` file. On hosts that keep several WordPress versions side by side, such as WP Cloud, only the version the site runs is downloaded. When the site moves to another version or ABSPATH, the next pull with `:wp-core:` removes the core files earlier pulls with `:wp-core:` downloaded, including those of a pull that was interrupted and aborted. Other files in or beside the old location stay, and the old directory is removed only once it is empty. A pull without `:wp-core:` leaves earlier core in place. The source still indexes all of ABSPATH, so a core file the source removed, such as `readme.html`, needs no special handling. `:wp-core:` must be used whole. In ABSPATH, `:wp-core:` selects only core: a selected symlink that points to another directory there, such as a plugin linked to a shared folder next to core, does not pull that directory, and the link does not resolve locally. A symlink to a directory that contains ABSPATH pulls nothing more either, so it never brings in `wp-config.php`. Symlinks in directories outside the selection are not followed.

If you supply WordPress core yourself, download everything except the core the site runs:

```bash
php reprint.phar pull-files "$URL" \
  --private-key-path=./reprint-key.pem --state-dir="$STATE_DIR" --fs-root="$FS_ROOT" \
  --exclude=:wp-core:
```

This keeps `wp-config.php`, `.htaccess`, and every other site file next to core. With `--mode=mirror`, core files you placed locally are neither replaced nor deleted. On WP Cloud, other WordPress versions installed next to the one the site runs are still downloaded; add `--include=:wp-content:` to skip them. `:wp-core:` can't be both included and excluded.

Low-level `files-pull` needs a completed operation cleared with `--abort` before starting another delta. Use `pull-files` if you want the client to handle repeat runs without that manual reset.

Older callers can still use `--filter=essential-files` to omit uploads and low-level `--filter=skipped-earlier` to select only uploads. These are presets for the same path rules, not a separate skipped-file list. New integrations can use the explicit include and exclude options above.

Symlinks are followed by default. With `--no-follow-symlinks`, a selected symlink is copied as a link without indexing its target. A selected path reached through a symlinked parent is rejected; use the default or `--follow-symlinks` so Reprint can preserve the requested link path and index the physical target.

A link whose target was followed points to the place where that target was downloaded. On a Linux or macOS destination, any other link keeps the value the source reported, with one exception: when `--remap` places a relative link and its target at different relative positions, Reprint rewrites the value so it reaches the target's mapped location. For example, on WP Cloud `wp-content/plugins/akismet` points to `../../../wordpress/plugins/akismet/latest`. With `--remap :wp-content: :fs-root:/wp-content`, the link lands at `wp-content/plugins/akismet` in the filesystem root and now points to `../../srv/wordpress/plugins/akismet/latest`, where Reprint places `/srv/wordpress` when no rule moves it. The link resolves only when the pull downloads its target, either because the target is selected or because Reprint follows the link; with `--no-follow-symlinks` and an unselected target it points at a path inside the filesystem root where nothing exists. Every mapped location is inside the filesystem root, so a rewritten link never points outside it. Absolute link values are not rewritten this way. Reprint compares only where the link and its target land, not the directories a value passes through: a value such as `wp-content/../index.php` keeps its spelling when `wp-content` is remapped, and does not resolve locally because the local `wp-content` is elsewhere.

Replacing or deleting a local symlink changes the link itself, not its target. Selected paths must remain inside the filesystem root after resolving existing parent links. Reprint reports blocked paths rather than writing outside that root.

See [Windows sources](https://developer.wordpress.org/reprint/guides/windows-sources/) for drive-letter and share paths.

### Links on a Windows destination

On a Windows destination, `pull-files`, `merge-wp-content`, and `flat-docroot` write each link as a full Windows path, such as `C:\Sites\example\wp-content\plugins\shared`. Keep `--fs-root` where it is after the pull.

PHP on Windows creates symlinks only for an account with the symlink privilege, such as an administrator running elevated. Any other account, including an administrator running without elevation, gets these instead:

| Source link points to | Created on the destination |
| --- | --- |
| A directory | A junction to the directory at the end of the link. It behaves like a symlink to the directory, so edits through it change the downloaded tree. |
| A file | A copy of the file. Edits to the copy stay in that copy. |
| Nothing, or a path outside the pull | Nothing. The link is reported and skipped. This applies to every Windows account. |

A link whose target has not been downloaded yet is created after the file transfer, once its target is in place.

When a link points through other links, the junction skips them and points at the real directory they lead to. On WP Cloud, `wp-content/plugins/jetpack` links to `srv/wordpress/plugins/jetpack/latest`, `srv/wordpress` links to `wordpress`, and `latest` links to a version directory such as `16.5-beta`, so the junction for `wp-content\plugins\jetpack` points at `wordpress\plugins\jetpack\16.5-beta`. PHP on Windows follows only part of a chain of junctions when it resolves a path, so WordPress would otherwise see one plugin under several paths and build broken plugin URLs, such as `/wp-content/plugins/C:/Users/...`. When a later pull finds that a link in such a chain changed on the source, for example `latest` moved to a new version, it points each junction an earlier pull created at the new directory. A junction you created yourself is left as it is.

The audit log records each link to a file that became a copy, with the link's path and its target.

Running `flat-docroot` again keeps a copy that still matches its source. A copy that differs, because you edited it or because a later pull changed its source, stops the run. Pass `--force` to replace it with a fresh copy.

### Names a Windows destination cannot store

A Linux or macOS source can hold file names that Windows cannot store. A native Windows client skips a file, directory, or link when any name in its path:

- contains a control character, such as a newline or tab, or one of `<`, `>`, `:`, `"`, `|`, `?`, `*`, `\`
- ends in a dot or a space
- is a reserved device name, such as `CON`, `PRN`, `AUX`, `NUL`, `COM1` to `COM9`, or `LPT1` to `LPT9`, with or without an extension (`nul.txt` is reserved too)

The client leaves these paths out when it reads the source's file list, so it never downloads them, and skipping a directory skips everything under it. The audit log records each skipped path with the name and the reason, in a line starting `WINDOWS UNSTORABLE NAME`. Every later pull checks the list again and skips the same paths, and they are not counted in progress totals. To copy such a file, rename it on the source, or pull from WSL, macOS, or Linux.

Linux and macOS clients store these names unchanged. A Windows source already uses Windows names, so this check applies only to sources that report Unix paths.

## Rewrite asset URLs

Pass `--new-site-url` or repeat `--rewrite-url FROM TO` before the first file pull when the destination address differs. `pull` applies its mappings to both CSS downloads and the database; `pull-files` accepts them too.

CSS rewriting covers `url()`, bare `@import` strings, and `image-set()` strings. It matches HTTP(S) and protocol-relative URL bases after decoding CSS escapes. Comments, displayed text, relative URLs, unrelated domains, and other file types remain unchanged. The rewritten value uses CSS escaping and may gain quotes. Generated stylesheets under uploads are rewritten rather than removed.

Mappings remain bound to the saved remote index. Later downloads reuse them when the options are omitted. Different mappings require a fresh state directory and empty filesystem root. A later `db-apply` or `db-rewrite-urls` does not change files already downloaded.
