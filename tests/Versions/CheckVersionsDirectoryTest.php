<?php

declare(strict_types=1);

namespace Nowo\MigrationsKitBundle\Tests\Versions;

use Nowo\MigrationsKitBundle\Command\CheckMigrationVersionsCommand;
use Nowo\MigrationsKitBundle\Test\MonotonicMigrationVersionsTrait;
use Nowo\MigrationsKitBundle\Versions\GitMigrationFiles;
use Nowo\MigrationsKitBundle\Versions\MonotonicVersionsChecker;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function chmod;
use function clearstatcache;
use function escapeshellarg;
use function exec;
use function file_put_contents;
use function implode;
use function is_dir;
use function is_file;
use function is_readable;
use function mkdir;
use function preg_replace;
use function realpath;
use function rename;
use function rtrim;
use function sprintf;
use function str_replace;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Where the migrations directory is must not decide whether it is compared: every case here passed ("all after
 * (none)" or "0 migration(s) added") without looking at the migrations of the base.
 *
 * The repository is `<root>/repo` and the project its subdirectory `app`. OLD sorts before RELEASED.
 */
final class CheckVersionsDirectoryTest extends TestCase
{
    use MonotonicMigrationVersionsTrait;

    private const RELEASED = 'Version20991120170000';

    private const OLD = 'Version20261105090000';

    private string $root;

    private string $app;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/nowo-mk-directory-' . uniqid();
        $this->app  = $this->root . '/repo/app';
        mkdir($this->app, 0o777, true);
        $this->git('init -q');
        $this->git('config user.email dev@example.com');
        $this->git('config user.name Dev');
        $this->git('config commit.gpgsign false');
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwX ' . escapeshellarg($this->root) . '; rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}> directory from the repository, `--path` (%s = the repository)
     */
    public static function comparable(): iterable
    {
        yield 'relative' => ['app/migrations', 'migrations'];
        yield 'relative with dots' => ['app/migrations', './migrations/'];
        yield 'non-ASCII' => ['app/migraciónes ñ/日本', 'migraciónes ñ/日本'];
        yield 'absolute' => ['app/migrations', '%s/app/migrations'];
        yield 'absolute, non-ASCII' => ['app/migraciónes', '%s/app/migraciónes'];
        yield 'absolute, inside the repository but outside the project' => ['shared/migrations', '%s/shared/migrations'];
        yield 'relative, outside the project' => ['shared/migrations', '../shared/migrations'];
        yield 'relative, up and down again' => ['app/migrations', '../app/./migrations'];
        yield 'relative, outside the project and back' => ['shared/migrations', 'src/../../shared//migrations'];
        yield 'absolute with dots' => ['shared/migrations', '%s/app/../shared/migrations'];
        yield 'a name that git reads as a pattern' => ['app/:migs', ':migs'];
        yield 'a name that git reads as a pattern, at the root' => [':(top)migs', '../:(top)migs'];
        yield 'a name that git reads as an option' => ['app/-migs', '-migs'];
        yield 'a name that git reads as an option, at the root' => ['--migs', '../--migs'];
        yield 'a name with wildcards' => ['app/mig[r]*', 'mig[r]*'];
        yield 'the project itself' => ['app', '.'];
        yield 'the root of the repository' => ['', '%s'];
    }

    #[DataProvider('comparable')]
    public function testTheMigrationsOfTheBaseAreFound(string $directory, string $path): void
    {
        $directory = rtrim($this->root . '/repo/' . $directory, '/');
        $path      = str_replace('%s', $this->root . '/repo', $path);
        mkdir($this->app . '/src');
        $this->migration($directory, self::RELEASED);
        $this->release();

        $this->assertCompared($directory, $path);
    }

    /**
     * Every way to write a directory that was at the base and is now reached through a link.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string}> what is moved to `db` and replaced by a link (from the
     *                                                                  repository), the migrations directory in it, `--path`
     */
    public static function replacedByALink(): iterable
    {
        yield 'in the project' => ['app/migrations', '', 'migrations'];
        yield 'in the project, with dots' => ['app/migrations', '', './src/.././migrations/'];
        yield 'in the project, up and down again' => ['app/migrations', '', '../app/migrations'];
        yield 'in the project, absolute' => ['app/migrations', '', '%s/app/migrations'];
        yield 'in the project, through a link outside' => ['app/migrations', '', '%s/../alias/app/migrations'];
        yield 'outside the project' => ['migrations', '', '../migrations'];
        yield 'outside the project, down and up' => ['migrations', '', 'src/../../migrations'];
        yield 'outside the project, from its own directory' => ['migrations', '', '../app/../migrations'];
        yield 'outside the project, absolute' => ['migrations', '', '%s/migrations'];
        yield 'outside the project, absolute with dots' => ['migrations', '', '%s/app/../migrations'];
        yield 'in the project, out of the repository and back' => ['app/migrations', '', '../../alias/app/migrations'];
        yield 'in the project, through a link in the repository' => ['app/migrations', '', '%s/current/migrations'];
        yield 'outside the project, through a link and up' => ['migrations', '', '%s/current/../migrations'];
        yield 'outside the project, through a link outside' => ['migrations', '', '%s/../alias/migrations'];
        yield 'a parent is the link' => ['shared', '/migrations', '../shared/migrations'];
        yield 'a parent is the link, absolute' => ['shared', '/migrations', '%s/shared/migrations'];
        yield 'a parent in the project is the link' => ['app/var', '/migrations', 'var/migrations'];
    }

    #[DataProvider('replacedByALink')]
    public function testADirectoryReplacedByALinkIsComparedHoweverItIsWritten(string $moved, string $below, string $path): void
    {
        $repo = $this->root . '/repo';
        $path = str_replace('%s', $repo, $path);
        symlink($repo, $this->root . '/alias');
        mkdir($this->app . '/src');
        file_put_contents($this->app . '/src/keep', '');
        // The project itself may be reached through a link too, outside the repository or in it.
        symlink('app', $repo . '/current');
        $this->migration($repo . '/' . $moved . $below, self::RELEASED);
        $this->release();
        rename($repo . '/' . $moved, $repo . '/db');
        symlink($repo . '/db', $repo . '/' . $moved);

        $this->assertCompared($repo . '/db' . $below, $path);
        foreach ([$this->root . '/alias/app', $repo . '/current'] as $project) {
            $this->app = $project;
            $this->assertCompared($repo . '/db' . $below, $path);
        }

        $this->migration($repo . '/db' . $below, self::OLD);
        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--path' => [$path], '--fix' => true]));
        self::assertTrue(is_file($repo . '/db' . $below . '/Version20991120170001.php'));
        self::assertFalse(is_file($repo . '/db' . $below . '/' . self::OLD . '.php'));
    }

    public function testADirectoryMergedIntoANewerOneIsComparedWithBoth(): void
    {
        $this->mergedInto('Version20991130000000');
        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $tester->execute(['--strict' => true]), $tester->getDisplay());

        // After the newest of the first place, before the newest of the second.
        $this->migration($this->app . '/db', 'Version20991125000000');
        self::assertSame(Command::FAILURE, $this->tester()->execute([]));
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('migrations: Version20991125000000 sort(s) before Version20991130000000');
        self::assertMigrationVersionsAreMonotonic($this->app);
    }

    public function testADirectoryMergedIntoAnOlderOneIsComparedWithWhatItWas(): void
    {
        // OLD was at the base, but not in "migrations": for this path it is a new migration.
        $this->mergedInto(self::OLD);

        self::assertSame(Command::FAILURE, $this->tester()->execute([]));
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('migrations: ' . self::OLD . ' sort(s) before ' . self::RELEASED);
        self::assertMigrationVersionsAreMonotonic($this->app);
    }

    public function testASymbolicLinkIsComparedWithTheRealDirectory(): void
    {
        $this->migration($this->root . '/repo/db', self::RELEASED);
        symlink('../db', $this->app . '/migrations');
        $this->release();

        $this->assertCompared($this->root . '/repo/db', 'migrations');
        $this->assertCompared($this->root . '/repo/db', $this->app . '/migrations');
    }

    public function testADirectoryReplacedByASymbolicLinkIsComparedWithWhatItWas(): void
    {
        $this->migration($this->app . '/migrations', self::RELEASED);
        $this->release();
        rename($this->app . '/migrations', $this->root . '/repo/db');
        symlink('../db', $this->app . '/migrations');

        $this->assertCompared($this->root . '/repo/db', './migrations');
    }

    public function testAProjectReachedThroughASymbolicLinkIsCompared(): void
    {
        $this->migration($this->app . '/migrations', self::RELEASED);
        $this->release();
        symlink($this->app, $this->root . '/current');

        $this->app = $this->root . '/current';
        $this->assertCompared($this->root . '/repo/app/migrations', 'migrations');
        $this->assertCompared($this->root . '/repo/app/migrations', $this->app . '/migrations');
    }

    public function testFixWorksThroughASymbolicLink(): void
    {
        $this->migration($this->root . '/repo/db', self::RELEASED);
        symlink('../db', $this->app . '/migrations');
        $this->release();
        $this->migration($this->root . '/repo/db', self::OLD);

        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--fix' => true]));
        self::assertTrue(is_file($this->root . '/repo/db/Version20991120170001.php'));
        self::assertFalse(is_file($this->root . '/repo/db/' . self::OLD . '.php'));
    }

    public function testADirectoryOutsideTheRepositoryFails(): void
    {
        $this->release();
        $this->migration($this->root . '/repo-other', self::RELEASED);
        $reason = sprintf('it is "%s/repo-other", outside the git repository "%s/repo"', $this->root, $this->root);

        $this->assertNotComparable($this->root . '/repo-other', $reason);
        $this->assertNotComparable('../../repo-other', $reason);
        $this->assertNotComparable('/', 'it is "/", outside the git repository');
        $this->assertNotComparable($this->root . '/nowhere/migrations', 'it is "' . $this->root . '/nowhere/migrations", outside the git repository');
    }

    public function testASymbolicLinkThatLeadsOutsideTheRepositoryFails(): void
    {
        $this->migration($this->root . '/other', self::RELEASED);
        symlink($this->root . '/other', $this->app . '/migrations');
        $this->release();

        $this->assertNotComparable('migrations', sprintf('it goes through a symbolic link to "%s/other", outside the git repository', $this->root));
    }

    public function testABrokenSymbolicLinkFails(): void
    {
        symlink('../nowhere', $this->app . '/migrations');
        $this->release();

        $this->assertNotComparable('migrations', sprintf('"%s/migrations" is a symbolic link that does not lead to a readable directory', $this->app));
    }

    public function testAParentThatIsABrokenOrLoopingLinkFails(): void
    {
        symlink('nowhere', $this->app . '/broken');
        symlink('loop', $this->app . '/loop');
        $this->release();

        foreach (['broken', 'loop'] as $link) {
            foreach (['/migrations', '/some/migrations', '/../migrations'] as $below) {
                $this->assertNotComparable($link . $below, sprintf('"%s/%s" is a symbolic link that does not lead to a readable directory', $this->app, $link));
            }
        }
    }

    public function testAnEmptyListOfDirectoriesFails(): void
    {
        $this->migration($this->app . '/migrations', self::RELEASED);
        $this->release();

        foreach ([[], ['--strict' => true], ['--fix' => true]] as $options) {
            $tester = new CommandTester(new CheckMigrationVersionsCommand(new MonotonicVersionsChecker(new GitMigrationFiles($this->app), [])));
            self::assertSame(CheckMigrationVersionsCommand::EXIT_MISCONFIGURED, $tester->execute($options));
            self::assertStringContainsString('There is no migrations directory to check', $this->text($tester));
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('There is no migrations directory to check');
        self::assertMigrationVersionsAreMonotonic($this->app, []);
    }

    public function testADirectoryThatCannotBeReadFails(): void
    {
        $this->migration($this->app . '/db/migrations', self::RELEASED);
        $this->release();
        $this->migration($this->app . '/db/migrations', self::OLD);

        chmod($this->app . '/db/migrations', 0o000);
        if (is_readable($this->app . '/db/migrations')) {
            self::markTestSkipped('Running as a user that can read every directory (root).');
        }
        $this->assertNotComparable('db/migrations', sprintf('Cannot read the migrations directory "%s/db/migrations"', $this->app));

        chmod($this->app . '/db/migrations', 0o755);
        chmod($this->app . '/db', 0o000);
        clearstatcache();
        $this->assertNotComparable('db/migrations', sprintf('check the permissions of "%s/db"', $this->app));
    }

    public function testAMissingDirectoryThatHasMigrationsAtTheBaseFails(): void
    {
        $this->migration($this->app . '/migrations', self::RELEASED);
        $this->release();
        rename($this->app . '/migrations', $this->app . '/moved');

        $this->assertNotComparable('migrations', 'does not exist, but it holds 1 migration(s) at v1.0.0');
        // The way out: the new path, alone.
        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--path' => ['moved'], '--strict' => true]));
        self::assertMigrationVersionsAreMonotonic($this->app, ['moved']);
    }

    public function testAnEmptiedDirectoryIsNotMissing(): void
    {
        $this->migration($this->app . '/migrations', self::RELEASED);
        $this->release();
        exec('rm ' . escapeshellarg($this->app . '/migrations/' . self::RELEASED . '.php'));

        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--strict' => true]));
    }

    public function testAMisspeltPathIsStillEmpty(): void
    {
        $this->migration($this->app . '/migrations', self::RELEASED);
        $this->release();

        foreach (['migration', 'no/such/directory', $this->app . '/migration'] as $path) {
            self::assertSame(Command::SUCCESS, $this->tester()->execute(['--path' => [$path]]));
            $tester = $this->tester();
            self::assertSame(CheckMigrationVersionsCommand::EXIT_NOTHING_CHECKED, $tester->execute(['--path' => [$path], '--strict' => true]));
            self::assertStringContainsString('EMPTY', $tester->getDisplay());
            self::assertMigrationVersionsAreMonotonic($this->app, [$path]);
        }
    }

    public function testARepositoryWithoutWorkingTreeFails(): void
    {
        $this->release();
        $this->git('clone -q --bare . ../bare.git');
        $this->app = $this->root . '/bare.git';

        $this->assertNotComparable('migrations', sprintf('Git cannot read the working tree in "%s"', $this->app));
    }

    /**
     * Passes as released, and an out-of-order migration in `$directory` fails the command (1) and the PHPUnit helper.
     */
    private function assertCompared(string $directory, string $path): void
    {
        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $tester->execute(['--path' => [$path], '--strict' => true]), $tester->getDisplay());
        self::assertStringContainsString('0 migration(s) added since v1.0.0, all after ' . self::RELEASED, $this->text($tester));
        self::assertMigrationVersionsAreMonotonic($this->app, [$path]);

        $this->migration($directory, self::OLD);
        foreach ([[], ['--strict' => true], ['--base' => 'v1.0.0']] as $options) {
            $tester = $this->tester();
            self::assertSame(Command::FAILURE, $tester->execute(['--path' => [$path]] + $options), $tester->getDisplay());
        }
        $message = null;
        try {
            self::assertMigrationVersionsAreMonotonic($this->app, [$path]);
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
        }
        self::assertStringContainsString(self::OLD . ' sort(s) before ' . self::RELEASED, (string) $message);
        exec('rm ' . escapeshellarg($directory . '/' . self::OLD . '.php'));
    }

    /**
     * The command exits 2 with the reason, and the PHPUnit helper ends in error with it.
     */
    private function assertNotComparable(string $path, string $reason): void
    {
        foreach ([[], ['--strict' => true], ['--fix' => true], ['--base' => 'v1.0.0']] as $options) {
            $tester = $this->tester();
            self::assertSame(CheckMigrationVersionsCommand::EXIT_MISCONFIGURED, $tester->execute(['--path' => [$path]] + $options), $tester->getDisplay());
        }
        $message = null;
        try {
            self::assertMigrationVersionsAreMonotonic($this->app, [$path]);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        self::assertStringContainsString($reason, (string) $message);
    }

    /**
     * `migrations` (RELEASED at the base) is moved into `db` ($other at the base) and becomes a link to it.
     */
    private function mergedInto(string $other): void
    {
        $this->migration($this->app . '/migrations', self::RELEASED);
        $this->migration($this->app . '/db', $other);
        $this->release();
        exec('rm -r ' . escapeshellarg($this->app . '/migrations'));
        $this->migration($this->app . '/db', self::RELEASED);
        symlink('db', $this->app . '/migrations');
        // PHP remembers for two minutes that this path was not a link.
        clearstatcache(true);
    }

    private function migration(string $directory, string $version): void
    {
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
        file_put_contents($directory . '/' . $version . '.php', "<?php\n\nfinal class " . $version . "\n{\n}\n");
    }

    private function release(): void
    {
        $this->git('add -A');
        $this->git('commit -q --allow-empty -m release');
        $this->git('tag v1.0.0');
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new CheckMigrationVersionsCommand(new MonotonicVersionsChecker(new GitMigrationFiles($this->app))));
    }

    private function text(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function git(string $arguments): void
    {
        exec(sprintf('git -C %s %s 2>&1', escapeshellarg($this->root . '/repo'), $arguments), $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }
}
