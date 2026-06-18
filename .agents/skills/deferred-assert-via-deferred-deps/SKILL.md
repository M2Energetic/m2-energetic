---
name: deferred-assert-via-deferred-deps
description: Enforces that any new PHP class using PCODE\M2Energetic\Traits\DeferredAssertTrait is consumed elsewhere in the M2Energetic module only through PCODE\M2Energetic\Traits\DeferredDependenciesTrait (and never via direct constructor injection or instantiation). Use whenever a new class with DeferredAssertTrait is added under external-my-src/PCODE/M2Energetic/src/.
---

# DeferredAssert classes must always be resolved through DeferredDependenciesTrait

This skill governs how PHP classes that `use PCODE\M2Energetic\Traits\DeferredAssertTrait`
are consumed by the rest of the M2Energetic module.

## Context and rationale

`DeferredAssertTrait` deliberately defers state validation (e.g. an assertion on
`IS_COLLECT` in the `Registry`) until the first method call, rather than until the
object is constructed. If such a class is injected the classic Magento way (via the
constructor), Magento will instantiate it whenever it builds its object graph - even
on requests where the collect mode is disabled - and the assertion will fire outside
the context for which the class was designed.

For that reason, the M2Energetic module follows a strict convention:

> Every class that uses `DeferredAssertTrait` is consumed elsewhere **only** via
> the getters defined in `PCODE\M2Energetic\Traits\DeferredDependenciesTrait`
> (e.g. `$this->getXxxProvider()`, `$this->getXxxService()`), which resolve the
> dependency through `ObjectManager::getInstance()->get(...)` lazily, at the moment
> of first use.

A side effect to be aware of: a consumer class that uses `DeferredDependenciesTrait`
must not duplicate `use DeferredDependenciesTrait;` if another trait it already uses
(e.g. `UrlRequesterTrait`) pulls it in. Doing so triggers a fatal:
`Trait method ... has not been applied, because there are collisions with other trait methods`.

## When to use

Whenever you add a new class under `external-my-src/PCODE/M2Energetic/src/` that has
`use PCODE\M2Energetic\Traits\DeferredAssertTrait;` (directly or transitively, e.g.
through `UrlRequesterTrait`).

## Steps

1. **Identify the new class** - for example
   `PCODE\M2Energetic\Provider\FooProvider`, which lists `DeferredAssertTrait`
   among its used traits.

2. **Add a getter in `DeferredDependenciesTrait`**
   (`external-my-src/PCODE/M2Energetic/src/Traits/DeferredDependenciesTrait.php`):

   - add `use PCODE\M2Energetic\Provider\FooProvider;` at the top of the file,
   - add a private property with PHPDoc `@var FooProvider`,
   - add a private getter method following the style of the existing ones, e.g.:
     ```php
     /**
      * @return FooProvider
      */
     private function getFooProvider()
     {
         return $this->fooProvider
             ?? $this->fooProvider = ObjectManager::getInstance()->get(FooProvider::class);
     }
     ```
   - **preserve alphabetical order** in the `use ...;` block, in the property block
     and in the getter block - match the existing ordering of the file.

3. **Consume the new class only through the getter** in the rest of the code:
   - the consumer class declares `use DeferredDependenciesTrait;` (or uses another
     trait that already pulls it in, e.g. `UrlRequesterTrait`, `LoggerTrait`),
   - inside method bodies, access the dependency via `$this->getFooProvider()->...`,
   - **do not** inject `FooProvider` through the constructor of the consumer class,
   - **do not** instantiate it via a direct
     `ObjectManager::getInstance()->get(FooProvider::class)` call outside of
     `DeferredDependenciesTrait`.

4. **Avoid trait collisions**: if the consumer class already uses a trait that pulls
   in `use DeferredDependenciesTrait;` (e.g. `UrlRequesterTrait`, `LoggerTrait`),
   **do not** add a second, explicit `use DeferredDependenciesTrait;` in the same
   class - PHP will raise a method collision (e.g. on `getQueryLogger`). The
   transitive import is enough.

5. **Exception for collect-mode entry points**: CLI scripts / commands that run
   exclusively in collect mode (where the assertion always passes) may resolve the
   class directly via `ObjectManager`, but they should:
   - set `Registry::IS_COLLECT = true` (and, where applicable,
     `COLLECT_FULL_ACTION_NAME`) before the first call to an asserted method,
   - be clearly documented as collect-only (with a comment next to the `->get(...)`
     call).

## Patterns we do NOT use

- ❌ `__construct(FooProvider $fooProvider)` in a class outside of the
  scheduler / collect entry points - the assertion will fire on every request.
- ❌ Declaring `use DeferredDependenciesTrait;` twice in the same class (once
  explicitly, once through `UrlRequesterTrait`) - this causes a fatal trait method
  collision.
- ❌ Inline `ObjectManager::getInstance()->get(FooProvider::class)` outside of
  `DeferredDependenciesTrait` (except for deliberate collect-only CLI scripts).

## Sanity check after the change

After adding the class / getter, run `./all_instances/recompile_di.sh`
(from the `external-my-src/PCODE/energetic_tools/` directory). DI compilation
failing on any instance means a trait collision or a broken dependency graph.
