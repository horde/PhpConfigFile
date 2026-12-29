<?php

/**
 * @author Ralf Lang <ralf.lang@horde.org>
 * @copyright 2026 The Horde Project
 */
declare(strict_types=1);

namespace Horde\PhpConfigFile\Test\Unit;

use Horde\PhpConfigFile\BooleanElement;
use Horde\PhpConfigFile\ConfigurationSchema;
use Horde\PhpConfigFile\Formatter\ClassicHordeFormatter;
use Horde\PhpConfigFile\IntegerElement;
use Horde\PhpConfigFile\LiteralCode;
use Horde\PhpConfigFile\PhpConfigFile;
use Horde\PhpConfigFile\ReadMode;
use Horde\PhpConfigFile\StringElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpConfigFile::class)]
#[CoversClass(ClassicHordeFormatter::class)]
#[CoversClass(LiteralCode::class)]
#[CoversClass(ConfigurationSchema::class)]
#[CoversClass(IntegerElement::class)]
#[CoversClass(StringElement::class)]
#[CoversClass(BooleanElement::class)]
final class PhpConfigFileRegressionTest extends TestCase
{
    // Covers horde/PhpConfigFile#3.
    public function testConfigurationSchemaDescribesTypedSerializableFields(): void
    {
        $schema = new ConfigurationSchema(name: 'HordeConfig');
        $schema->addChildren(
            new StringElement($schema, 'host', 'localhost'),
            new IntegerElement($schema, 'port', 443),
            new BooleanElement($schema, 'secure', true),
        );

        $this->assertTrue($schema->isRoot());
        $this->assertSame('HordeConfig', $schema->getName());
        $this->assertTrue($schema->hasChild('host'));
        $this->assertTrue($schema->hasChild('port'));
        $this->assertTrue($schema->hasChild('secure'));
        $this->assertSame(
            [
                'host' => 'localhost',
                'port' => 443,
                'secure' => true,
            ],
            $schema->toPhpValue(),
        );
    }

    // Covers horde/PhpConfigFile#15.
    public function testDynamicStringExpressionsRemainLiteralCode(): void
    {
        $parsed = $this->readLiteral(<<<'PHP'
            <?php
            $conf['server']['name'] = 'www.' . $_SERVER['SERVER_NAME'];
            PHP);

        $this->assertInstanceOf(LiteralCode::class, $parsed['conf']['server']['name']);
    }

    // Covers horde/PhpConfigFile#14.
    public function testNestedArrayExpressionsRemainLiteralCode(): void
    {
        $parsed = $this->readLiteral(<<<'PHP'
            <?php
            $conf['cookie'] = [
                'domain' => $_SERVER['SERVER_NAME'],
                'path' => '/',
            ];
            PHP);

        $this->assertInstanceOf(LiteralCode::class, $parsed['conf']['cookie']['domain']);
        $this->assertSame('/', $parsed['conf']['cookie']['path']);
    }

    // Covers horde/PhpConfigFile#13.
    public function testDynamicArrayTargetsDoNotPolluteRootPaths(): void
    {
        $parsed = $this->readLiteral(<<<'PHP'
            <?php
            $conf = array_merge(['umask' => 077], []);
            $conf['hooks'][] = ['umask' => PHP_INT_SIZE];
            $conf['hooks'][0]['umask'] = 8;
            PHP);

        $this->assertSame(0o77, $parsed['conf']['umask']);
        $this->assertSame(8, $parsed['conf']['hooks'][0]['umask']);
    }

    // Covers horde/PhpConfigFile#12.
    public function testSectionLocalVariablesUseEffectiveValues(): void
    {
        $parsed = $this->readLiteral(<<<'PHP'
            <?php
            $root = '/srv';
            $conf['tmpdir'] = $root . '/tmp';
            PHP);

        $this->assertSame('/srv/tmp', $parsed['conf']['tmpdir']);
    }

