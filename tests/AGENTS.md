# AGENTS.md

## Project rules

- This module must remain compatible with old and new PHPUnit versions.
- When editing PHPUnit tests, follow the compatibility rules below.

## PHPUnit compatibility rules

The test suite should be written to work across PHPUnit versions from:

- `phpunit/phpunit: >=6.2.0`
- up to `phpunit/phpunit: ^12.0`

Use only the conservative common subset of PHPUnit APIs.

### Allowed style

- Test classes should extend `PHPUnit\Framework\TestCase`.
- Test methods should be named with the `test*` prefix.
- Prefer simple assertions:
  - `assertSame()`
  - `assertEquals()` only when type-insensitive comparison is intentional
  - `assertTrue()`
  - `assertFalse()`
  - `assertNull()`
  - `assertNotNull()`
  - `assertInstanceOf()`
  - `assertCount()`
- Use `expectException()` for exception tests.
- Prefer private helper/factory methods inside the test class instead of PHPUnit lifecycle hooks.

### Avoid

Do not use PHPUnit metadata in docblocks:

- `@test`
- `@dataProvider`
- `@group`
- `@covers`
- `@expectedException`

Do not use PHP 8 attributes:

- `#[Test]`
- `#[DataProvider(...)]`
- `#[Group(...)]`
- `#[CoversClass(...)]`

Do not rely on `setUp()` / `tearDown()` unless compatibility with all supported PHPUnit versions has been verified.

Avoid advanced or version-sensitive mocking APIs, especially:

- `setMethods()`
- `withConsecutive()`
- `at()`
- `getMockForAbstractClass()`
- `getMockForTrait()`

### Preferred test shape

```php
<?php

use PHPUnit\Framework\TestCase;

final class ExampleTest extends TestCase
{
    public function testItDoesSomething()
    {
        $subject = $this->createSubject();

        $this->assertSame('expected', $subject->run());
    }

    public function testItThrowsException()
    {
        $this->expectException(\InvalidArgumentException::class);

        throw new \InvalidArgumentException();
    }

    private function createSubject()
    {
        return new SomeClass();
    }
}
```
