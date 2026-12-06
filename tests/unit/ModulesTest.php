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
require_once dirname(__DIR__, 2) . '/modules/termine/src/Events.php';
require_once dirname(__DIR__, 2) . '/modules/termine/src/XlsxImport.php';
require_once dirname(__DIR__, 2) . '/modules/termine/src/Series.php';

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

    public function testEndpointsMustStayInTheModuleNamespace(): void
    {
        $directory = $this->target . '/fremd';
        mkdir($directory, 0755, true);
        file_put_contents($directory . '/module.php', "<?php return ['id' => 'fremd', 'endpoints' => ['bild' => ['Pms\\\\Modules\\\\Fremd\\\\Front', 'image'], 'auth' => ['Pms\\\\Support\\\\Auth', 'forget'], 'Bad' => ['Pms\\\\Modules\\\\Fremd\\\\Front', 'image'], 'x' => 'Pms\\\\Modules\\\\Fremd\\\\Front::image'], 'admin_endpoints' => ['upload' => ['Pms\\\\Modules\\\\Fremd\\\\Api', 'upload'], 'a/b' => ['Pms\\\\Modules\\\\Fremd\\\\Api', 'upload']]];");

        $manifest = Manifest::load($directory);

        self::assertNotNull($manifest);
        self::assertSame(['bild' => ['Pms\\Modules\\Fremd\\Front', 'image']], $manifest->endpoints);
        self::assertSame(['upload'], array_keys($manifest->adminEndpoints));
    }

    public function testAVersionNeedingANewerCoreIsRefusedAndTheOldOneStays(): void
    {
        Installer::install('mitglieder');
        $installed = (string)file_get_contents($this->target . '/mitglieder/module.php');

        // A source whose module needs a core feature this PMS lacks
        $newer = $this->target . '-source';
        exec('cp -r ' . escapeshellarg($this->source) . ' ' . escapeshellarg($newer));
        $manifest = $newer . '/mitglieder/module.php';
        file_put_contents($manifest, str_replace(
            "return [",
            "return [\n    'requires' => ['Pms\\\\Support\\\\Auth::isLoggedIn', 'Pms\\\\Support\\\\Auth::doesNotExist'],",
            (string)file_get_contents($manifest)
        ));
        file_put_contents($newer . '/index.json', (string)json_encode(pms_modules_index($newer)));
        putenv('PMS_MODULES_SOURCE=' . $newer);

        try {
            Installer::install('mitglieder');
            self::fail('The installer accepted a module the core cannot serve.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Docker-Image', $error->getMessage());
            self::assertStringContainsString('Auth::doesNotExist', $error->getMessage());
            self::assertStringNotContainsString('isLoggedIn', $error->getMessage());
        } finally {
            exec('rm -rf ' . escapeshellarg($newer));
        }

        self::assertSame($installed, file_get_contents($this->target . '/mitglieder/module.php'));
    }

    public function testSeriesDates(): void
    {
        $series = \Pms\Modules\Termine\Series::class;

        self::assertSame(['2026-12-04', '2026-12-18', '2027-01-01'], $series::dates('2026-12-04', '2027-01-01', 2, 'wochen'));
        self::assertSame(['2026-12-04', '2026-12-07'], $series::dates('2026-12-04', '2026-12-09', 3, 'tage'));
        // The 31st becomes the last day of shorter months
        self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], $series::dates('2027-01-31', '2027-04-30', 1, 'monate'));
        // 2nd Friday of the month
        self::assertSame(['2026-12-11', '2027-01-08', '2027-02-12'], $series::dates('2026-12-11', '2027-02-28', 1, 'monatstag'));
        // A 5th weekday counts as the last one
        self::assertSame(['2027-01-29', '2027-02-26', '2027-03-26'], $series::dates('2027-01-29', '2027-03-31', 1, 'monatstag'));
        self::assertSame('am letzten Freitag', $series::weekdayLabel('2027-01-29'));
        self::assertSame('Alle 2 Wochen', $series::describe(2, 'wochen', '2026-12-04'));
        self::assertSame('Jeden Monat am 2. Freitag', $series::describe(1, 'monatstag', '2026-12-11'));

        self::assertIsString($series::dates('2026-12-04', '2026-12-01', 1, 'wochen'));
        self::assertIsString($series::dates('2026-12-04', '2035-12-01', 1, 'wochen'));
        self::assertIsString($series::dates('2026-12-04', '2031-12-01', 1, 'tage'));
        self::assertIsString($series::dates('2026-12-04', '2027-01-01', 0, 'wochen'));
        self::assertIsString($series::dates('2026-12-04', '2027-01-01', 1, 'jahre'));
        self::assertIsString($series::dates('2026-02-30', '2027-01-01', 1, 'wochen'));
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

    public function testXlsxDatesInTheUsualSpellings(): void
    {
        $year = 2026;
        $month = 0;
        $read = static function (string $value) use (&$year, &$month): array {
            return \Pms\Modules\Termine\XlsxImport::date($value, $year, $month);
        };

        self::assertSame(['2026-12-04', ''], $read('Freitag, 04.12.'));
        self::assertSame(['2027-01-08', ''], $read('08.01.'), 'the month goes back: next year');
        self::assertSame(['2026-12-04', ''], $read('2026-12-04'));
        self::assertSame(['2026-12-04', '19:30'], $read('4.12.26 19:30'));
        self::assertSame(['2026-12-06', '16:00'], $read('Sonntag 06.12.2026 16 Uhr'));
        self::assertSame(['', ''], $read('31.02.'));
        self::assertSame(['', ''], $read('kein Datum'));
    }

    public function testXlsxTimes(): void
    {
        foreach (['20:00' => '20:00', '20.00' => '20:00', '20 Uhr' => '20:00', '20:30 Uhr' => '20:30', '20:00:00' => '20:00', '20' => '', '25:00' => '', 'abends' => ''] as $value => $expected) {
            self::assertSame($expected, \Pms\Modules\Termine\XlsxImport::time((string)$value), (string)$value);
        }
    }

    public function testATimeWrittenIntoAPlaceIsSplitOff(): void
    {
        $cases = [
            'Mittelschmalkalden, 19:30 Uhr!!' => ['Mittelschmalkalden', '19:30'],
            'Schmalkalden 19 Uhr' => ['Schmalkalden', '19:00'],
            'Probe um 19.30 Uhr.' => ['Probe', '19:30'],
            'Schmalkalden 19 Uhr,  wer es ermoeglichen kann' => ['Schmalkalden 19 Uhr,  wer es ermoeglichen kann', ''],
            'Mittelschmalkalden (Donnerstag!)' => ['Mittelschmalkalden (Donnerstag!)', ''],
            '19 Uhr' => ['19 Uhr', ''],
        ];
        foreach ($cases as $place => $expected) {
            self::assertSame($expected, \Pms\Modules\Termine\Events::splitPlaceTime($place), $place);
        }
    }

    public function testDuplicateKeysIgnoreCaseAndSpacing(): void
    {
        $key = [\Pms\Modules\Termine\XlsxImport::class, 'key'];
        self::assertSame($key('probe', '2026-12-04', 'Wernshausen', ''), $key('probe', '2026-12-04', ' wernshausen  ', 'egal'));
        self::assertNotSame($key('probe', '2026-12-04', 'Wernshausen', ''), $key('probe', '2026-12-04', 'Möckers', ''));
        self::assertSame($key('veranstaltung', '2026-12-04', 'A', 'Konzert'), $key('veranstaltung', '2026-12-04', 'B', 'konzert'));
    }
}
