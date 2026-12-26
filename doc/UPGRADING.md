# Upgrading horde/phpconfigfile

## Upgrading from 0.0.1 to 0.1.0

0.1.0 adds `ReadMode::LiteralCode` (see `README.md`, *Read modes*). The
default read mode and the two formatters keep their API, but some of their
output changed. Each item below says what a caller sees and what to do about
it.

### ClassicHordeFormatter

**Empty arrays below the root are written.**
`['conf' => ['portal' => ['fixed_blocks' => []]]]` now produces
`$conf['portal']['fixed_blocks'] = [];`. 0.0.1 produced nothing for that
key, so an empty array was lost on every read/write cycle and re-read as a
missing key. A generated `conf.php` can grow by one line per empty array.
An empty *root* array (`['conf' => []]`) still produces no output.

*Action:* none, unless tests compare the written file byte for byte.

**Floats keep their type.** `1.0` is written as `1.0` (was `1`, which
re-read as `int`); `123456789.123456789` is written with full precision
(was rounded to `123456789.12346` by the string cast).

*Action:* none.

**Double quotes inside strings are no longer escaped.** `'say "hi"'` is
written as `'say "hi"'`. 0.0.1 used `addslashes()`, which wrote
`'say \"hi\"'`; inside single quotes `\"` is not an escape sequence, so
every cycle added one backslash to the stored value. Single quotes and
backslashes are still escaped.

*Action:* values that already picked up stray backslashes in 0.0.1 are not
repaired automatically; fix them once in the file or through the admin UI.

### ModernArrayFormatter

**Root scalars keep their type.** `['n' => 5, 'b' => true, 'x' => null]` is
written as `$n = 5; $b = true; $x = NULL;`. 0.0.1 wrote `'5'`, `'1'` and
`''`, and a string containing an apostrophe (`"it's"`) produced invalid PHP.

*Action:* code that re-read these values and relied on them being strings
must cast, or stop casting.

**LiteralCode inside arrays.** A `LiteralCode` value nested in an array is
written as code (`['server' => $_SERVER['SERVER_NAME']]`). 0.0.1 passed the
object to `var_export()`, which produced a `__set_state()` call. A nested
`LiteralCode` that reads from its own root variable
(`['b' => $conf['z'] . '/x']`) throws `InvalidArgumentException`, because
`$conf = [...]` evaluates the array before assigning it; use
`ClassicHordeFormatter` for such values.

### PhpConfigFile

**Boundary newlines are normalised.** `writeConfigFile()` joins
`<?php`, the content before the header, the header, the formatted
content, the footer and the content after the footer with exactly one
newline each. 0.0.1 added one blank line before the header and one after
the footer on every cycle.

*Action:* none. Files written by 0.0.1 lose their accumulated blank lines
on the first write.

**`parseContent()` has two new optional parameters** (`ReadMode $mode`,
`string $variable`). Positional callers that pass only `$area` are not
affected.

### LiteralCode

`LiteralCode` is a `final class` with a `readonly` `code` property, not a
`readonly class` (readonly classes need PHP 8.2; the package supports PHP
8.1). `ReflectionClass::isReadOnly()` now returns `false`; the object is
still immutable.
