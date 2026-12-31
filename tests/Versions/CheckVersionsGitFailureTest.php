<?php

declare(strict_types=1);

namespace Nowo\MigrationsKitBundle\Tests\Versions;

use ErrorException;
use Nowo\MigrationsKitBundle\Command\CheckMigrationVersionsCommand;
use Nowo\MigrationsKitBundle\Test\MonotonicMigrationVersionsTrait;
use Nowo\MigrationsKitBundle\Versions\GitMigrationFiles;
use Nowo\MigrationsKitBundle\Versions\MonotonicVersionsChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function chdir;
use function chmod;
use function error_reporting;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function getenv;
use function implode;
use function mkdir;
use function preg_replace;
use function putenv;
use function realpath;
use function rename;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;
use function trim;
use function uniqid;

use const E_ALL;

/**
 * "No tag yet" (exit 0, or 3 with --strict) against "git cannot read the repository" (always exit 2), with real
 * repositories: a gate that takes the second for the first passes without having looked at anything.
 */
final class CheckVersionsGitFailureTest extends TestCase
{
    use MonotonicMigrationVersionsTrait;

    private const ENV = ['PATH', 'LANG', 'LANGUAGE', 'LC_ALL', 'GIT_CONFIG_GLOBAL', 'GIT_CONFIG_SYSTEM', 'GIT_DIR', 'GIT_WORK_TREE'];

    private string $root;

