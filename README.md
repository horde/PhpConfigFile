# horde/phpconfigfile

Read and write PHP config files with array or primitives data. Provide building blocks for a PHP native schema definition.

## Supported formats

Leading and trailing spaces are ignored
Opening and closing PHP tags are optional

### Classic Horde Format

```
<?php
$conf['critical_value'] = 'Code before the header is not deleted on write and can act as a default for missing values in the actual config';
/* Some Config File Header*/
$conf['critical_value'] = 'Everything in here is overwritten on write';
$conf['auth']['transparent'] = true;
$other_var = 'debug';
/* Some Config File Footer*/
$conf['critical_value'] = 'Code after the footer is not overwritten on write and can act as a temporary override to admin-provided config';
```

### Random Array Format

```
<?php
$data = [

  'key' => 'value',
  'key2' => [
               'nested => 'values', 
               'of_any' => ['possible' =>  'format' ],

            ],
];
```

### Primitives

```
<?php

$debug = true;
$max_errors = 23;
$initial_application_page = 'News';
?>
```



## Usage

See Unit Tests

## Read modes

`PhpConfigFile::parseContent()` evaluates the file and returns the variables it
defines. The `ReadMode` argument selects what is returned for expressions:

```php
use Horde\PhpConfigFile\PhpConfigFile;
use Horde\PhpConfigFile\ReadMode;
use Horde\PhpConfigFile\Formatter\ClassicHordeFormatter;

$file = new PhpConfigFile('conf.php', formatter: new ClassicHordeFormatter());
$file->readConfigFile();

// Default: the value PHP sees at runtime.
$conf = $file->parseContent('contentBetweenHeaderAndFooter')['conf'];
// $conf['server']['name'] === 'mail.example.com'

// LiteralCode: keep expressions as source text.
$conf = $file->parseContent('contentBetweenHeaderAndFooter', ReadMode::LiteralCode)['conf'];
// $conf['server']['name'] instanceof LiteralCode,
// (string) $conf['server']['name'] === "\$_SERVER['SERVER_NAME'] ?? \$_SERVER['HTTP_HOST'] ?? 'localhost'"

$file->writeConfigFile(['conf' => $conf]);
// writes: $conf['server']['name'] = $_SERVER['SERVER_NAME'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';
```

`ReadMode::LiteralCode` makes a read/write cycle preserve constants
(`E_ALL & ~E_NOTICE`, `LOG_USER`), octal numbers (`077`), `$_SERVER` lookups,
`??` chains, concatenations and interpolated strings instead of freezing them
to the value they had on the host that ran the cycle. Plain strings, decimal
numbers, booleans and `null` keep their evaluated value. Arrays are never
wrapped: `$conf = ['a' => E_ALL]` and `$conf['x'] = [E_ALL]` return arrays
whose entries are `LiteralCode` where applicable.

The third argument names the root variable to scan (default `conf`). Other
variables are always returned with their effective values.

### When an expression is kept

The written file must evaluate to the same values as the original. An
expression is therefore only kept when the statement is at the top level (not
inside `{ ... }`) and is the last write to its key, to an ancestor or to a
descendant of it within the scanned area. Anything else falls back to the
effective value:

- a later assignment to the same or an overlapping key, in any branch
- compound writes after the assignment (`.=`, `+=`, `??=`, `++`, `$conf['a'][] = ...`, `unset()`)
- a write through a dynamic key (`$conf[$key] = ...`) freezes everything below the static prefix
- the outer target of a chained assignment (`$conf['a'] = $conf['b'] = E_ALL` keeps `b`, freezes `a`)
- files that use the alternative control structure syntax (`if (...): ... endif;`)

`ClassicHordeFormatter` writes a `LiteralCode` that reads another key of the
same root variable (`$conf['b'] = $conf['z'] . '/x'`) after that key.
`ModernArrayFormatter` rejects such a value inside an array, because
`$conf = ['b' => $conf['z']]` would read the previous value of `$conf`.

## Changes since 0.0.1

Default-mode behaviour that changed with the `ReadMode` work:

- `ClassicHordeFormatter` writes empty arrays below the root
  (`$conf['portal']['fixed_blocks'] = [];`); before, they were dropped from
  the file. An empty root array still produces no output.
- `ClassicHordeFormatter` writes floats with their type (`1.0`, not `1`) and
  no longer backslash-escapes double quotes inside single-quoted strings
  (`'say "hi"'`; before, every cycle added a backslash).
- `ModernArrayFormatter` writes root scalars with their type
  (`$n = 5; $b = true; $x = NULL;`); before, everything became a string
  (`'5'`, `'1'`, `''`), and a string containing an apostrophe produced
  invalid PHP.
- `writeConfigFile()` no longer adds a blank line before the header and after
  the footer on every cycle.
- `LiteralCode` is a final class with a readonly `code` property instead of a
  readonly class (PHP 8.1 compatibility).

## Schema Definition

Applications have expectations with regards to PHP config files but free form PHP allows to undermine these expectations.
The ConfigurationSchema classes provide building blocks for 
- Rendering defaults into a new or incomplete configuration file
- generating UIs from Code without external schema languages like XML, Yaml, etc
- versioning and upgrading configuration files in a defined fashion.

Schema definitions always begin with a root element ConfigurationSchema.
Every subsequent element is either a LeafElement or a ParentElement.
LeafElements hold primitive values such as integer, string, float, boolean or null.
A special type of leaf elements are void elements which do not emit anything to the configuration file but provide metadata for display in a UI assembled from the schema.
ParentElements hold levels of array keys
