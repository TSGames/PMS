<?php

declare(strict_types=1);

namespace Pms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Pms\Module\Installer;
use Pms\Module\Manifest;
use Pms\Module\Registry;

require_once dirname(__DIR__, 2) . '/build/modules-index.php';
require_once dirname(__DIR__, 2) . '/modules/mitglieder/src/Members.php';
require_once dirname(__DIR__, 2) . '/modules/mitglieder/src/LegacyImport.php';

/**
 * Module framework: index, installer and the import of the members module.
 */
final class ModulesTest extends TestCase
{
    private string $source;
    private string $target;

    protected function setUp(): void
    {
        $this->source = dirname(__DIR__, 2) . '/modules';
        $this->target = sys_get_temp_dir() . '/pms-modules-' . bin2hex(random_bytes(4));
        putenv('PMS_MODULES_DIR=' . $this->target);
        putenv('PMS_MODULES_SOURCE=' . $this->source);
        Registry::forget();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->target));
        putenv('PMS_MODULES_DIR');
        putenv('PMS_MODULES_SOURCE');
        Registry::forget();
    }

    public function testTheCommittedIndexMatchesTheModuleFiles(): void
    {
        $expected = json_encode(
            pms_modules_index($this->source),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ) . "\n";

        self::assertSame(
            $expected,
            file_get_contents($this->source . '/index.json'),
            'modules/index.json is out of date - run "php build/modules-index.php" and commit the result.'
        );
    }

    public function testEveryOfferedFileHasAnInstallablePath(): void
    {
        foreach (Installer::catalog() as $entry) {
            foreach (array_keys($entry['files']) as $path) {
                self::assertTrue(Installer::validPath($path), $entry['id'] . '/' . $path);
            }
        }
    }

    public function testPathsThatLeaveTheModuleAreRefused(): void
    {
        foreach (['../x.php', 'src/../../x.php', '/etc/passwd', '.htaccess', 'src/.hidden.php', 'x.phtml', 'x.sh', 'src//x.php', ''] as $path) {
            self::assertFalse(Installer::validPath($path), $path);
        }
        self::assertTrue(Installer::validPath('src/Backend.php'));
    }

    public function testIdsAreRestricted(): void
    {
        foreach (['', 'A', 'a', '../x', 'a-b', '1abc', 'a b', str_repeat('a', 40)] as $id) {
            self::assertFalse(Registry::validId($id), $id);
        }
        self::assertTrue(Registry::validId('mitglieder'));
    }

    public function testInstallCopiesAModuleFromTheSource(): void
    {
        Installer::install('mitglieder');

        self::assertFileExists($this->target . '/mitglieder/module.php');
        self::assertFileEquals(
            $this->source . '/mitglieder/src/View.php',
            $this->target . '/mitglieder/src/View.php'
        );

        $installed = Registry::installed();
        self::assertArrayHasKey('mitglieder', $installed);
        self::assertSame('Pms\\Modules\\Mitglieder\\Backend', $installed['mitglieder']->controller);
        self::assertArrayHasKey('#mitglieder#', $installed['mitglieder']->placeholders);

        Installer::remove('mitglieder');
        self::assertDirectoryDoesNotExist($this->target . '/mitglieder');
    }

    public function testAFileWithAWrongChecksumInstallsNothing(): void
    {
        // A source whose index promises different content than it delivers
        $tampered = $this->target . '-source';
        exec('cp -r ' . escapeshellarg($this->source) . ' ' . escapeshellarg($tampered));
        file_put_contents($tampered . '/mitglieder/src/View.php', '<?php // changed after the index was written');
        putenv('PMS_MODULES_SOURCE=' . $tampered);

        try {
            Installer::install('mitglieder');
            self::fail('The installer accepted a file with a wrong checksum.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Prüfsumme', $error->getMessage());
        } finally {
            exec('rm -rf ' . escapeshellarg($tampered));
        }

        self::assertDirectoryDoesNotExist($this->target . '/mitglieder');
        self::assertSame([], glob($this->target . '/.neu-*') ?: []);
    }

    public function testOnlyHttpsAndLocalDirectoriesAreAcceptedAsSource(): void
    {
        putenv('PMS_MODULES_SOURCE=http://example.org/modules');
        $this->expectException(\RuntimeException::class);
        Installer::catalog();
    }

    public function testAManifestCannotPointOutsideItsNamespace(): void
    {
        $directory = $this->target . '/fremd';
        mkdir($directory, 0755, true);
        file_put_contents($directory . '/module.php', "<?php return ['id' => 'fremd', 'controller' => 'Pms\\\\Backend\\\\Controller\\\\ConfigController', 'placeholders' => ['#x#' => ['Pms\\\\Support\\\\Auth', 'userName'], '#fremd#' => ['Pms\\\\Modules\\\\Fremd\\\\View', 'all'], 'bad' => ['Pms\\\\Modules\\\\Fremd\\\\View', 'all']], 'placeholder_patterns' => ['fremd_' => ['Pms\\\\Modules\\\\Fremd\\\\View', 'one'], 'auth_' => ['Pms\\\\Support\\\\Auth', 'userName'], 'Bad' => ['Pms\\\\Modules\\\\Fremd\\\\View', 'one']], 'styles' => ['ok.css', '../x.css', 'x.php']];");

        $manifest = Manifest::load($directory);

        self::assertNotNull($manifest);
        self::assertSame('', $manifest->controller);
        self::assertSame(['#fremd#'], array_keys($manifest->placeholders));
        self::assertSame(['ok.css'], $manifest->styles);
        self::assertSame(['fremd_'], array_keys($manifest->placeholderPatterns));
    }

    public function testTheMemberVariableFormatIsParsed(): void
    {
        $member = \Pms\Modules\Mitglieder\LegacyImport::parse("Simon\nThomas\n15.05.1961\n\n1987\nthomas_s.jpg\nBass 2\n");

        self::assertSame('Simon', $member['lastname']);
        self::assertSame('Thomas', $member['firstname']);
        self::assertSame('1961-05-15', $member['birthday']);
        self::assertSame('', $member['wedding']);
        self::assertSame(1987, $member['joined']);
        self::assertSame('thomas_s.jpg', $member['image']);
        self::assertSame('2. Bass', $member['voice']);
        self::assertSame('', $member['flag']);
    }

    public function testTheMemberVariableFormatWithBreakTagsIsParsed(): void
    {
        $member = \Pms\Modules\Mitglieder\LegacyImport::parse('M&uuml;ller<br>Karl<br>31.02.1950<br>01.06.1975<br><br>../../etc/passwd<br>Tenor 1<br>w');

        self::assertSame('Müller', $member['lastname']);
        self::assertSame('', $member['birthday'], 'an impossible date is dropped');
        self::assertSame('1975-06-01', $member['wedding']);
        self::assertSame(0, $member['joined']);
        self::assertSame('passwd', $member['image'], 'only the file name survives');
        self::assertSame('1. Tenor', $member['voice']);
        self::assertSame('w', $member['flag']);
    }
}
