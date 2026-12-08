<?php

use WordPress\Reprint\Server\Utils;
use function WordPress\Filesystem\wp_join_unix_paths;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Importer classes use unprefixed domain names.
// phpcs:disable Generic.Classes.OpeningBraceSameLine.BraceOnNewLine -- Importer classes place braces on the following line.

/**
 * Chooses, compares, and removes symlink values in the local filesystem.
 *
 * Links made on Unix are relative, so a pulled tree still works after it
 * moves. Links made on Windows are absolute, because Windows and PHP there
 * handle relative values differently:
 *
 * - A managed plugin's relative link, reached through flat-docroot's
 *   relative wp-content link, resolved outside the pulled tree in the
 *   Linux-to-Windows end-to-end test. Absolute values resolve there.
 * - Windows does not treat forward slashes in a value as separators.
 * - symlink() looks at a relative target from the current directory to
 *   decide between a file and a directory link.
 * - readlink() returns the resolved target of a relative link rather than
 *   its value. It returns an absolute value as stored.
 *
 * symlink() on Windows also needs the target to exist and an account that
 * may create symlinks, and unlink() cannot remove a link to a directory.
 */
final class LocalLink
{
    /**
     * Returns the value for a link in $link_directory that reaches $target_path.
     *
     * @param string $link_directory Absolute directory that will hold the link.
     * @param string $target_path    Absolute path the link must reach.
     * @return string A relative value on Unix; an absolute path with backslashes on Windows.
     */
    public static function link_value(string $link_directory, string $target_path): string
    {
        if (Utils::native_path_format() === 'windows') {
            return str_replace('/', '\\', Utils::normalize_path($target_path, 'windows'));
        }
        return Utils::relative_link_target($link_directory, $target_path, 'unix');
    }

    /**
     * Spells a relative link value received from the source for this filesystem.
     *
     * @param string $source_link_value Link value as the source reported it.
     * @param string $link_path         Local path of the link.
     * @return string The value unchanged on Unix or when it is not relative;
     *                otherwise the absolute Windows path it names.
     */
    public static function native_link_value(string $source_link_value, string $link_path): string
    {
        if (
            Utils::native_path_format() !== 'windows'
            || Utils::is_absolute_path($source_link_value, 'windows')
            || Utils::str_starts_with($source_link_value, '/')
        ) {
            return $source_link_value;
        }
        return self::link_value(dirname($link_path), wp_join_unix_paths(dirname($link_path), $source_link_value));
    }

    /**
     * Creates a symlink at $link_path with $link_value.
     *
     * Windows PHP resolves a relative value from the current directory to
     * choose between a file and a directory link, so a relative value is
     * created from the link's own directory. Failures return false without
     * a PHP warning; callers report them.
     *
     * @param string $link_value Value to store in the link.
     * @param string $link_path  Path of the new link.
     */
    public static function create_symlink(string $link_value, string $link_path): bool
    {
        if (Utils::native_path_format() !== 'windows') {
            return @symlink($link_value, $link_path);
        }
        if (Utils::is_absolute_path($link_value, 'windows')) {
            $created = @symlink($link_value, $link_path);
        } else {
            $working_directory = getcwd();
            if ($working_directory === false || !@chdir(dirname($link_path))) {
                return false;
            }
            try {
                $created = @symlink($link_value, basename($link_path));
            } finally {
                chdir($working_directory);
            }
        }
        return $created || self::create_symlink_substitute($link_value, $link_path);
    }

    /**
     * Stands in for a symlink that this Windows account may not create.
     *
     * Creating a Windows symlink needs a privilege that standard accounts,
     * and administrators without elevation, do not hold. Any account may
     * create a junction to a directory. A file is copied, so it shows the
     * target's contents as of this call. A hard link would stay current, but
     * PHP sees it as an ordinary file, so a later copy() or download over it
     * would also rewrite the target.
     *
     * The junction points at the directory at the end of every link along
     * the value, not at the next link. PHP's realpath() on Windows follows
     * only part of a chain of junctions, so WordPress would see one plugin
     * under several paths and build broken plugin URLs from them.
     *
     * @param string $link_value Value the symlink would have had.
     * @param string $link_path  Path of the new entry.
     */
    private static function create_symlink_substitute(string $link_value, string $link_path): bool
    {
        $target_path = self::lexical_target($link_value, $link_path);
        $final_directory = self::final_directory($target_path);
        if ($final_directory !== null) {
            return self::create_junction($final_directory, $link_path);
        }
        if (is_file($target_path)) {
            return @copy($target_path, $link_path);
        }
        return false;
    }

