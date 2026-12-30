<?php

declare(strict_types=1);

namespace Nowo\MigrationsKitBundle\Versions;

use RuntimeException;

use function array_filter;
use function array_map;
use function array_values;
use function dirname;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function is_dir;
use function is_file;
use function is_resource;
use function ltrim;
use function preg_match;
use function proc_close;
use function proc_open;
use function realpath;
use function rtrim;
use function scandir;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function substr;
use function trim;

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
     * Migration versions of a directory in the working tree (relative to the project), sorted by name.
     *
     * @return list<string>
     */
    public function current(string $path): array
    {
        $dir = $this->absolute($path);
        if (!is_dir($dir)) {
            return [];
        }

        return $this->versions(scandir($dir) ?: []);
    }

    /**
     * Migration versions of a directory at a ref (top level of the directory only, like Doctrine's finder).
     *
     * @throws RuntimeException when git fails (not a repository, unknown ref)
     *
     * @return list<string>
     */
    public function atRef(string $ref, string $path): array
    {
        [$code, , $error] = $this->git(['rev-parse', '--verify', '--quiet', $ref . '^{commit}']);
        if ($code !== 0) {
            throw new RuntimeException(sprintf('Unknown git ref "%s"%s.%s', $ref, trim($error) !== '' ? ': ' . trim($error) : '', $this->brokenLinkHint()));
        }
        $relative             = $this->relative($path);
        [$code, $out, $error] = $this->git(['ls-tree', '--name-only', $ref, $relative === '' ? '.' : $relative . '/']);
        if ($code !== 0) {
            throw new RuntimeException(sprintf('git ls-tree failed for "%s" at "%s": %s', $path, $ref, trim($error)));
        }

        return $this->versions(array_map(basename(...), array_values(array_filter(explode("\n", $out), static fn (string $line): bool => $line !== ''))));
    }

    /**
     * Absolute path of a project-relative directory.
     */
    public function absolute(string $path): string
    {
        return str_starts_with($path, '/') ? rtrim($path, '/') : rtrim($this->projectDir, '/') . '/' . trim($path, '/');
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

    private function relative(string $path): string
    {
        $absolute = $this->absolute($path);
        $root     = rtrim(str_replace('\\', '/', $this->projectDir), '/');

        return str_starts_with($absolute, $root . '/') ? ltrim(substr($absolute, strlen($root)), '/') : trim($path, '/');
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
