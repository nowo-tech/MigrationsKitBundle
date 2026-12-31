<?php

declare(strict_types=1);

namespace Nowo\MigrationsKitBundle\Versions;

use RuntimeException;

use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_map;
use function array_merge;
use function array_pop;
use function array_shift;
use function array_unique;
use function array_values;
use function basename;
use function dirname;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function getcwd;
use function getenv;
use function implode;
use function in_array;
use function is_dir;
use function is_executable;
use function is_file;
use function is_link;
use function is_resource;
use function is_string;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_open;
use function readlink;
use function realpath;
use function rtrim;
use function scandir;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function stream_get_contents;
use function strlen;
use function strrpos;
use function substr;
use function trim;

use const DIRECTORY_SEPARATOR;

/**
 * Migration versions of a directory in the working tree and at a git ref (2.4, KIT-75). Runs `git` without a shell
 * (argument list), in the repository that holds the project.
 *
 * Not marked `final`: a PHPUnit double subclasses it to force the "git could not be started" branch, which no input
 * to proc_open() can produce.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
readonly class GitMigrationFiles
{
    /**
     * Absolute, also for git: with a thread-safe PHP a child process starts in the directory of the process, not in the
     * one that chdir() has set, which is the one of the file functions.
     */
    private string $projectDir;

    /**
     * @param string $projectDir when it is relative, it starts at the current directory of this moment
     */
    public function __construct(string $projectDir)
    {
        // A stream wrapper (`scheme://`) and a Windows network path (`\\server`) are absolute too.
        $current          = preg_match('~^(/|\\\\|[A-Za-z]:|[A-Za-z][A-Za-z0-9+.-]*://)~', $projectDir) === 1 ? false : getcwd();
        $this->projectDir = $current === false ? $projectDir : rtrim($current, '/') . '/' . $projectDir;
    }

    /**
     * The latest tag reachable from HEAD (`git describe --tags --abbrev=0`), or null when there is none.
     *
     * `git describe` fails the same way for "no tag" and for "no repository", and its message is translated, so null
     * is returned only when git can read HEAD and lists no tag reachable from it.
     *
     * @throws RuntimeException when git cannot read the repository (none, no commit yet, git not installed...)
     */
    public function latestTag(): ?string
    {
        $this->assertSameRepositoryAsTheProject();
        [$code, $out, $describeError] = $this->git(['describe', '--tags', '--abbrev=0']);
        if ($code === 0) {
            return trim($out);
        }
        [$code, , $error] = $this->git(['rev-parse', '--verify', 'HEAD^{commit}']);
        if ($code !== 0) {
            throw new RuntimeException(sprintf('Git cannot read the last commit (HEAD) in "%s": %s%s', $this->projectDir, trim($error), $this->brokenLinkHint()));
        }
        [$code, $out, $error] = $this->git(['tag', '--merged', 'HEAD']);
        if ($code !== 0 || trim($out) !== '') {
            throw new RuntimeException(sprintf('Git cannot read the latest tag in "%s": %s', $this->projectDir, trim($code !== 0 ? $error : $describeError)));
        }

        return null;
    }

    /**
     * Whether the repository is a shallow clone, so that older commits and their tags may be missing.
     */
    public function isShallow(): bool
    {
        [$code, $out] = $this->git(['rev-parse', '--is-shallow-repository']);

        return $code === 0 && trim($out) === 'true';
    }

    /**
     * Migration versions of a directory in the working tree (relative to the project), sorted by name. Empty when the
     * directory does not exist.
     *
     * @throws RuntimeException when the directory cannot be read
     *
     * @return list<string>
     */
    public function current(string $path): array
    {
        $dir = $this->absolute($path);
        if (is_dir($dir)) {
            $files = @scandir($dir);
            if ($files === false) {
                throw new RuntimeException(sprintf('Cannot read the migrations directory "%s": check its permissions.', $dir));
            }

            return $this->versions($files);
        }
        // PHP also says "no such directory" for a broken link on the way, and when a parent cannot be entered.
        $parent = $dir;
        while ((!file_exists($parent) || $parent === $dir) && dirname($parent) !== $parent) {
            if (is_link($parent)) {
                throw new RuntimeException(sprintf('Cannot read the migrations directory "%s": "%s" is a symbolic link that does not lead to a readable directory.', $dir, $parent));
            }
            $parent = dirname($parent);
        }
        if (is_dir($parent) && !is_executable($parent)) {
            throw new RuntimeException(sprintf('Cannot read the migrations directory "%s": check the permissions of "%s".', $dir, $parent));
        }

        return [];
    }

    /**
     * Migration versions of a directory at a ref (top level of the directory only, like Doctrine's finder).
     *
     * Symbolic links can change after the ref, so a path is read where it led at the ref and where it leads now. A version
     * that the ref had only at the second place is left out when it sorts before the newest one of the first: for this
     * path it is new, and out of order. {@see everywhereAtRef()} has it.
     *
     * @throws RuntimeException when git fails (not a repository, unknown ref) or the directory is outside the repository
     *
     * @return list<string>
     */
    public function atRef(string $ref, string $path): array
    {
        [$now, $before] = $this->placesAtRef($ref, $path);
        $versions       = array_merge($now, ...$before);
        foreach ($before as $place) {
            $newest   = MigrationVersions::max($place);
            $versions = array_filter($versions, static fn (string $version): bool => $newest === null || strcmp($version, $newest) >= 0 || in_array($version, $place, true));
        }

        return $this->sorted($versions);
    }

    /**
     * Every migration version that the ref has at any of the places {@see atRef()} reads: none of them is a new file.
     *
     * @throws RuntimeException like {@see atRef()}
     *
     * @return list<string>
     */
    public function everywhereAtRef(string $ref, string $path): array
    {
        [$now, $before] = $this->placesAtRef($ref, $path);

        return $this->sorted(array_merge($now, ...$before));
    }

    /**
     * Absolute path of a project-relative directory.
     */
    public function absolute(string $path): string
    {
        return str_starts_with($path, '/') ? (rtrim($path, '/') ?: '/') : rtrim($this->projectDir, '/') . '/' . trim($path, '/');
    }

    /**
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function versions(array $files): array
    {
        $versions = [];
        foreach ($files as $file) {
            $version = MigrationVersions::versionOf($file);
            if ($version !== null) {
                $versions[] = $version;
            }
        }
        sort($versions);

        return $versions;
    }

    /**
     * @param array<string> $versions
     *
     * @return list<string>
     */
    private function sorted(array $versions): array
    {
        $versions = array_values(array_unique($versions));
        sort($versions);

        return $versions;
    }

    /**
     * Versions at the ref in the directory where the path leads now, and in the other ones where it led at the ref.
     *
     * @throws RuntimeException when git fails or the directory is outside the repository
     *
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function placesAtRef(string $ref, string $path): array
    {
        $this->assertSameRepositoryAsTheProject();
        [$code, , $error] = $this->git(['rev-parse', '--verify', '--quiet', $ref . '^{commit}']);
        if ($code !== 0) {
            throw new RuntimeException(sprintf('Unknown git ref "%s"%s.%s', $ref, trim($error) !== '' ? ': ' . trim($error) : '', $this->brokenLinkHint()));
        }
        // In a repository without working tree git fails; an old git (2.18) answers with nothing.
        [$code, $out, $error] = $this->git(['rev-parse', '--show-toplevel']);
        $root                 = $code === 0 && trim($out) !== '' ? realpath(rtrim($out, "\r\n")) : false;
        if ($root === false) {
            throw new RuntimeException(sprintf('Git cannot read the working tree in "%s": %s', $this->projectDir, trim($error) !== '' ? trim($error) : 'it has none (a bare repository?)'));
        }
        $root     = $this->normalize($root);
        $absolute = $this->withSlashes($this->absolute($path));
        $real     = $this->real($absolute);
        $now      = $this->inside($real, $root);
        if ($now === null) {
            throw new RuntimeException(sprintf('Cannot check the migrations directory "%s": %s "%s", outside the git repository "%s", so git has nothing to compare it with.', $path, $this->inside($this->normalize($absolute), $root) !== null ? 'it goes through a symbolic link to' : 'it is', $real, $root));
        }

        // `missing/../migrations` leads nowhere, whatever its text says.
        $places = $this->exists($absolute) || !$this->hasParentSegment($absolute) ? [$now] : [];
        // The project directory may be a link too: git itself starts at the real one.
        $starts  = [$absolute];
        $project = $this->withSlashes(rtrim($this->projectDir, '/'));
        if (str_starts_with($absolute, $project . '/')) {
            $starts[] = $this->real($project) . substr($absolute, strlen($project));
        }
        $before = [];
        foreach ($starts as $start) {
            $before[] = $this->whereItLedAtRef($ref, $start, $root, $path);
        }
        $before = array_diff(array_unique(array_filter($before, is_string(...))), $places);

        return [
            $places === [] ? [] : $this->versionsAt($ref, $now, $path),
            array_values(array_map(fn (string $directory): array => $this->versionsAt($ref, $directory, $path), $before)),
        ];
    }

    /**
     * Follows a path like the file system does, but with the symbolic links that the repository had at the ref. Outside
     * the repository, and for a name that the ref does not have, the links are the ones of the working tree.
     *
     * @param string $absolute path from the root of the file system
     * @param string $path the same directory as it was given, for the messages
     *
     * @return string|null path from the root of the repository; null when it led outside, or nowhere
     */
    private function whereItLedAtRef(string $ref, string $absolute, string $root, string $path): ?string
    {
        $current  = '';
        $segments = explode('/', $absolute);
        $links    = 0;
        $missing  = false;
        while ($segments !== []) {
            $segment = array_shift($segments);
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($missing) {
                    return null;
                }
                $current = $this->parent($current);
                continue;
            }
            // Only the first segment has no separator before it, on Windows ("C:").
            $next             = $current === '' && !str_starts_with($absolute, '/') ? $segment : $current . '/' . $segment;
            $directory        = $this->inside($next, $root);
            [$known, $target] = $directory === null || $directory === '' ? [false, null] : $this->linkAtRef($ref, $directory, $path);
            if (!$known) {
                $target  = is_link($next) ? (string) readlink($next) : null;
                $missing = $missing || ($target === null && !file_exists($next));
            }
            if ($target === null) {
                $current = $next;
                continue;
            }
            // Like the file system: too many links are a loop.
            if (++$links > 40) {
                return null;
            }
            $target   = $this->withSlashes($target);
            $current  = $this->isAbsolute($target) ? '' : $current;
            $segments = [...explode('/', $target), ...$segments];
        }

        return $this->inside($current, $root);
    }

    /**
     * @return array{0: bool, 1: string|null} whether the ref has this path, and the target when it is a symbolic link
     */
    private function linkAtRef(string $ref, string $file, string $path): array
    {
        $entry = $this->lsTree($ref, [$file], $path);
        if (preg_match('~^(\d+) \w+ ([0-9a-f]+)\t~', $entry, $match) !== 1) {
            return [false, null];
        }
        if ($match[1] !== '120000') {
            return [true, null];
        }
        [$code, $target, $error] = $this->git(['cat-file', 'blob', $match[2]]);
        if ($code !== 0) {
            throw new RuntimeException(sprintf('Git cannot read the symbolic link "%s" at "%s": %s', $file, $ref, trim($error)));
        }

        return [true, $target];
    }

    /**
     * @param string $directory path from the root of the repository
     *
     * @return list<string>
     */
    private function versionsAt(string $ref, string $directory, string $path): array
    {
        $names = preg_replace('~^[^\t]*\t~', '', explode("\0", $this->lsTree($ref, $directory === '' ? [] : [$directory . '/'], $path)));

        return $this->versions(array_map(basename(...), (array) $names));
    }

    /**
     * @param list<string> $files paths from the root of the repository
     * @param string $path the migrations directory as it was given, for the message
     */
    private function lsTree(string $ref, array $files, string $path): string
    {
        // -z: without it git quotes and escapes the names that are not plain ASCII. --literal-pathspecs and `--`: a name
        // may start with `:` or `-`.
        [$code, $out, $error] = $this->git(['--literal-pathspecs', 'ls-tree', '-z', '--full-tree', $ref, '--', ...$files]);
        if ($code !== 0) {
            throw new RuntimeException(sprintf('git ls-tree failed for "%s" at "%s": %s', $path, $ref, trim($error)));
        }

        return $out;
    }

    private function isAbsolute(string $path): bool
    {
        return preg_match('~^(/|[A-Za-z]:)~', $path) === 1;
    }

    private function withSlashes(string $path): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', $path);
    }

    private function parent(string $path): string
    {
        return substr($path, 0, (int) strrpos($path, '/'));
    }

    private function exists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    private function hasParentSegment(string $path): bool
    {
        return in_array('..', explode('/', $path), true);
    }

    /**
     * Real path (no symbolic link) of a directory; the part that does not exist is kept as it is written.
     */
    private function real(string $absolute): string
    {
        $dir = $absolute;
        while (($real = realpath($dir)) === false && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        return $this->normalize($real . '/' . substr($absolute, strlen($dir)));
    }

    /**
     * A path with `/` separators and without `.`, `..` and empty segments, from its text only.
     */
    private function normalize(string $path): string
    {
        $path     = $this->withSlashes($path);
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return (str_starts_with($path, '/') ? '/' : '') . implode('/', $segments);
    }

    /**
     * Path of `$directory` from `$root`, both normalized (empty for the root itself), or null when it is not inside.
     */
    private function inside(string $directory, string $root): ?string
    {
        $root = rtrim($root, '/') . '/';

        return str_starts_with($directory . '/', $root) ? substr($directory, strlen($root)) : null;
    }

    /**
     * Refuses GIT_DIR / GIT_WORK_TREE that make git look at another place than the project's own repository. Git sets
     * GIT_DIR for the hooks and `rebase --exec` of a linked worktree; without GIT_WORK_TREE it then takes the current
     * directory for the root, and nothing of the base is found.
     *
     * Both variables with a repository git would not find by itself are a deliberate setup, and accepted.
     *
     * @throws RuntimeException when they do not match
     */
    private function assertSameRepositoryAsTheProject(): void
    {
        $environment = getenv();
        if (!isset($environment['GIT_DIR']) && !isset($environment['GIT_WORK_TREE'])) {
            return;
        }
        $question     = ['rev-parse', '--show-toplevel', '--git-common-dir'];
        [$code, $out] = $this->git($question);
        $plain        = array_diff_key($environment, ['GIT_DIR' => '', 'GIT_WORK_TREE' => '']);
        // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout (console command / test helper only, like open())
        $process                = @proc_open(['git', '-C', $this->projectDir, ...$question], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $plain);
        [$plainCode, $plainOut] = $this->read($process, $pipes);
        if ($code !== 0 || $plainCode !== 0) {
            // Git cannot read one of them: the caller reports the first, and there is nothing to compare with the second.
            return;
        }
        [$root, $repository]           = $this->rootAndRepository($out);
        [$plainRoot, $plainRepository] = $this->rootAndRepository($plainOut);
        if ($repository !== $plainRepository && isset($environment['GIT_DIR'], $environment['GIT_WORK_TREE'])) {
            return;
        }
        if ($root !== $plainRoot || $repository !== $plainRepository) {
            throw new RuntimeException(sprintf('The environment variables GIT_DIR / GIT_WORK_TREE do not match the project "%s": with them git reads the repository "%s" with "%s" as its root, without them "%s" with "%s". If git set them (it sets GIT_DIR in the hooks of a linked worktree), unset them for this command: "env -u GIT_DIR -u GIT_WORK_TREE ...". If you set GIT_DIR on purpose for a separate repository, set both.', $this->projectDir, $repository, $root, $plainRepository, $plainRoot));
        }
    }

    /**
     * @param string $out output of `git rev-parse --show-toplevel --git-common-dir`
     *
     * @return array{0: string, 1: string}
     */
    private function rootAndRepository(string $out): array
    {
        [$root, $repository] = explode("\n", $out) + ['', ''];
        // Git may answer with a path relative to the project.
        $absolute = $this->isAbsolute($repository) ? $repository : $this->projectDir . '/' . $repository;

        return [$this->real($root), $this->real($absolute)];
    }

    /**
     * Explains a `.git` file (linked worktree, submodule) of the project or a parent directory whose target is missing,
     * typically because only the worktree is mounted in a container. Empty when that is not the case.
     */
    private function brokenLinkHint(): string
    {
        $dir = realpath($this->projectDir);
        while ($dir !== false && !file_exists($dir . '/.git')) {
            $dir = dirname($dir) === $dir ? false : dirname($dir);
        }
        $link = $dir !== false && is_file($dir . '/.git') ? (string) @file_get_contents($dir . '/.git') : '';
        if (!str_starts_with($link, 'gitdir: ')) {
            return '';
        }
        $target = rtrim(substr($link, strlen('gitdir: ')), "\r\n");
        // A relative target starts at the directory of the `.git` file.
        if (file_exists($this->isAbsolute($target) ? $target : $dir . '/' . $target)) {
            return '';
        }

        return sprintf(' Hint: "%s/.git" points to "%s", which does not exist. A linked worktree needs the main repository too: in a container, mount it as well, at the path the worktree expects.', $dir, $target);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function git(array $arguments): array
    {
        return $this->read($this->open($arguments, $pipes), $pipes);
    }

    /**
     * @param false|resource $process
     * @param array<int, resource>|null $pipes
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function read($process, ?array $pipes): array
    {
        if (!is_resource($process) || !isset($pipes[1], $pipes[2])) {
            return [127, '', 'git could not be started'];
        }
        $out   = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $code = proc_close($process);

        // Depending on the platform a missing binary is only seen here: exit code 127 and no output.
        return [$code, $out, $code === 127 && trim($error) === '' ? 'git could not be started' : $error];
    }

    /**
     * Starts `git` with the given argument list. Seam (see the class docblock): a PHPUnit double returns false here.
     *
     * @param list<string> $arguments
     * @param array<int, resource>|null $pipes
     *
     * @return false|resource
     */
    protected function open(array $arguments, ?array &$pipes)
    {
        // Silenced: a missing binary raises a warning, which a debug error handler would turn into an exception of its
        // own; the caller reports it instead.
        // Console command / test helper only (never in a request); git returns promptly on a local repository.
        // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout
        return @proc_open(['git', '-C', $this->projectDir, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    }
}