    /**
     * Creates a Windows junction at $junction_path to $target_directory.
     *
     * @param string $target_directory Absolute path of an existing directory.
     * @param string $junction_path    Path of the new junction.
     */
    public static function create_junction(string $target_directory, string $junction_path): bool
    {
        // PHP has no junction call; mklink is built into cmd and takes no privilege for /J.
        $process = @proc_open(
            'cmd /d /c mklink /J "' . str_replace('/', '\\', $junction_path) . '" "' . str_replace('/', '\\', $target_directory) . '"',
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        clearstatcache(true, $junction_path);
        return proc_close($process) === 0 && self::is_link($junction_path);
    }

    /**
     * Whether $path is a Windows junction rather than a symlink.
     *
     * Reprint creates junctions only where this account may not create a
     * symlink, and points each at the directory at the end of its link's
     * chain, so a junction's value is compared by where it leads.
     *
     * @param string $path Path to inspect without following it.
     */
    public static function is_junction(string $path): bool
    {
        return Utils::native_path_format() === 'windows' && !is_link($path) && Utils::source_is_link($path);
    }

    /**
     * Returns the directory $absolute_path reaches once every link along it is followed.
     *
     * Each component is checked for a symlink or junction and replaced by its
     * target, as the operating system does, so the result names no link.
     * This works on every platform and does not rely on realpath(), which on
     * Windows stops partway through a chain of junctions.
     *
     * @param string $absolute_path Absolute path that may pass through links.
     * @return string|null The directory with its canonical spelling, or null
     *                     when a component along the way is missing, a link
     *                     cannot be read, the links loop, or the path ends at
     *                     something other than a directory.
     */
    public static function final_directory(string $absolute_path): ?string
    {
        try {
            $resolved_path = self::resolve_links($absolute_path);
        } catch (RuntimeException $resolve_failure) {
            return null;
        }
        // No link remains in the path, so realpath() only settles its spelling.
        $canonical_path = is_dir($resolved_path) ? realpath($resolved_path) : false;
        return $canonical_path === false ? null : Utils::normalize_path($canonical_path, Utils::native_path_format());
    }

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Local path errors are CLI text, not HTML.
    /**
     * Follows every link along $absolute_path, applying each ".." after the link before it.
     *
     * Components after a missing one are kept as spelled, because a later
     * ".." can return to existing paths.
     *
     * @param string      $absolute_path       Absolute path that may pass through links.
     * @param string|null $link_free_directory A directory whose own path holds no link, such
     *                                         as a realpath() result. The walk starts there for
     *                                         paths below it, instead of at the path's root.
     * @return string The path with every existing link along it replaced by its target.
     * @throws RuntimeException When a link cannot be read or more than 40 links are followed.
     */
    public static function resolve_links(string $absolute_path, ?string $link_free_directory = null): string
    {
        $path_format = Utils::native_path_format();
        $links_followed = 0;
        while (true) {
            $absolute_path = Utils::normalize_path_separators($absolute_path, $path_format);
            $share_root = $path_format === 'windows' ? Utils::windows_share_root($absolute_path) : null;
            $path_root = '/';
            if ($share_root !== null) {
                $path_root = Utils::normalize_path_separators($share_root, $path_format);
            } elseif ($path_format === 'windows' && preg_match('~^[A-Z]:/~', $absolute_path)) {
                $path_root = substr($absolute_path, 0, 3);
            }
            $walk_start = $path_root;
            if ($link_free_directory !== null && Utils::path_is_same_as_or_descendant_of($absolute_path, $link_free_directory)) {
                $walk_start = $link_free_directory;
            }
            $components = explode('/', ltrim(substr($absolute_path, strlen($walk_start)), '/'));
            $resolved = $walk_start;
            foreach ($components as $index => $component) {
                // Apply .. only after expanding the preceding link. Walk even
                // a missing component: a later .. can return to existing paths.
                $resolved = Utils::normalize_path(wp_join_unix_paths($resolved, $component), $path_format);
                if (!self::is_link($resolved)) {
                    continue;
                }
                $link_target = readlink($resolved);
                if ($link_target === false) {
                    throw new RuntimeException("Cannot read symlink while resolving local path: {$resolved}");
                }
                // 40 matches the Linux limit on links followed in one lookup.
                if (++$links_followed > 40) {
                    throw new RuntimeException("Cannot resolve local path {$absolute_path}: more than 40 links were followed.");
                }
                $absolute_path = wp_join_unix_paths(
                    Utils::is_absolute_path($link_target, $path_format)
                        ? $link_target
                        : wp_join_unix_paths(dirname($resolved), $link_target),
                    implode('/', array_slice($components, $index + 1))
                );
                continue 2;
            }
            return $resolved;
        }
    }
    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /**
     * Whether $path is a symlink, or on Windows a junction.
     *
     * Windows PHP reports a junction as neither a link nor a directory, so
     * is_link() alone would let a removal treat it as a file and a traversal
     * miss it.
     *
     * @param string $path Path to inspect without following it.
     */
    public static function is_link(string $path): bool
    {
        if (Utils::native_path_format() !== 'windows') {
            return is_link($path);
        }
        return Utils::source_is_link($path);
    }

    /**
     * Whether symlink() accepts a target that does not exist yet.
     *
     * Windows needs to know whether the target is a directory, and PHP finds
     * out by looking at it, so there a link can only follow its target.
     */
    public static function can_create_symlink_before_target(): bool
    {
        return Utils::native_path_format() !== 'windows';
    }

    /**
     * Whether the path that $link_value names from $link_path's directory exists.
     *
     * @param string $link_value Relative value resolved from the link's directory, or an absolute path.
     * @param string $link_path  Path of the link, which need not exist.
     */
    public static function target_exists(string $link_value, string $link_path): bool
    {
        return file_exists(self::lexical_target($link_value, $link_path));
    }

    /**
     * Whether $link_path is a symlink that already has $link_value.
     *
     * Windows PHP reads a relative link back as its resolved target, so there
     * a value matches when the link and the value name the same directory
     * entry. A Windows file that stands in for a file symlink matches when it
     * has the target's contents, and a junction matches when it leads to the
     * directory at the end of the value's chain of links.
     *
     * @param string $link_path  Path that may be a symlink.
     * @param string $link_value Value the link should have.
     */
    public static function has_value(string $link_path, string $link_value): bool
    {
        if (!self::is_link($link_path)) {
            // A copy made in place of a file symlink has its target's contents.
            $target_path = self::lexical_target($link_value, $link_path);
            return Utils::native_path_format() === 'windows'
                && is_file($link_path)
                && is_file($target_path)
                && filesize($link_path) === filesize($target_path)
                && sha1_file($link_path) === sha1_file($target_path);
        }
        $current_link_value = @readlink($link_path);
        if (self::is_junction($link_path)) {
            // A junction points at the end of the value's chain of links.
            $final_directory = self::final_directory(self::lexical_target($link_value, $link_path));
            return $current_link_value !== false
                && $final_directory !== null
                && $final_directory === self::final_directory($current_link_value);
        }
        if ($current_link_value === $link_value) {
            return true;
        }
        if (Utils::native_path_format() !== 'windows' || $current_link_value === false) {
            return false;
        }
        // One directory can be spelled with its short 8.3 name or its long name.
        return Utils::realpath_with_missing_tail($current_link_value)
            === Utils::realpath_with_missing_tail(self::lexical_target($link_value, $link_path));
    }

    /**
     * Returns the Windows value a link needs after it moves from $source_link_path
     * to $destination_link_path.
     *
     * $read_link_value is what readlink() returned: the resolved absolute
     * target of a relative link, or the stored value of an absolute one.
     * A target inside $moving_tree moves with it, so the new value keeps the
     * link's position relative to that target. Any other target stays where
     * it is.
     *
     * @param string $source_link_path      Link path before the move.
     * @param string $destination_link_path Link path after the move.
     * @param string $read_link_value       readlink() of the link before the move.
     * @param string $moving_tree           Directory whose contents move together.
     */
    public static function windows_moved_link_value(
        string $source_link_path,
        string $destination_link_path,
        string $read_link_value,
        string $moving_tree
    ): string {
        $resolved_target = Utils::realpath_with_missing_tail(
            Utils::is_absolute_path($read_link_value, 'windows')
                ? $read_link_value
                : wp_join_unix_paths(dirname($source_link_path), $read_link_value)
        );
        if (Utils::path_is_same_as_or_descendant_of($resolved_target, Utils::realpath_with_missing_tail($moving_tree))) {
            $resolved_target = Utils::normalize_path(
                wp_join_unix_paths(
                    Utils::realpath_with_missing_tail(dirname($destination_link_path)),
                    Utils::relative_link_target(Utils::realpath_with_missing_tail(dirname($source_link_path)), $resolved_target, 'windows')
                ),
                'windows'
            );
        }
        return self::link_value(dirname($destination_link_path), $resolved_target);
    }

    /** Returns the path $link_value names from the directory holding $link_path. */
    private static function lexical_target(string $link_value, string $link_path): string
    {
        $path_format = Utils::native_path_format();
        if (Utils::is_absolute_path($link_value, $path_format)) {
            return $link_value;
        }
        return Utils::normalize_path(wp_join_unix_paths(dirname($link_path), $link_value), $path_format);
    }
}
