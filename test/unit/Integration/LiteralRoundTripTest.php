<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Torben Dannhauer <torben@dannhauer.de>
 */

namespace Horde\PhpConfigFile\Test\Unit\Integration;

use Horde\PhpConfigFile\Formatter\ClassicHordeFormatter;
use Horde\PhpConfigFile\PhpConfigFile;
use Horde\PhpConfigFile\ReadMode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function file_put_contents;
use function get_defined_vars;
use function is_array;
use function ksort;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Read a file in LiteralCode mode, write it with ClassicHordeFormatter and
 * evaluate the result: it must produce the same $conf as the original file,
 * also under a different SERVER_NAME than the one present while reading.
 */
#[CoversNothing]
class LiteralRoundTripTest extends TestCase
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

    /**
     * Each case: source below `<?php`, and whether every expression in it can
     * be preserved. Cases with compound or chained writes are frozen to the
     * value of the reading host on purpose and are only checked on that host.
     *
     * @return iterable<string, array{0: string, 1?: bool}>
     */
    public static function sources(): iterable
    {
        yield 'server name lookup' => ["\$conf['name'] = \$_SERVER['SERVER_NAME'] ?? 'localhost';\n"];
        yield 'constants and octal' => ["\$conf['debug'] = E_ALL & ~E_NOTICE;\n\$conf['umask'] = 077;\n\$conf['log'] = LOG_USER;\n"];
        yield 'compound assignment' => ["\$conf['a'] = \$_SERVER['SERVER_NAME'];\n\$conf['a'] .= '/suffix';\n", false];
        yield 'arithmetic compound' => ["\$conf['b'] = LOG_USER;\n\$conf['b'] += 1;\n\$conf['c'] = 1;\n\$conf['c']++;\n"];
        yield 'coalesce assignment' => ["\$conf['a'] = \$_SERVER['SERVER_NAME'];\n\$conf['a'] ??= 'x';\n", false];
        yield 'append after literal list' => ["\$conf['a'] = [LOG_USER];\n\$conf['a'][] = E_ALL;\n"];
        yield 'unset' => ["\$conf['a'] = E_ALL;\nunset(\$conf['a']);\n\$conf['b'] = 1;\n"];
        yield 'array below root' => ["\$conf['x'] = ['a' => E_ALL, 'b' => \$_SERVER['SERVER_NAME']];\n"];
        yield 'legacy array() at root' => ["\$conf = array('a' => E_ALL, 'b' => \$_SERVER['SERVER_NAME']);\n"];
        yield 'root array with nested list' => ["\$conf = ['x' => ['a' => E_ALL, 'list' => [1, 2]], 'y' => 'plain'];\n"];
        yield 'empty init then sub key' => ["\$conf['a'] = [];\n\$conf['a']['x'] = \$_SERVER['SERVER_NAME'];\n"];
        yield 'interpolated and concatenated strings' => [
            "\$conf['u'] = \"http://{\$_SERVER['SERVER_NAME']}/\";\n\$conf['v'] = 'http://' . \$_SERVER['SERVER_NAME'];\n\$conf['w'] = \$_SERVER['SERVER_NAME'] . '/x';\n",
        ];
        yield 'chained assignment' => ["\$conf['a'] = \$conf['b'] = \$_SERVER['SERVER_NAME'];\n", false];
        yield 'sibling dependency' => ["\$conf['z'] = '/var';\n\$conf['b'] = \$conf['z'] . '/x';\n"];
        yield 'cross-level dependency' => ["\$conf['z'] = '/var';\n\$conf['a']['b'] = \$conf['z'] . '/x';\n"];
        yield 'dependency on a parent key' => ["\$conf['z']['y'] = '/var';\n\$conf['b'] = \$conf['z']['y'] . '/x';\n\$conf['a'] = \$conf['z'];\n"];
        yield 'multi-line expression with comments' => ["\$conf['a'] = E_ALL /* all */ & // minus\n  ~E_NOTICE;\n"];
        yield 'comment before terminator' => ["\$conf['a'] = LOG_USER // why\n;\n"];
        yield 'semicolon inside string' => ["\$conf['a'] = isset(\$_SERVER['X']) ? 'a;b' : 'c;d';\n"];
        yield 'numeric forms' => ["\$conf['a'] = -077;\n\$conf['b'] = 0x1F;\n\$conf['c'] = 1e3;\n\$conf['d'] = 1_000;\n\$conf['e'] = .5;\n\$conf['f'] = -5;\n\$conf['g'] = 1.25;\n"];
        yield 'expression overridden by plain value' => ["\$conf['a'] = LOG_USER;\n\$conf['a'] = 'x';\n"];
        yield 'plain value overridden by expression' => ["\$conf['a'] = 'x';\n\$conf['a'] = LOG_USER;\n"];
        yield 'array overridden by sub key' => ["\$conf['a'] = ['x' => 1, 'y' => 2];\n\$conf['a']['x'] = 5;\n"];
        yield 'conditional branch not taken' => ["\$conf['a'] = 5;\nif (PHP_SAPI === 'never') {\n    \$conf['a'] = E_ALL;\n}\n"];
        yield 'conditional branch taken' => ["if (PHP_SAPI === 'cli') {\n    \$conf['a'] = E_ALL;\n}\n"];
        yield 'alternative syntax' => ["\$conf['a'] = 5;\nif (PHP_SAPI === 'never'):\n    \$conf['a'] = E_ALL;\nendif;\n"];
        yield 'dynamic key' => ["\$key = 'x';\n\$conf['a']['b'] = E_ALL;\n\$conf['a'][\$key] = 1;\n"];
        yield 'escaped keys' => ["\$conf['it\\'s'] = E_ALL;\n\$conf['a\\nb'] = LOG_USER;\n\$conf[\"tab\\there\"] = LOG_MAIL;\n"];
        yield 'literal in array with implicit indices' => ["\$conf['l'] = [LOG_USER, 5 => E_ALL, LOG_MAIL, 'k' => LOG_DAEMON];\n"];
        yield 'double-quoted plain string' => ["\$conf['a'] = \"it's\";\n\$conf['b'] = \"say \\\"hi\\\"\";\n"];
    }

    #[DataProvider('sources')]
    public function testWrittenFileEvaluatesLikeTheOriginal(string $source, bool $hostIndependent = true): void
    {
        $original = $this->tempFile("<?php\n" . $source);
        $copy = $this->tempFile("<?php\n" . $source);

        $_SERVER['SERVER_NAME'] = 'read-host';
        $_SERVER['HTTP_HOST'] = 'read-host';
        $file = new PhpConfigFile($copy, formatter: new ClassicHordeFormatter());
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);
        $file->writeConfigFile(['conf' => $parsed['conf']]);
        $firstWrite = (string) file_get_contents($copy);

        foreach ($hostIndependent ? ['read-host', 'other-host'] : ['read-host'] as $host) {
            $this->assertSame(
                $this->evaluate($original, $host),
                $this->evaluate($copy, $host),
                "Written file differs from the original under SERVER_NAME={$host}:\n{$firstWrite}"
            );
        }

        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode);
        $file->writeConfigFile(['conf' => $parsed['conf']]);
        $this->assertSame($firstWrite, file_get_contents($copy), 'Second pass must be stable');

        unlink($original);
        unlink($copy);
    }

    public function testCustomVariableNameOrdersDependencies(): void
    {
        $source = "<?php\n\$config['z'] = '/var';\n\$config['b'] = \$config['z'] . '/x';\n";
        $original = $this->tempFile($source);
        $copy = $this->tempFile($source);

        $file = new PhpConfigFile($copy, formatter: new ClassicHordeFormatter());
        $file->readConfigFile();
        $parsed = $file->parseContent(mode: ReadMode::LiteralCode, variable: 'config');
        $file->writeConfigFile(['config' => $parsed['config']]);

        $this->assertStringContainsString("\$config['b'] = \$config['z'] . '/x';", (string) file_get_contents($copy));
        $this->assertSame(
            $this->evaluate($original, 'host', 'config'),
            $this->evaluate($copy, 'host', 'config')
        );

        unlink($original);
        unlink($copy);
    }

    /**
     * Evaluate a config file in an isolated scope and return the root variable.
     */
    private function evaluate(string $path, string $host, string $variable = 'conf'): mixed
    {
        $_SERVER['SERVER_NAME'] = $host;
        $_SERVER['HTTP_HOST'] = $host;
        $scope = (static function (string $includePath): array {
            include $includePath;
            return get_defined_vars();
        })($path);

        return $this->normalize($scope[$variable] ?? null);
    }

    /**
     * Sort keys recursively; the formatter orders keys, the original file may not.
     */
    private function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = $this->normalize($item);
        }

        return $value;
    }

    private function tempFile(string $content): string
    {
        $path = sys_get_temp_dir() . '/phpconfigfile_roundtrip_' . uniqid() . '.php';
        file_put_contents($path, $content);

        return $path;
    }
}
