<?php

declare(strict_types=1);

namespace Nowo\MigrationsKitBundle\Versions;

use RuntimeException;

use function array_unique;
use function array_values;
use function basename;
use function dirname;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function is_dir;
use function is_executable;
use function is_file;
use function is_link;
use function is_resource;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_open;
use function realpath;
use function rtrim;
use function scandir;
use function sort;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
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
    public function __construct(
        private string $projectDir,
    ) {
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
        if (is_link($dir)) {
            throw new RuntimeException(sprintf('Cannot read the migrations directory "%s": it is a symbolic link that does not lead to a readable directory.', $dir));
        }
        // PHP also says "no such directory" when a parent directory cannot be entered.
        $parent = dirname($dir);
        while (!file_exists($parent) && dirname($parent) !== $parent) {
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
     * A path that goes through a symbolic link is read both where it leads now and where it is written: the ref may
     * have either one.
     *
     * @throws RuntimeException when git fails (not a repository, unknown ref) or the directory is outside the repository
     *
     * @return list<string>
     */
    public function atRef(string $ref, string $path): array
    {
        [$code, , $error] = $this->git(['rev-parse', '--verify', '--quiet', $ref . '^{commit}']);
        if ($code !== 0) {
            throw new RuntimeException(sprintf('Unknown git ref "%s"%s.%s', $ref, trim($error) !== '' ? ': ' . trim($error) : '', $this->brokenLinkHint()));
        }
        $names = [];
        foreach ($this->pathsInRepository($path) as $directory) {
            // -z: without it git quotes and escapes the names that are not plain ASCII.
            [$code, $out, $error] = $this->git(['ls-tree', '-z', '--name-only', '--full-tree', $ref, ...($directory === '' ? [] : [$directory . '/'])]);
            if ($code !== 0) {
                throw new RuntimeException(sprintf('git ls-tree failed for "%s" at "%s": %s', $path, $ref, trim($error)));
            }
            foreach (explode("\0", $out) as $name) {
                $names[] = basename($name);
            }
        }

        return $this->versions(array_values(array_unique($names)));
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
     * Paths of a directory from the root of the repository: where it really is, and where it is written when a symbolic
     * link makes that a different place.
     *
     * @throws RuntimeException when the directory is outside the repository
     *
     * @return non-empty-list<string>
     */
    private function pathsInRepository(string $path): array
    {
        [$code, $out, $error] = $this->git(['rev-parse', '--show-toplevel']);
        $root                 = $code === 0 ? realpath(rtrim($out, "\r\n")) : false;
        if ($root === false) {
            throw new RuntimeException(sprintf('Git cannot read the working tree in "%s": %s', $this->projectDir, trim($error)));
        }
        $real     = $this->real($this->absolute($path));
        $resolved = $this->inside($real, $root);
        $written  = $this->inside($this->written($path), $root);
        if ($resolved === null) {
            throw new RuntimeException(sprintf('Cannot check the migrations directory "%s": %s "%s", outside the git repository "%s", so git has nothing to compare it with.', $path, $written !== null ? 'it goes through a symbolic link to' : 'it is', $real, $root));
        }

        return $written === null || $written === $resolved ? [$resolved] : [$resolved, $written];
    }

    /**
     * Real path (no symbolic link, no `..`) of a directory; the part that does not exist is kept as it is written.
     */
    private function real(string $absolute): string
    {
        $dir = $absolute;
        while (($real = realpath($dir)) === false && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        return rtrim((string) $real, '/\\') . substr($absolute, strlen(rtrim($dir, '/')));
    }

    /**
     * Absolute path of a directory without resolving the symbolic links below the project directory.
     */
    private function written(string $path): string
    {
        $absolute = $this->absolute($path);
        if (str_contains($absolute . '/', '/../')) {
            // What `..` means depends on the links before it: only the real path is certain.
            return $this->real($absolute);
        }
        $project = rtrim($this->projectDir, '/');
        $below   = str_starts_with($absolute, $project . '/') ? substr($absolute, strlen($project)) : null;

        return $below === null ? $absolute : $this->real($project) . preg_replace('~/(\./)+~', '/', $below);
    }

    /**
     * Path of `$directory` from `$root` (empty for the root itself), or null when it is not inside.
     */
    private function inside(string $directory, string $root): ?string
    {
        $directory = str_replace(DIRECTORY_SEPARATOR, '/', $directory) . '/';
        $root      = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $root), '/') . '/';

        return str_starts_with($directory, $root) ? rtrim(substr($directory, strlen($root)), '/') : null;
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
        if (file_exists(preg_match('~^(/|[A-Za-z]:)~', $target) === 1 ? $target : $dir . '/' . $target)) {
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
        $process = $this->open($arguments, $pipes);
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
