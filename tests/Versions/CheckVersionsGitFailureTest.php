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

use function chmod;
use function error_reporting;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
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
use function sys_get_temp_dir;
use function trim;
use function uniqid;

/**
 * "No tag yet" (exit 0, or 3 with --strict) against "git cannot read the repository" (always exit 2), with real
 * repositories: a gate that takes the second for the first passes without having looked at anything.
 */
final class CheckVersionsGitFailureTest extends TestCase
{
    use MonotonicMigrationVersionsTrait;

    private const ENV = ['PATH', 'LANG', 'LANGUAGE', 'LC_ALL', 'GIT_CONFIG_GLOBAL', 'GIT_CONFIG_SYSTEM', 'GIT_TEST_ASSUME_DIFFERENT_OWNER'];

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

        $message = $this->assertGitFailure($this->root . '/plain');
        self::assertStringContainsString('not a git repository', $message);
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
        $repo = $this->repository();
        $this->setEnv('GIT_TEST_ASSUME_DIFFERENT_OWNER', '1');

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
        $this->setEnv('GIT_TEST_ASSUME_DIFFERENT_OWNER', '1');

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
        $this->git($repo, 'worktree add -q -b linked ../linked');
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
