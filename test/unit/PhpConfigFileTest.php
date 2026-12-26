<?php

declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit;

use Horde\PhpConfigFile\Formatter\ClassicHordeFormatter;
use Horde\PhpConfigFile\PhpConfigFile;
use Horde\PhpConfigFile\LiteralCode;
use Horde\PhpConfigFile\ReadMode;
use PHPUnit\Framework\TestCase;
use Stringable;
use PHPUnit\Framework\Attributes\CoversClass;
use InvalidArgumentException;
use RuntimeException;

#[CoversClass(PhpConfigFile::class)]
class PhpConfigFileTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
    }

    public function testReadEmptyConfigFile(): void
    {
        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/EmptyConfigFile.php',
            footer: '/* Custom footer */'
        );
        $file->readConfigFile();
        $this->assertEquals('', $file->getContent());
    }

    public function testReadEmptyConfigFileWithComment(): void
    {
        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/EmptyConfigFileWithComment.php',
        );
        $file->readConfigFile();
        $this->assertEquals('// To be done', $file->getContent());
    }

    public function testReadConfigFileDefaultsAndOverridesWorkAsExpected(): void
    {
        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/WithPreHeaderAndPostFooterContent.php',
            header: '/* Begin Horde Config File - do not edit */',
            footer: '/* End Horde Config File - do not edit */'
        );
        $file->readConfigFile();
        $allContent = $file->parseContent(area: 'content');
        //$betweenContent = $file->parseContent(area: 'contentBetweenHeaderAndFooter');
        $this->assertArrayHasKey('footer_only', $allContent, 'Variable footer_only not found in content');
        $this->assertEquals('not me', $allContent['me'], 'Default variable before footer not overwritten by content');
        $this->assertEquals('not you the other one', $allContent['you'], 'Variable from content not overwritten by footer');
        $this->assertEquals('overwritten', $allContent['something'], 'Variable something not overwritten by footer in content');

    }

    public function testReadConfigFileIgnoringBeforeHeaderAndAfterFooter(): void
    {
        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/WithPreHeaderAndPostFooterContent.php',
            header: '/* Begin Horde Config File - do not edit */',
            footer: '/* End Horde Config File - do not edit */'
        );
        $file->readConfigFile();
        $betweenString = $file->getContentBetweenHeaderAndFooter();
        $this->assertStringContainsString('// Managed content goes here. Comments in here are lost.', $betweenString, 'Comment content not found');
        $betweenContent = $file->parseContent(area: 'contentBetweenHeaderAndFooter');
        $this->assertArrayHasKey('you', $betweenContent, 'Variable  not found in content');
        $this->assertEquals('not you the other one', $betweenContent['you'], 'Variable you not found in content');
        $this->assertEquals('set', $betweenContent['something'], 'Variable something overwritten by footer in content');
        $this->assertArrayNotHasKey('me', $betweenContent, 'Variable me found in content but only exists before header and after footer');

    }

    public function testNestedModernArrayFormat(): void
    {
        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/NestedModernArrayFormat.php',
        );
        $file->readConfigFile();
        $allContent = $file->parseContent();
        $this->assertNotEmpty($allContent['config']['key3']['subkey1']);
        $this->assertEquals('subsubvalue1', $allContent['config']['key3']['subkey2']['subsubkey1']);
    }

    public function testClassicHordeFormat(): void
    {
        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/ClassicHordeFormat.php',
        );
        $file->readConfigFile();
        $allContent = $file->parseContent();
        $this->assertNotEmpty($allContent['conf']['sql']['hostspec']);
        $this->assertTrue($allContent['conf']['readwritesplit']);
    }

    public function testLiteralReadModePreservesExpressions(): void
    {
        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/LiteralHordeFormat.php',
            header: '/* CONFIG START */',
            footer: '/* CONFIG END */'
        );
        $file->readConfigFile();
        $parsed = $file->parseContent(
            area: 'contentBetweenHeaderAndFooter',
            mode: ReadMode::LiteralCode
        );

        $this->assertInstanceOf(
            LiteralCode::class,
            $parsed['conf']['server']['name']
        );
        $this->assertSame(
            "\$_SERVER['SERVER_NAME'] ?? \$_SERVER['HTTP_HOST'] ?? 'localhost'",
            $parsed['conf']['server']['name']->getCode()
        );
        $this->assertSame(
            'E_ALL & ~E_NOTICE',
            $parsed['conf']['debug_level']->getCode()
        );
        $this->assertSame('LOG_USER', $parsed['conf']['log_facility']->getCode());
        $this->assertSame('077', $parsed['conf']['umask']->getCode());
        $this->assertSame([], $parsed['conf']['safe_ips']);
        $this->assertSame([], $parsed['conf']['portal']['fixed_blocks']);
    }

    public function testLiteralReadModeSupportsCustomVariableName(): void
    {
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $config['name'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
            $config['umask'] = 077;
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(
            mode: ReadMode::LiteralCode,
            variable: 'config'
        );

        $this->assertInstanceOf(LiteralCode::class, $parsed['config']['name']);
        $this->assertSame(
            "\$_SERVER['SERVER_NAME'] ?? 'localhost'",
            $parsed['config']['name']->getCode()
        );
        $this->assertInstanceOf(LiteralCode::class, $parsed['config']['umask']);
        $this->assertSame('077', $parsed['config']['umask']->getCode());

        unlink($path);
    }

    public function testLiteralReadModeSupportsCustomVariableNameInModernArray(): void
    {
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $config = ['name' => $_SERVER['SERVER_NAME'] ?? 'localhost', 'umask' => 077];
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(
            mode: ReadMode::LiteralCode,
            variable: 'config'
        );

        $this->assertInstanceOf(LiteralCode::class, $parsed['config']['name']);
        $this->assertInstanceOf(LiteralCode::class, $parsed['config']['umask']);
        $this->assertSame('077', $parsed['config']['umask']->getCode());

        unlink($path);
    }

    public function testLiteralReadModeRejectsInvalidVariableName(): void
    {
        $file = new PhpConfigFile(__DIR__ . '/../fixtures/EmptyConfigFile.php');
        $file->readConfigFile();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid variable name');
        $file->parseContent(variable: 'not-valid');
    }

    public function testLiteralReadModeRoundTripsExpressionsAndSurroundingContent(): void
    {
        $path = sys_get_temp_dir() . '/phpconfigfile_literal_' . uniqid() . '.php';
        copy(__DIR__ . '/../fixtures/LiteralHordeFormat.php', $path);

        $file = new PhpConfigFile(
            configFilePath: $path,
            header: '/* CONFIG START */',
            footer: '/* CONFIG END */',
            formatter: new ClassicHordeFormatter()
        );
        $file->readConfigFile();
        $parsed = $file->parseContent(
            area: 'contentBetweenHeaderAndFooter',
            mode: ReadMode::LiteralCode
        );
        $file->writeConfigFile(['conf' => $parsed['conf']]);

        $content = file_get_contents($path);
        $this->assertStringContainsString('$Id: example-id $', $content);
        $this->assertStringContainsString(
            "\$conf['server']['name'] = \$_SERVER['SERVER_NAME'] ?? \$_SERVER['HTTP_HOST'] ?? 'localhost';",
            $content
        );
        $this->assertStringContainsString("\$conf['debug_level'] = E_ALL & ~E_NOTICE;", $content);
        $this->assertStringContainsString("\$conf['log_facility'] = LOG_USER;", $content);
        $this->assertStringContainsString("\$conf['umask'] = 077;", $content);
        $this->assertStringContainsString("\$conf['post_footer'] = 'override';", $content);

        unlink($path);
    }

    public function testLiteralReadModeUsesEffectiveValueForOverlappingAssignments(): void
    {
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $conf['a'] = LOG_USER;
            $conf['a'] = 'x';
            $conf['array'] = ['x' => 1, 'y' => 2];
            $conf['array']['x'] = 5;
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);

        $this->assertSame('x', $parsed['conf']['a']);
        $this->assertSame(5, $parsed['conf']['array']['x']);
        $this->assertSame(2, $parsed['conf']['array']['y']);

        unlink($path);
    }

    public function testLiteralReadModeDoesNotWrapArrayValues(): void
    {
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $conf['array'] = ['first'];
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);
        $parsed['conf']['array'][] = 'second';

        $this->assertSame(['first', 'second'], $parsed['conf']['array']);

        unlink($path);
    }

    public function testLiteralReadModeIgnoresCommentsBeforeAssignmentTerminator(): void
    {
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $conf['value'] = LOG_USER // Keep the expression
            ;
            PHP);

        $file = new PhpConfigFile($path, formatter: new ClassicHordeFormatter());
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);
        $file->writeConfigFile(['conf' => $parsed['conf']]);

        $written = file_get_contents($path);
        $this->assertIsString($written);
        $this->assertStringContainsString("\$conf['value'] = LOG_USER;", $written);

        $file->readConfigFile();
        $this->assertSame(LOG_USER, $file->parseContent()['conf']['value']);

        unlink($path);
    }

    public function testLiteralReadModePreservesConcatenatedAndInterpolatedStrings(): void
    {
        $_SERVER['SERVER_NAME'] = 'literal-test-host';
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $conf['concat'] = 'http://' . $_SERVER['SERVER_NAME'];
            $conf['interpolated'] = "http://{$_SERVER['SERVER_NAME']}/";
            $conf['plain'] = 'http://localhost';
            $conf['double'] = "plain \t text";
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);

        $this->assertInstanceOf(LiteralCode::class, $parsed['conf']['concat']);
        $this->assertSame("'http://' . \$_SERVER['SERVER_NAME']", $parsed['conf']['concat']->getCode());
        $this->assertInstanceOf(LiteralCode::class, $parsed['conf']['interpolated']);
        $this->assertSame("\"http://{\$_SERVER['SERVER_NAME']}/\"", $parsed['conf']['interpolated']->getCode());
        $this->assertSame('http://localhost', $parsed['conf']['plain']);
        $this->assertSame("plain \t text", $parsed['conf']['double']);

        unlink($path);
    }

    public function testLiteralReadModeFreezesCompoundAssignments(): void
    {
        $_SERVER['SERVER_NAME'] = 'literal-test-host';
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $conf['a'] = $_SERVER['SERVER_NAME'];
            $conf['a'] .= '/suffix';
            $conf['b'] = LOG_USER;
            $conf['b'] += 1;
            $conf['c'] = LOG_USER;
            $conf['c']++;
            $conf['d'] = [LOG_USER];
            $conf['d'][] = E_ALL;
            $conf['e'] = E_ALL;
            unset($conf['e']);
            $conf['f'] = E_ALL;
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);

        $this->assertSame('literal-test-host/suffix', $parsed['conf']['a']);
        $this->assertSame(LOG_USER + 1, $parsed['conf']['b']);
        $this->assertSame(LOG_USER + 1, $parsed['conf']['c']);
        $this->assertSame([LOG_USER, E_ALL], $parsed['conf']['d']);
        $this->assertArrayNotHasKey('e', $parsed['conf']);
        $this->assertInstanceOf(LiteralCode::class, $parsed['conf']['f']);

        unlink($path);
    }

    public function testLiteralReadModeExpandsArraysBelowRoot(): void
    {
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $conf['x'] = ['a' => E_ALL, 'b' => $_SERVER['SERVER_NAME'], 'c' => 'plain'];
            $conf['y'] = array('a' => E_ALL);
            $conf['z'] = [];
            $conf['z']['a'] = LOG_USER;
            $conf['list'] = [LOG_USER, 5 => E_ALL, LOG_MAIL];
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);

        $this->assertSame('E_ALL', (string) $parsed['conf']['x']['a']);
        $this->assertSame("\$_SERVER['SERVER_NAME']", (string) $parsed['conf']['x']['b']);
        $this->assertSame('plain', $parsed['conf']['x']['c']);
        $this->assertSame('E_ALL', (string) $parsed['conf']['y']['a']);
        $this->assertSame('LOG_USER', (string) $parsed['conf']['z']['a']);
        $this->assertSame('LOG_USER', (string) $parsed['conf']['list'][0]);
        $this->assertSame('E_ALL', (string) $parsed['conf']['list'][5]);
        $this->assertSame('LOG_MAIL', (string) $parsed['conf']['list'][6]);

        unlink($path);
    }

    public function testLiteralReadModeOnlyKeepsTopLevelLastWrites(): void
    {
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $conf['a'] = 5;
            if (PHP_SAPI === 'never') {
                $conf['a'] = E_ALL;
            }
            if (PHP_SAPI === 'cli') {
                $conf['b'] = 5;
            } else {
                $conf['b'] = E_ALL;
            }
            $conf['c'] = E_ALL;
            $conf['c'] = LOG_USER;
            $conf['d'] = $conf['e'] = E_ALL;
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);

        $this->assertSame(5, $parsed['conf']['a']);
        $this->assertSame(5, $parsed['conf']['b']);
        $this->assertSame('LOG_USER', (string) $parsed['conf']['c']);
        $this->assertSame(E_ALL, $parsed['conf']['d'], 'outer target of a chained assignment is frozen');
        $this->assertSame('E_ALL', (string) $parsed['conf']['e']);

        unlink($path);
    }

    public function testLiteralReadModeFreezesEverythingBelowADynamicKey(): void
    {
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $key = 'x';
            $conf['a']['b'] = E_ALL;
            $conf['a'][$key] = 1;
            $conf['c'] = LOG_USER;
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);

        $this->assertSame(E_ALL, $parsed['conf']['a']['b']);
        $this->assertSame(1, $parsed['conf']['a']['x']);
        $this->assertInstanceOf(LiteralCode::class, $parsed['conf']['c']);

        unlink($path);
    }

    public function testLiteralReadModePreservesModernArrayExpressionsOnSecondPass(): void
    {
        $_SERVER['SERVER_NAME'] = 'literal-test-host';
        $path = $this->writeLiteralFixture(<<<'PHP'
            <?php
            $conf = ['name' => $_SERVER['SERVER_NAME'] ?? 'localhost', 'umask' => 077];
            PHP);

        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);
        $file->writeConfigFile(['conf' => $parsed['conf']]);
        $file->readConfigFile();
        $secondPass = $file->parseContent(mode: ReadMode::LiteralCode);

        $this->assertInstanceOf(LiteralCode::class, $secondPass['conf']['name']);
        $this->assertSame(
            "\$_SERVER['SERVER_NAME'] ?? 'localhost'",
            $secondPass['conf']['name']->getCode()
        );
        $this->assertInstanceOf(LiteralCode::class, $secondPass['conf']['umask']);
        $this->assertSame('077', $secondPass['conf']['umask']->getCode());

        unlink($path);
    }

    public function testWriteEmptyFileWithHeaderAndFooter(): void
    {
        $file = new PhpConfigFile(
            configFilePath: 'deleteme',
            header: '/* Begin */',
            footer: '/* End */'
        );
        $file->writeConfigFile([]);
        $this->assertFileExists('deleteme');
        $contentString = (string) file_get_contents('deleteme');
        $this->assertStringContainsString('/* Begin */', $contentString, 'Header not found');
        $this->assertStringContainsString('/* End */', $contentString, 'Footer not found');
        $contentValues = $file->parseContent();
        $this->assertEmpty($contentValues, 'Content not empty');
        unlink('deleteme');
    }

    public function testReadFailure(): void
    {
        $this->expectException(RuntimeException::class);
        $file = new PhpConfigFile(
            configFilePath: 'doesnotexist',
        );
        $file->readConfigFile();
    }

    public function testParseContentWithInvalidArea(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid area to parse from');

        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/EmptyConfigFile.php',
        );
        $file->readConfigFile();
        $file->parseContent('invalid_area');
    }

    public function testWriteWithDefaultFormatter(): void
    {
        $file = new PhpConfigFile('deleteme_default');
        $file->writeConfigFile(['key' => 'value']);

        $this->assertFileExists('deleteme_default');
        $content = (string) file_get_contents('deleteme_default');
        // Should use ModernArrayFormatter by default
        $this->assertStringContainsString("\$key = 'value';", $content);
        unlink('deleteme_default');
    }

    public function testGettersReturnCorrectContent(): void
    {
        $file = new PhpConfigFile(
            configFilePath: __DIR__ . '/../fixtures/WithPreHeaderAndPostFooterContent.php',
            header: '/* Begin Horde Config File - do not edit */',
            footer: '/* End Horde Config File - do not edit */'
        );
        $file->readConfigFile();

        $this->assertNotEmpty($file->getContent());
        $this->assertNotEmpty($file->getContentBeforeHeader());
        $this->assertNotEmpty($file->getContentAfterFooter());
        $this->assertNotEmpty($file->getContentBetweenHeaderAndFooter());
    }

    private function writeLiteralFixture(string $content): string
    {
        $path = sys_get_temp_dir() . '/phpconfigfile_literal_' . uniqid() . '.php';
        file_put_contents($path, $content);

        return $path;
    }
}
