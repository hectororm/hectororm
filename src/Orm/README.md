# Hector Orm

[![Latest Version](https://img.shields.io/packagist/v/hectororm/orm.svg?style=flat-square)](https://github.com/hectororm/orm/releases)
![Packagist Dependency Version](https://img.shields.io/packagist/dependency-v/hectororm/orm/php?version=dev-main&style=flat-square)
[![Software license](https://img.shields.io/github/license/hectororm/orm.svg?style=flat-square)](https://github.com/hectororm/orm/blob/main/LICENSE)

> **Note**
>
> This repository is a **read-only split** from the [main HectorORM repository](https://github.com/hectororm/hectororm).
>
> For contributions, issues, or more information, please visit
> the [main HectorORM repository](https://github.com/hectororm/hectororm).
>
> **Do not open issues or pull requests here.**

---

**Hector Orm** is an independent ORM.

📖 **[Full documentation](https://gethectororm.com/)**

## Installation

You can install **Hector Orm** with [Composer](https://getcomposer.org/), it's the recommended installation.

```shell
$ composer require hectororm/orm
```

## Documentation

For usage and examples, visit
the [official documentation on **gethectororm.com**](https://gethectororm.com/).

### Optimistic locking with a read replica

If you use a separate reader, run `save()` inside a transaction on the entity's Hector `Connection`.
The automatic refresh then reads from the writer. Otherwise, a lagging replica can replace the saved
values and version in memory with stale data or hide a conflict on a save without changes.

```php
$connection->transaction(fn() => $article->save());
```