    /**
     * @var array<string, false|string>
     */
    private array $env = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $name) {
            $this->env[$name] = getenv($name);
        }
        $this->setEnv('GIT_DIR', false);
        $this->setEnv('GIT_WORK_TREE', false);
        $this->setEnv('GIT_CONFIG_GLOBAL', '/dev/null');
        $this->setEnv('GIT_CONFIG_SYSTEM', '/dev/null');
        $this->root = realpath(sys_get_temp_dir()) . '/nowo-mk-git-failure-' . uniqid();
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            $this->setEnv($name, $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testADirectoryWithoutRepositoryFails(): void
    {
        mkdir($this->root . '/plain/migrations', 0o777, true);

        // The text is git's own: translated, and with another case in old versions.
        $this->setEnv('LC_ALL', 'C');
        $message = $this->assertGitFailure($this->root . '/plain');
        self::assertStringContainsStringIgnoringCase('not a git repository', $message);
        self::assertStringNotContainsString('Hint', $message);
    }

    public function testAProjectDirectoryThatDoesNotExistFails(): void
    {
        self::assertStringNotContainsString('Hint', $this->assertGitFailure($this->root . '/missing'));
    }

    public function testARepositoryWithoutCommitsFails(): void
    {
        mkdir($this->root . '/repo');
        $this->git($this->root . '/repo', 'init -q');

        self::assertStringNotContainsString('Hint', $this->assertGitFailure($this->root . '/repo'));
    }

    public function testARepositoryOfAnotherOwnerFails(): void
    {
        // What git (2.35.2 or later) answers to every command there. An older git has no such check.
        $repo = $this->repository();
        $this->refuseTheOwner();

        self::assertStringContainsString('safe.directory', $this->assertGitFailure($repo));
    }

    public function testNoTagIsANote(): void
    {
        $display = $this->assertNothingToCompare($this->repository());

        self::assertStringNotContainsString('shallow', $display);
    }

    public function testATagThatIsNotReachableIsANote(): void
    {
        $repo = $this->repository();
        $this->git($repo, 'checkout -q -b other');
        $this->git($repo, 'commit -q --allow-empty -m other');
        $this->git($repo, 'tag v9.0.0');
        $this->git($repo, 'checkout -q -');

        $this->assertNothingToCompare($repo);
    }

    public function testAShallowCloneWithoutTagsSaysHowToFetchThem(): void
    {
        $repo = $this->repository();
        $this->git($repo, 'tag v1.0.0');
        $this->git($repo, 'commit -q --allow-empty -m second');
        $this->git($this->root, 'clone -q --depth=1 --no-tags ' . escapeshellarg('file://' . $repo) . ' shallow');
        $shallow = $this->root . '/shallow';

        self::assertStringContainsString('shallow clone, so the tags may be missing from the checkout: fetch them with "git fetch --unshallow --tags"', $this->assertNothingToCompare($shallow));

        // The advice works.
        $this->git($shallow, 'fetch -q --unshallow --tags');
        self::assertSame('v1.0.0', (new GitMigrationFiles($shallow))->latestTag());
        self::assertSame(Command::SUCCESS, $this->tester($shallow)->execute(['--strict' => true]));
    }

    /**
     * @return iterable<string, array{0: bool, 1: string}>
     */
    public static function brokenWorktrees(): iterable
    {
        yield 'absolute target' => [false, ''];
        yield 'absolute target, project in a subdirectory' => [false, '/app/project'];
        yield 'relative target' => [true, ''];
        yield 'relative target, project in a subdirectory' => [true, '/app/project'];
    }

    #[DataProvider('brokenWorktrees')]
    public function testAWorktreeWithoutItsMainRepositoryFailsWithAHint(bool $relative, string $project): void
    {
        [$worktree, $target] = $this->worktree($relative);
        @mkdir($worktree . $project . '/migrations', 0o777, true);
        self::assertSame('v1.0.0', (new GitMigrationFiles($worktree . $project))->latestTag(), 'The worktree is valid while its main repository is there.');
        rename($this->root . '/repo', $this->root . '/repo-away');

        $hint = sprintf('Hint: "%s/.git" points to "%s", which does not exist. A linked worktree needs the main repository too', $worktree, $target);
        self::assertStringContainsString($hint, $this->assertGitFailure($worktree . $project));

        // With --base the same repository is just as unreadable.
        foreach ([[], ['--strict' => true]] as $options) {
            $tester = $this->tester($worktree . $project);
            self::assertSame(CheckMigrationVersionsCommand::EXIT_MISCONFIGURED, $tester->execute(['--base' => 'v1.0.0'] + $options));
            self::assertStringContainsString('A linked worktree needs the main repository too', $this->text($tester));
        }
    }

    public function testAWorktreeWhoseMainRepositoryIsThereGetsNoHint(): void
    {
        [$worktree] = $this->worktree(true);
        $this->refuseTheOwner();

        self::assertStringNotContainsString('Hint', $this->assertGitFailure($worktree));
    }

    public function testAGitFileThatIsNotALinkGetsNoHint(): void
    {
        file_put_contents($this->root . '/.git', 'something else');

        self::assertStringNotContainsString('Hint', $this->assertGitFailure($this->root));
    }

    public function testGitNotInstalledFails(): void
    {
        $repo = $this->repository();
        mkdir($this->root . '/bin');
        $this->setEnv('PATH', $this->root . '/bin');
        // PHPUnit masks the warnings, which would make every one look silenced.
        // @phpstan-ignore frankenphp.worker.noErrorReportingMutation (PHPUnit test, restored in finally)
        $reporting = error_reporting(E_ALL);
        // A debug error handler turns every warning that is not silenced into an exception.
        // @phpstan-ignore frankenphp.worker.noSetErrorExceptionHandler (PHPUnit test, restored in finally)
        set_error_handler(static function (int $level, string $message): bool {
            if ((error_reporting() & $level) === 0) {
                return true;
            }

            throw new ErrorException($message);
        });
        try {
            $message = $this->assertGitFailure($repo);
        } finally {
            restore_error_handler();
            // @phpstan-ignore frankenphp.worker.noErrorReportingMutation (PHPUnit test: this restores it)
            error_reporting($reporting);
        }

        self::assertStringContainsString('git could not be started', $message);
    }

    public function testTheLanguageOfGitDoesNotMatter(): void
    {
        foreach (['LANG', 'LC_ALL'] as $name) {
            $this->setEnv($name, 'es_ES.UTF-8');
        }
        $this->setEnv('LANGUAGE', 'es');
        // The translations of git may not be installed: this git is the real one with every message replaced.
        $this->fakeGit('"$REAL" "$@" 2>/dev/null; code=$?; [ $code -eq 0 ] || echo "fatal: mensaje traducido" >&2; exit $code');
        mkdir($this->root . '/plain');

        self::assertStringContainsString('fatal: mensaje traducido', $this->assertGitFailure($this->root . '/plain'));
        $this->assertNothingToCompare($this->repository());
    }

    public function testAnOldGitWithoutWorkingTreeIsAFailure(): void
    {
        // An old git answers with nothing, and no error, in a repository without working tree.
        $repo = $this->repository();
        $this->git($repo, 'tag v1.0.0');
        $this->fakeGit('[ "$4" = --show-toplevel ] && exit 0; exec "$REAL" "$@"');
        $tester = $this->tester($repo);

        self::assertSame(CheckMigrationVersionsCommand::EXIT_MISCONFIGURED, $tester->execute([]));
        self::assertStringContainsString('Git cannot read the working tree in', $this->text($tester));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('Git cannot read the working tree in "%s": it has none (a bare repository?)', $repo));
        self::assertMigrationVersionsAreMonotonic($repo);
    }

    public function testGitAlwaysGetsAnAbsoluteDirectory(): void
    {
        // A child process does not follow chdir() with a thread-safe PHP.
        $repo = $this->repository();
        $this->git($repo, 'tag v1.0.0');
        $this->fakeGit('case "$2" in /*) exec "$REAL" "$@" ;; esac; echo "relative: $2" >&2; exit 128');
        $this->setGitEnvironment('%s/repo/.git', '%s/repo');
        file_put_contents($repo . '/migrations/Version20261031000000.php', "<?php\n");
        $previous = (string) getcwd();
        /* @phpstan-ignore-next-line frankenphp.worker.noChdir (PHPUnit test: a relative project directory depends on the current one; restored in finally) */
        chdir($repo . '/migrations');
        try {
            $tester = $this->tester('..');
            self::assertSame(Command::FAILURE, $tester->execute([]), $tester->getDisplay());
        } finally {
            /* @phpstan-ignore-next-line frankenphp.worker.noChdir (PHPUnit test: a relative project directory depends on the current one; restored in finally) */
            chdir($previous);
        }
    }

    public function testARelativeProjectWithoutACurrentDirectoryFails(): void
    {
        mkdir($this->root . '/gone');
        $previous = (string) getcwd();
        /* @phpstan-ignore-next-line frankenphp.worker.noChdir (PHPUnit test: a relative project directory depends on the current one; restored in finally) */
        chdir($this->root . '/gone');
        try {
            exec('rmdir ' . escapeshellarg($this->root . '/gone'));
            self::assertSame(CheckMigrationVersionsCommand::EXIT_MISCONFIGURED, $this->tester('app')->execute([]));
        } finally {
            /* @phpstan-ignore-next-line frankenphp.worker.noChdir (PHPUnit test: a relative project directory depends on the current one; restored in finally) */
            chdir($previous);
        }
    }

    public function testDescribeThatFailsWithAReachableTagIsAFailure(): void
    {
        $repo = $this->repository();
        $this->git($repo, 'tag v1.0.0');
        $this->fakeGit('[ "$3" = describe ] && { echo "fatal: describe is broken" >&2; exit 128; }; exec "$REAL" "$@"');

        self::assertStringContainsString('fatal: describe is broken', $this->assertGitFailure($repo, 'the latest tag'));
    }

    public function testTagsThatCannotBeListedAreAFailure(): void
    {
        $repo = $this->repository();
        $this->fakeGit('[ "$3" = tag ] && { echo "fatal: tag is broken" >&2; exit 128; }; exec "$REAL" "$@"');

        self::assertStringContainsString('fatal: tag is broken', $this->assertGitFailure($repo, 'the latest tag'));
    }

    /**
     * @return iterable<string, array{0: false|string, 1: false|string}> GIT_DIR and GIT_WORK_TREE (%s = the test directory)
     */
    public static function environmentsThatDoNotMatch(): iterable
    {
        yield 'GIT_DIR of the linked worktree, as in its hooks' => ['%s/repo/.git/worktrees/linked', false];
        yield 'GIT_WORK_TREE is the project' => [false, '%s/linked/app'];
        yield 'both, GIT_WORK_TREE is the project' => ['%s/repo/.git/worktrees/linked', '%s/linked/app'];
        yield 'GIT_DIR of another repository' => ['%s/other/.git', false];
    }

    #[DataProvider('environmentsThatDoNotMatch')]
    public function testAGitEnvironmentThatDoesNotMatchTheProjectFails(string|false $gitDir, string|false $workTree): void
    {
        $project = $this->projectInAWorktree();
        self::assertSame(Command::FAILURE, $this->tester($project)->execute([]), 'Compared without the variables.');
        mkdir($this->root . '/other');
        $this->git($this->root . '/other', 'init -q');
        $this->git($this->root . '/other', '-c user.name=Dev -c user.email=dev@example.com commit -q --allow-empty -m other');
        $this->setGitEnvironment($gitDir, $workTree);

        foreach ([[], ['--strict' => true], ['--base' => 'HEAD']] as $options) {
            $tester = $this->tester($project);
            self::assertSame(CheckMigrationVersionsCommand::EXIT_MISCONFIGURED, $tester->execute($options), $tester->getDisplay());
            self::assertStringContainsString('GIT_DIR / GIT_WORK_TREE do not match the project', $this->text($tester));
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('GIT_DIR / GIT_WORK_TREE do not match the project "%s"', $project));
        self::assertMigrationVersionsAreMonotonic($project);
    }

    public function testAGitEnvironmentThatMatchesTheProjectIsAccepted(): void
    {
        $project = $this->projectInAWorktree();

        $this->setGitEnvironment('%s/repo/.git/worktrees/linked', '%s/linked');
        self::assertSame(Command::FAILURE, $this->tester($project)->execute([]));
        // GIT_DIR alone is right when the project is the root.
        $this->setGitEnvironment('%s/repo/.git/worktrees/linked', false);
        self::assertSame(Command::FAILURE, $this->tester($this->root . '/linked')->execute(['--path' => ['app/migrations']]));
    }

    public function testADeliberateGitEnvironmentIsAccepted(): void
    {
        $repo = $this->repository();
        file_put_contents($repo . '/migrations/Version20991120170000.php', "<?php\n");
        $this->git($repo, 'add -A');
        $this->git($repo, 'commit -q -m second');
        $this->git($repo, 'tag v1.0.0');
        file_put_contents($repo . '/migrations/Version20261105090000.php', "<?php\n");
        // The working tree has no `.git`; then it is also inside an unrelated repository.
        rename($repo . '/.git', $this->root . '/separate.git');
        $this->setGitEnvironment('%s/separate.git', '%s/repo');
        self::assertSame(Command::FAILURE, $this->tester($repo)->execute([]));

        $this->setGitEnvironment(false, false);
        $this->git($this->root, 'init -q');
        $this->setGitEnvironment('%s/separate.git', '%s/repo');
        self::assertSame(Command::FAILURE, $this->tester($repo)->execute([]));

        // GIT_DIR alone would name another repository with the same root: both are needed.
        $this->setGitEnvironment('%s/separate.git', false);
        $tester = $this->tester($repo);
        self::assertSame(CheckMigrationVersionsCommand::EXIT_MISCONFIGURED, $tester->execute([]));
        self::assertStringContainsString('If you set GIT_DIR on purpose for a separate repository, set both.', $this->text($tester));

        // Variables that git cannot use are still reported with its message.
        $this->setGitEnvironment('%s/nowhere.git', '%s/repo');
        $this->assertGitFailure($repo);
    }

    /**
     * The command exits 2 with and without --strict and --fix, and the PHPUnit helper ends in error.
     *
     * @return string the message
     */
    private function assertGitFailure(string $project, string $what = 'the last commit (HEAD)'): string
    {
        $expected = sprintf('Git cannot read %s in "%s": ', $what, $project);
        foreach ([[], ['--strict' => true], ['--fix' => true]] as $options) {
            $tester = $this->tester($project);
            self::assertSame(CheckMigrationVersionsCommand::EXIT_MISCONFIGURED, $tester->execute($options), $tester->getDisplay());
            self::assertStringContainsString('Git cannot read ' . $what, $this->text($tester));
        }

        $message = null;
        try {
            self::assertMigrationVersionsAreMonotonic($project);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        self::assertNotNull($message, 'The helper must not pass.');
        self::assertStringStartsWith($expected, $message);
        self::assertNotSame(trim($expected), trim($message), 'The message says why.');

        return $message;
    }

    /**
     * @return string the output of the command
     */
    private function assertNothingToCompare(string $project): string
    {
        $tester = $this->tester($project);
        self::assertSame(CheckMigrationVersionsCommand::EXIT_NOTHING_CHECKED, $tester->execute(['--strict' => true]), $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        self::assertMigrationVersionsAreMonotonic($project);
        self::assertStringContainsString('No base ref (no tag yet and no --base): nothing to compare.', $this->text($tester));

        return $this->text($tester);
    }

    /**
     * A repository with one commit and no tag.
     */
    private function repository(): string
    {
        $repo = $this->root . '/repo';
        mkdir($repo . '/migrations', 0o777, true);
        file_put_contents($repo . '/migrations/Version20261101000000.php', "<?php\n");
        $this->git($repo, 'init -q');
        $this->git($repo, 'config user.email dev@example.com');
        $this->git($repo, 'config user.name Dev');
        $this->git($repo, 'config commit.gpgsign false');
        $this->git($repo, 'add -A');
        $this->git($repo, 'commit -q -m first');

        return $repo;
    }

    /**
     * A linked worktree of a repository with the tag v1.0.0.
     *
     * @return array{0: string, 1: string} its directory and the target written in its `.git` file
     */
    private function worktree(bool $relative): array
    {
        $repo = $this->repository();
        $this->git($repo, 'tag v1.0.0');
        $this->git($repo, 'worktree add -b linked ../linked');
        $file   = $this->root . '/linked/.git';
        $target = $repo . '/.git/worktrees/linked';
        self::assertSame('gitdir: ' . $target, trim((string) file_get_contents($file)));
        if ($relative) {
            $target = '../repo/.git/worktrees/linked';
            file_put_contents($file, 'gitdir: ' . $target . "\n");
        }

        return [$this->root . '/linked', $target];
    }

    /**
     * The subdirectory `app` of a linked worktree, with a migration that is out of order since v1.0.0.
     */
    private function projectInAWorktree(): string
    {
        $repo = $this->repository();
        mkdir($repo . '/app/migrations', 0o777, true);
        file_put_contents($repo . '/app/migrations/Version20991120170000.php', "<?php\n");
        $this->git($repo, 'add -A');
        $this->git($repo, 'commit -q -m second');
        $this->git($repo, 'tag v1.0.0');
        $this->git($repo, 'worktree add -b linked ../linked');
        file_put_contents($this->root . '/linked/app/migrations/Version20261105090000.php', "<?php\n");

        return $this->root . '/linked/app';
    }

    private function setGitEnvironment(string|false $gitDir, string|false $workTree): void
    {
        $this->setEnv('GIT_DIR', $gitDir === false ? false : str_replace('%s', $this->root, $gitDir));
        $this->setEnv('GIT_WORK_TREE', $workTree === false ? false : str_replace('%s', $this->root, $workTree));
    }

    private function refuseTheOwner(): void
    {
        $this->fakeGit('echo "fatal: detected dubious ownership in repository" >&2; echo "To add an exception for this directory, call: git config --global --add safe.directory ..." >&2; exit 128');
    }

    /**
     * Puts a script named `git` first in the PATH; `$REAL` is the real git.
     */
    private function fakeGit(string $script): void
    {
        $real = trim((string) exec('command -v git'));
        mkdir($this->root . '/bin');
        file_put_contents($this->root . '/bin/git', "#!/bin/sh\nREAL=" . escapeshellarg($real) . "\n" . $script . "\n");
        chmod($this->root . '/bin/git', 0o755);
        $this->setEnv('PATH', $this->root . '/bin:' . getenv('PATH'));
    }

    /**
     * @param false|string $value false removes the variable
     */
    private function setEnv(string $name, false|string $value): void
    {
        // @phpstan-ignore frankenphp.classic.noPutenv (PHPUnit test: git reads its environment; restored in tearDown)
        putenv($value === false ? $name : $name . '=' . $value);
    }

    private function tester(string $project): CommandTester
    {
        return new CommandTester(new CheckMigrationVersionsCommand(new MonotonicVersionsChecker(new GitMigrationFiles($project))));
    }

    /**
     * The output on one line: the console wraps long messages.
     */
    private function text(CommandTester $tester): string
    {
        return trim((string) preg_replace('/[\s!]+/', ' ', $tester->getDisplay()));
    }

    private function git(string $dir, string $arguments): void
    {
        exec(sprintf('git -C %s %s 2>&1', escapeshellarg($dir), $arguments), $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }
}
