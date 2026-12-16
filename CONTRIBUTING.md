# Lighthouse Contribution Guide

Thank you for contributing to Lighthouse.
Here are some tips and guidelines to help you.

## Open a Pull Request

If this is your first time contributing to any project on GitHub, see [First Contributions](https://github.com/firstcontributions/first-contributions/blob/master/README.md).
For this project specifically, follow these steps:

1. Fork the project
2. Clone the repository
3. [Set up the project](#setup)
4. Create a branch without a category prefix (for example, `fix-foo`, not `fix/foo`)
5. Code according to the [guidelines](#code-guidelines) and [style](#code-style)
6. [Test your changes](#testing)
7. Commit and push
8. Open a pull request, following the [template](.github/PULL_REQUEST_TEMPLATE.md)

## Release a New Version

Before you release a new version, make sure to familiarize yourself with:
- [Keep a Changelog](https://keepachangelog.com/en/1.0.0)
- [Semantic Versioning](https://semver.org/spec/v2.0.0.html)
- [Previous GitHub Releases](https://github.com/nuwave/lighthouse/releases)

To create a new release, follow these steps:
1. Copy the `## Changelog` sections of the pull requests merged since the last release into [`CHANGELOG.md`](CHANGELOG.md), appending each pull request URL.
   Add missing entries if needed.
2. Based on those entries and the previous version, define the next version number.
   Add it to [`CHANGELOG.md`](CHANGELOG.md).
3. [Draft a new release](https://github.com/nuwave/lighthouse/releases/new)
4. Add the version number as both tag and title
5. Add the changelog entries as the description
6. Publish the release

## Setup

This section describes the setup of a local development environment to run tests and other quality tools.

### Docker + Make

A reproducible environment with minimal dependencies:

- [Docker Compose](https://docs.docker.com/compose/install)
- [GNU Make](https://www.gnu.org/software/make) (optional)

For convenience, common tasks during development are wrapped up in the [Makefile](Makefile).
To see the available commands, run:

    make help

Clone the project and run the following in the project root:

    make setup

Before you commit changes, run all validation steps with:

    make

Tests run on MySQL by default.
To run them on PostgreSQL, use:

    make test-postgres

### Git worktrees

All checkouts share the compose project `lighthouse`, so concurrent test runs from several git worktrees share one database.
Give each worktree its own containers by setting a unique project name in its `.env`:

    echo COMPOSE_PROJECT_NAME=lighthouse-my-branch > .env

Run `docker compose down` in the worktree before removing it.

### Native Tools

You can use native tools instead of Docker and Make, with the following requirements:

- PHP (see [composer.json](composer.json) for the minimal required version)
- Composer (version 2 is recommended)
- MySQL or PostgreSQL (any Laravel-supported version should work)
- Redis 6

Clone the project and run the following in the project root:

    composer install

Copy the PHPUnit configuration:

    cp phpunit.xml.dist phpunit.xml

Change the `env` parameters to connect to MySQL and Redis test instances.
For PostgreSQL, set `LIGHTHOUSE_TEST_DB_DRIVER` to `pgsql`.

Common tasks during development are listed in the `scripts` section of [composer.json](composer.json).

## Testing

We use **PHPUnit** for unit tests and integration tests.

Have a new feature?
You can start off by writing some tests that detail the behavior you want to achieve and go from there.

Fixing a bug?
The best way to ensure it is fixed for good is to write a failing test.
Then make it pass so it does not come back.
If you cannot figure out how to fix it yourself, feel free to submit a PR with a failing test.

Here is how to set up Xdebug in PhpStorm: https://www.jetbrains.com/help/phpstorm/configuring-xdebug.html.

Xdebug is off by default because it slows down tests.
Enable it with `docker compose run --rm --env XDEBUG_MODE=debug php vendor/bin/phpunit`.

Set the environment variable `XDEBUG_CONFIG="client_host=<ip>"` to your host machine IP as seen from the Docker container.
This may differ based on your setup.
When running Docker for Desktop, it is usually `10.0.2.2`, when running from a VM it is something else.

### Test data setup

Use relations over direct access to foreign keys.

```php
$user = factory(User::class)->create();

// Right
$post = factory(Post::class)->make();
$post->user()->associate($user);
$post->save();

// Wrong
$post = factory(Post::class)->create([
    'user_id' => $user->id,
]);
```

Use properties over arrays to fill fields.

```php
// Right
$user = new User();
$user->name = 'Sepp';
$user->save();

// Wrong
$user = User::create([
    'name' => 'Sepp',
]);
```

### GraphQL strings in tests

Use a consistent representation for GraphQL literals in tests:

- Use `/** @lang GraphQL */` before GraphQL string literals.
- Use nowdoc (`<<<'GRAPHQL'`) for static GraphQL content.
- Use heredoc (`<<<GRAPHQL`) only when interpolation is required.
- Prefer nowdoc/heredoc over quoted multiline strings.
- For schema/assertion cases where whitespace matters, keep indentation deliberate and stable.

## Working with proto files

Lighthouse uses [protobuf](https://developers.google.com/protocol-buffers) files for [federated tracing](src/Tracing/FederatedTracing/reports.proto).
When updating the proto files, the PHP classes need to be regenerated.
The generation is done with [buf](https://buf.build/docs/generate/overview).
The `make proto` command generates the new PHP classes and replace the old ones.

## Documentation

### External

The documentation for Lighthouse is located in [`/docs`](/docs).
See [/docs/.github/README.md](/docs/.github/README.md) for more information on how to contribute to the docs.

### Internal

Mark classes or methods that are meant to be used by end-users with the `@api` PHPDoc tag.
Those elements are guaranteed to not change until the next major release.

## Changelog

We keep a [changelog](/CHANGELOG.md) to inform users about changes in our releases.

When you change something notable, describe it in the `## Changelog` section of your pull request description, not in `CHANGELOG.md`.
Maintainers copy it into `CHANGELOG.md` when releasing.
Documentation-only changes do not require a changelog entry.

Choose the appropriate type for your change:

- `Added` for new features.
- `Changed` for changes in existing functionality.
- `Deprecated` for soon-to-be removed features.
- `Removed` for now removed features.
- `Fixed` for any bug fixes.
- `Security` in case of vulnerabilities.

Then, add a short description of your change.

## Code Guidelines

### Extensibility

We cannot foresee every possible use case in advance, extending the code should remain possible.

#### `protected` over `private`

Always use class member visibility `protected` over `private`.

#### `final` classes

Prefer `final` classes in [tests](tests), but never use them in [src](src).

### Laravel Feature Usage

We strive to be compatible with both Lumen and Laravel.

Do not use Facades, not every application has them enabled, and Lumen does not use them.
Use dependency injection instead.

Prefer direct usage of Illuminate classes instead of helpers.

```diff
-array_get($foo, 'bar');
+use \Illuminate\Support\Arr;
+Arr::get($foo, 'bar');
```

A notable exception is the `response()` helper.
Using DI for injecting a `ResponseFactory` does not work in Lumen, while `response()` works for both.

### Type Definitions

Prefer the strictest possible type annotations wherever possible.
If known, add additional type information in the PHPDoc.

```php
/**
 * We know we get an array of strings here.
 *
 * @param  array<string>  $bar
 * @return string
 */
function foo(array $bar): string
```

For aggregate types such as the commonly used `Collection` class, use the generic type hint style.
While not officially part of PHPDoc, it is understood by PhpStorm and most other editors.

```php
/**
 * Hint at the contents of the Collection.
 *
 * @return \Illuminate\Support\Collection<string>
 */
function foo(): Collection
```

Use `self` to annotate that a class returns an instance of itself (or its child).
Use [PHPDoc type hints](https://docs.phpdoc.org/guides/types.html#keywords) to differentiate between cases where you return the original object instance and other cases where you instantiate a new class.

```php
class Foo
{
    /**
     * Some attribute.
     */
    protected string $bar;

    /**
     * Use $this for fluent setters when we expect the exact same object back.
     *
     * @return $this
     */
    public function setBar(string $bar): self
    {
        $this->bar = $bar;

        return $this;
    }

    /**
     * Use static when you return a new instance.
     *
     * @return static
     */
    public function duplicate(): self
    {
        $instance = new static;
        $instance->bar = $this->bar;

        return $instance;
    }
}
```

### Prose Formatting

Use [Semantic Line Breaks](https://sembr.org) for prose in markdown files and multiline code comments.

Write one sentence per line by default, instead of wrapping at a fixed column width.
Do not split a sentence across lines at commas or clauses.
If a sentence becomes too long, rewrite it into multiple shorter sentences.
Keep rendered output unchanged.

Apply this style to edited prose in:
- `*.md` files
- multiline prose comments and PHPDoc blocks

Do not reflow:
- code blocks and snippets
- PHPDoc tags (for example `@param`, `@return`, `@throws`)
- generated files

## Code Style

We format the code automatically with [php-cs-fixer](https://github.com/friendsofphp/php-cs-fixer).

    make fix

Prefer explicit naming and short, focused functions over excessive comments.

### Alignment

Do not align stuff horizontally, it leads to ugly diffs.

```php
// Right
[
    'foo' => 1,
    'barbaz' => 2,
]

// Wrong
[
    'foo'    => 1,
    'barbaz' => 2,
]
```

### Multiline Ternary Expressions

Ternary expressions must be spread across multiple lines.

```php
$foo = $cond
    ? 1
    : 2;
```

### Class References

When used in the actual source code, classes must always be imported at the top.
Class references in PHPDoc must use the full namespace.

```php
use Illuminate\Database\Eloquent\Model;

class Foo
{
    /**
     * @var \Illuminate\Database\Eloquent\Model
     */
    protected $model;

    public function bar(): Model
    {
        return $this->model;
    }
}
```

You can use the following two case-sensitive regexes to search for violations:

```regexp
@(var|param|return|throws).*\|[A-Z]
@(var|param|return|throws)\s*[A-Z]
```

## Benchmarks

We benchmark performance critical code in the [benchmark suite](benchmarks) with [Tally](https://github.com/phpstan/tally).
Tally counts the instructions, cycles and memory of each benchmark under a CPU simulation, so the numbers do not depend on the speed of the machine.
The expected numbers are committed in `#[Expected]` attributes, and CI fails when a benchmark gets slower than the tolerance in its report allows.

Keep benchmarks few, each covering a broad workflow such as a cached query or an Eloquent batch load, and put benchmarks in one class only when they share its fixture.
Tally runs every `#[Before]` hook of a class before each of its cases, so a fixture only one benchmark needs stays in memory while the others are counted and changes their numbers.

Tally needs a newer PHP than this library supports, so it runs in Docker with its own Composer project in `benchmarks`.

Count the benchmarks:

    make bench

Counts can differ between machines.
Counts that drift inside the tolerance stay unaccepted on purpose, so small slowdowns add up until a pull request fails.
When a benchmark gets faster, or slower on purpose, accept the numbers of the CI run with [gh](https://cli.github.com) and commit them.
The run ID is in the URL of the CI run:

    make bench-accept RUN=<run-id>

Use `make bench-accept` instead of the accept command in the CI job summary, which assumes Tally runs outside Docker.

When `Count benchmark instructions` fails on a pull request, check the latest run of the Benchmarks workflow on master first.
If master fails the same benchmark, the counts on master need accepting, not your pull request.
Otherwise find the cause, and accept when the change is slower on purpose or faster.
When the pull request barely changes the failing benchmark, compare the expected numbers with the counts of the latest run on master, and accept once the drift that piled up there is justified.

The benchmarks count with the dependency versions locked in `benchmarks/composer.lock`, so upstream releases do not move the numbers.
To count with current versions, run `make bench-update`, push the new lock and accept the numbers of that CI run.
The PHP image in `benchmarks/Dockerfile` is pinned by digest and updated by hand the same way.
