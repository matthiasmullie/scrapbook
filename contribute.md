---
layout: docs
title: Contributing
eyebrow: Project
description: Scrapbook is open source, and help is always welcome. Here's how to report bugs, propose changes and run the test suite.
permalink: /contribute/
weight: 5
---

## Issues

When [filing bugs](https://github.com/matthiasmullie/scrapbook/issues/new),
try to be as thorough as possible:

- What version of Scrapbook did you use?
- What did you try to do? *Please post the relevant parts of your code.*
- What went wrong? *Please include error messages, if any.*
- What was the expected result?

## Pull requests

Bug fixes and general improvements to the existing codebase are always welcome.
New features are also welcome, but will be judged on an individual basis. If
you'd rather not risk wasting your time implementing a new feature only to see
it turned down, please start the discussion by
[opening an issue](https://github.com/matthiasmullie/scrapbook/issues/new).

Where applicable, new features should follow the existing model of wrapping them
around a KeyValueStore object, which is in turn also a KeyValueStore. Like how
an adapter can be wrapped inside a stampede protector, which can in turn be
wrapped inside a TransactionalStore. This keeps functionality nicely isolated
(single responsibility) while still offering a consistent API.

Don't forget to add your changes to the [changelog](https://github.com/matthiasmullie/scrapbook/blob/master/CHANGELOG.md).

## Testing

### Running the tests

Because Scrapbook supports a wide range of PHP versions and has adapters for a
good number of services, testing could be laborious.

Docker images have been created to set up the entire environment, or just a
specific combination of PHP version + adapters. These can be launched from the
command line, as configured in the makefile. Just make sure you have installed
[Docker](https://docs.docker.com/engine/install/) &amp;
[Docker Compose](https://docs.docker.com/compose/install/).

To run the complete test suite, for all adapters, on the latest PHP release:

```sh
make test
```

Or a specific adapter (in this case Memcached):

```sh
make test ADAPTER=Memcached
```

Or a couple of adapters (in this case the SQL group):

```sh
make test ADAPTER=MySQL,PostgreSQL,SQLite
```

Or with a specific PHP version:

```sh
make test PHP=8.4 ADAPTER=MySQL,PostgreSQL,SQLite
```

GitHub Actions have been [configured](https://github.com/matthiasmullie/scrapbook/blob/master/.github/workflows/test.yml)
to run all supported PHP versions & adapters. Upon submitting a new pull request,
that test suite will be run & report back on your pull request. Please make sure
the test suite passes.

### Writing tests

Please include tests for every change or addition to the code.

#### New adapter

To add a new adapter, just add a new *AdapterName* directory in the
[tests/Adapters](https://github.com/matthiasmullie/scrapbook/blob/master/tests/Adapters)
directory with the relevant test files, similar to the existing adapters.

These adapter tests can also include adapter-specific tests. Just look at
[MemoryStoreTest.php](https://github.com/matthiasmullie/scrapbook/blob/master/tests/Adapters/MemoryStore/MemoryStoreTest.php), for example.

Make sure to also include the adapter in the
[makefile](https://github.com/matthiasmullie/scrapbook/blob/master/makefile#L4) and [phpunit.xml](https://github.com/matthiasmullie/scrapbook/blob/master/phpunit.xml#L17).

#### Other new class

To create a new test that can be run for all adapters, make sure it extends from
[AbstractAdapterTestCase](https://github.com/matthiasmullie/scrapbook/blob/master/tests/AbstractAdapterTestCase.php)
and each adapter gets their test file that extends from this new base test.

## Coding standards

All code must follow [PSR-12](https://www.php-fig.org/psr/psr-12/). Just make sure
to run php-cs-fixer before submitting the code, it'll take care of the
formatting for you:

```sh
make php-cs-fixer
```

Document the code thoroughly!

## License

Note that Scrapbook is [MIT-licensed]({{ site.baseurl }}/license/), which basically
allows anyone to do anything they like with it, without restriction.