    // Covers horde/PhpConfigFile#11.
    public function testCyclicLiteralDependenciesDoNotChangeEffectiveValues(): void
    {
        $path = $this->writeFixture(<<<'PHP'
            <?php
            $conf['a'] = $conf['b'] ?? 1;
            $conf['b'] = $conf['a'] ?? 2;
            PHP);

        $file = new PhpConfigFile($path, formatter: new ClassicHordeFormatter());
        $file->readConfigFile();
        $before = $file->parseContent();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);
        $file->writeConfigFile(['conf' => $parsed['conf']]);

        $file->readConfigFile();
        $after = $file->parseContent();
        $this->assertSame($before['conf'], $after['conf']);

        unlink($path);
    }

    // Covers horde/PhpConfigFile#10.
    public function testAssignmentsInUnexecutedBranchesAreIgnored(): void
    {
        $parsed = $this->readLiteral(<<<'PHP'
            <?php
            $conf = array_merge(['umask' => 077], []);
            if (PHP_SAPI === 'never') {
                $conf['umask'] = PHP_INT_SIZE;
            }
            PHP);

        $this->assertSame(0o77, $parsed['conf']['umask']);
    }

    // Covers horde/PhpConfigFile#9.
    public function testCompoundWritesUseTheEffectiveValue(): void
    {
        $parsed = $this->readLiteral(<<<'PHP'
            <?php
            $conf['tmpdir'] = PHP_OS;
            $conf['tmpdir'] .= '-x';
            PHP);

        $this->assertSame(PHP_OS . '-x', $parsed['conf']['tmpdir']);
    }

    // Covers horde/PhpConfigFile#8.
    public function testUnbalancedExpressionCandidatesFallBackToEffectiveValues(): void
    {
        $cases = [
            [
                <<<'PHP'
                    <?php
                    $mask = max($conf['umask'] = 077, 2);
                    PHP,
                ['umask' => 0o77],
            ],
            [
                <<<'PHP'
                    <?php
                    for ($i = 0; $i < 3; $conf['max_exec_time'] = $i++) {
                    }
                    PHP,
                ['max_exec_time' => 2],
            ],
            [
                <<<'PHP'
                    <?php
                    $conf = ['umask' => 077] + ['testdisable' => true];
                    PHP,
                ['umask' => 0o77, 'testdisable' => true],
            ],
        ];

        foreach ($cases as [$source, $expected]) {
            $path = $this->writeFixture($source);
            $file = new PhpConfigFile($path, formatter: new ClassicHordeFormatter());
            $file->readConfigFile();
            $parsed = $file->parseContent(mode: ReadMode::LiteralCode);
            $file->writeConfigFile(['conf' => $parsed['conf']]);
            $file->readConfigFile();

            $actual = $file->parseContent()['conf'];
            ksort($actual);
            ksort($expected);
            $this->assertSame($expected, $actual);
            unlink($path);
        }
    }

    // Covers horde/PhpConfigFile#7.
    public function testInterpolatedStringsRemainLiteralCode(): void
    {
        $_SERVER['SERVER_NAME'] = 'issue-seven-host';
        $parsed = $this->readLiteral(<<<'PHP'
            <?php
            $conf['server']['name'] = "www.${_SERVER['SERVER_NAME']}";
            $conf['umask'] = 22;
            PHP);

        $this->assertInstanceOf(LiteralCode::class, $parsed['conf']['server']['name']);
        $this->assertSame(22, $parsed['conf']['umask']);
    }

    /**
     * @return array<mixed>
     */
    private function readLiteral(string $source): array
    {
        $path = $this->writeFixture($source);
        $file = new PhpConfigFile($path);
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);
        unlink($path);

        return $parsed;
    }

    private function writeFixture(string $source): string
    {
        $path = tempnam(sys_get_temp_dir(), 'phpconfigfile-');
        if ($path === false) {
            throw new \RuntimeException('Unable to create a temporary fixture.');
        }
        file_put_contents($path, $source);

        return $path;
    }
}
