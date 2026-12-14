<?php
/*
 * This file is part of Hector ORM.
 *
 * @license   https://opensource.org/licenses/MIT MIT License
 * @copyright 2021 Ronan GIRON
 * @author    Ronan GIRON <https://github.com/ElGigi>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, to the root.
 */

declare(strict_types=1);

namespace Hector\Orm\Entity;

use Hector\Orm\Attributes\Type;
use Hector\Orm\Attributes\Hidden;
use Hector\Orm\Attributes\Primary;
use Hector\Orm\Attributes\Version;
use DateTimeZone;
use Exception;
use Hector\DataTypes\Type\MappedBindingTypeInterface;
use Hector\DataTypes\Type\StorageTimezoneAwareInterface;
use Hector\DataTypes\Type\StringType;
use Hector\DataTypes\Type\TypeInterface;
use Hector\Orm\Assert\EntityAssert;
use Hector\Orm\Attributes;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Mapper\Mapper;
use Hector\Orm\Orm;
use Hector\Orm\Query\Statement\BoundValue;
use Hector\Orm\Storage\EntityStorage;
use Hector\Schema\Exception\NotFoundException;
use Hector\Schema\Exception\SchemaException;
use Hector\Schema\Index;
use Hector\Schema\Table;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use WeakReference;

/**
 * @property-read string|Entity $class Class of entity
 * @property-read string $mapper Mapper class of entity
 * @property-read string $collection Collection class of entity
 * @property-read string $table Table name of entity
 * @property-read string|null $schema Schema name of entity
 * @property-read string|null $connection Connection name of entity
 * @property-read array $types Type of columns
 * @property-read array $hidden Hidden columns
 *
 * @template T
 */
class ReflectionEntity
{
    use EntityAssert;

    private const INTEGER_TYPES = [
        'tinyint',
        'smallint',
        'mediumint',
        'int',
        'integer',
        'bigint',
        'int2',
        'int4',
        'int8',
    ];

    private static array $reflections = [];

    private string $entity;
    private string $mapper;
    private string $table;
    private ?string $schema = null;
    private ?string $connection = null;
    private ?array $primaryColumns;
    private array $types;
    private array $hidden;
    private ?string $version;

    /** @var WeakReference<Orm>|null ORM which resolved the table, the version column check and the storage types */
    private ?WeakReference $resolvedWith = null;
    private ?Table $tableInstance = null;
    private bool $versionValidated = false;
    /** @var array<string, array{0: TypeInterface, 1: DateTimeZone, 2: TypeInterface}> Types by column */
    private array $storageTypes = [];
    private ReflectionClass $reflection;

    /**
     * Get entity reflection.
     *
     * @param Entity|string $entity
     *
     * @return static
     * @throws OrmException
     */
    public static function get(Entity|string $entity): static
    {
        if ($entity instanceof Entity) {
            $entity = $entity::class;
        }

        if (array_key_exists($entity, static::$reflections)) {
            return static::$reflections[$entity];
        }

        return static::$reflections[$entity] = new ReflectionEntity($entity);
    }

    /**
     * EntityProperties constructor.
     *
     * @param Entity|class-string<T> $entity
     *
     * @throws OrmException
     */
    public function __construct(Entity|string $entity)
    {
        $this->assertEntity($entity);
        $this->entity = ($entity instanceof Entity ? $entity::class : $entity);

        $this->mapper = $this->retrieveMapper();
        ['table' => $this->table, 'schema' => $this->schema, 'connection' => $this->connection] = $this->retrieveTable();
        $this->primaryColumns = $this->retrievePrimary();
        $this->types = $this->retrieveTypes();
        $this->hidden = $this->retrieveHidden();
        $this->version = $this->retrieveVersion();
    }

    /**
     * PHP serialize method.
     *
     * @return array
     */
    public function __serialize(): array
    {
        return [
            'entity' => $this->entity,
            'mapper' => $this->mapper,
            'table' => $this->table,
            'schema' => $this->schema,
            'connection' => $this->connection,
            'primaryColumns' => $this->primaryColumns,
            'types' => $this->types,
            'hidden' => $this->hidden,
            'version' => $this->version,
        ];
    }

    /**
     * PHP unserialize method.
     *
     * @param array $data
     *
     * @throws OrmException
     */
    public function __unserialize(array $data): void
    {
        $this->entity = $data['entity'] ?? throw new OrmException('Unable to unserialize ReflectionEntity');
        $this->mapper = $data['mapper'] ?? throw new OrmException('Unable to unserialize ReflectionEntity');
        $this->table = $data['table'] ?? throw new OrmException('Unable to unserialize ReflectionEntity');
        $this->schema = $data['schema'] ?? null;
        $this->connection = $data['connection'] ?? null;
        $this->primaryColumns = $data['primaryColumns'] ?? null;
        $this->types = $data['types'] ?? [];
        $this->hidden = $data['hidden'] ?? [];
        $this->version = $data['version'] ?? null;
    }

    ////////////////
    /// RETRIEVE ///
    ////////////////

    /**
     * Retrieve types of columns.
     *
     * @return array
     * @throws OrmException
     */
    protected function retrieveTypes(): array
    {
        $types = [];
        $reflectionClass = $this->getClass();

        do {
            $attributes = $reflectionClass->getAttributes(
                Type::class,
                ReflectionAttribute::IS_INSTANCEOF
            );

            foreach ($attributes as $attribute) {
                $typeAttribute = $attribute->newInstance();

                // The hierarchy is walked child first: a #[Type] defined in a subclass
                // takes precedence over the same column declared in a parent.
                if (array_key_exists($typeAttribute->column, $types)) {
                    continue;
                }

                $type = new $typeAttribute->type(...$typeAttribute->arguments);
                if (null !== $type->getBindingType() && null === self::getMappedBindingType($type)) {
                    trigger_error(
                        sprintf(
                            'Mapping column "%s" of "%s" to a type returning a binding type from getBindingType() '
                            . 'only is deprecated: it is ignored in 1.x and applied in 2.0. Return it from '
                            . '%s::getMappedBindingType() to apply it now, or return null '
                            . 'to keep the current behavior.',
                            $typeAttribute->column,
                            $this->entity,
                            MappedBindingTypeInterface::class,
                        ),
                        E_USER_DEPRECATED,
                    );
                }

                $types[$typeAttribute->column] = $type;
            }
        } while ($reflectionClass = $reflectionClass->getParentClass());

        return $types;
    }

    /**
     * Retrieve hidden columns.
     *
     * @return array
     * @throws OrmException
     */
    protected function retrieveHidden(): array
    {
        $hidden = [];
        $reflectionClass = $this->getClass();

        do {
            $attributes = $reflectionClass->getAttributes(
                Hidden::class,
                ReflectionAttribute::IS_INSTANCEOF
            );

            foreach ($attributes as $attribute) {
                $hidden = array_merge($attribute->newInstance()->columns, $hidden);
            }
        } while ($reflectionClass = $reflectionClass->getParentClass());

        return $hidden;
    }

    /**
     * Retrieve version column.
     *
     * The hierarchy is walked child first: the nearest declaration wins.
     *
     * @return string|null
     * @throws OrmException
     */
    protected function retrieveVersion(): ?string
    {
        $reflectionClass = $this->getClass();

        do {
            $attributes = $reflectionClass->getAttributes(Version::class, ReflectionAttribute::IS_INSTANCEOF);

            if (count($attributes) === 1) {
                return reset($attributes)->newInstance()->column;
            }
        } while ($reflectionClass = $reflectionClass->getParentClass());

        return null;
    }

    /**
     * Retrieve mapper class.
     *
     * @return string
     * @throws OrmException
     */
    protected function retrieveMapper(): string
    {
        $reflectionClass = $this->getClass();
        $mapper = null;

        do {
            $attributes = $reflectionClass->getAttributes(
                Attributes\Mapper::class,
                ReflectionAttribute::IS_INSTANCEOF
            );

            if (count($attributes) === 1) {
                $mapper = reset($attributes)->newInstance()->mapper;
            }
        } while (null === $mapper && $reflectionClass = $reflectionClass->getParentClass());

        if (!is_a($mapper, Mapper::class, true)) {
            throw new OrmException(
                sprintf(
                    'Defined mapper of "%s" entity must implement "%s" interface',
                    $this->entity,
                    Mapper::class
                )
            );
        }

        return (string)$mapper;
    }

    /**
     * Retrieve table.
     *
     * @return string[]
     * @throws OrmException
     */
    protected function retrieveTable(): array
    {
        $reflectionClass = $this->getClass();
        $tableAttribute = null;

        do {
            $attributes = $reflectionClass->getAttributes(
                Attributes\Table::class,
                ReflectionAttribute::IS_INSTANCEOF
            );

            if (count($attributes) === 1) {
                /** @var Attributes\Table $tableAttribute */
                $tableAttribute = reset($attributes)->newInstance();
            }
        } while (null === $tableAttribute && $reflectionClass = $reflectionClass->getParentClass());

        // Deduct table name with class name
        if (null === $tableAttribute) {
            $tableName = $this->getClass()->getShortName();
            if (false !== ($dotPos = strrpos($tableName, '.'))) {
                $tableName = substr($tableName, 0, $dotPos);
            }
            $tableName = b_snake_case($tableName);

            $tableAttribute = new Attributes\Table($tableName);
        }

        return [
            'table' => $tableAttribute->table,
            'schema' => $tableAttribute->schema,
            'connection' => $tableAttribute->connection,
        ];
    }

    /**
     * Retrieve primary.
     *
     * @return string[]|null
     * @throws OrmException
     */
    protected function retrievePrimary(): ?array
    {
        $primary = null;
        $reflectionClass = $this->getClass();

        do {
            $attributes = $reflectionClass->getAttributes(
                Primary::class,
                ReflectionAttribute::IS_INSTANCEOF
            );

            foreach ($attributes as $attribute) {
                $primary = array_merge($attribute->newInstance()->columns, $primary ?? []);
            }
        } while ($reflectionClass = $reflectionClass->getParentClass());

        return $primary;
    }

    ///////////////
    /// GETTERS ///
    ///////////////

    /**
     * __get PHP magic method.
     *
     * @param string $name
     *
     * @return string|array
     * @throws OrmException|SchemaException
     */
    public function __get(string $name): string|array
    {
        return match ($name) {
            'class' => $this->entity,
            'mapper' => $this->mapper,
            'table' => $this->getTable()->getName(),
            'schema' => $this->getTable()->getSchemaName(),
            'connection' => $this->getTable()->getSchema()->getConnection(),
            'hidden' => $this->hidden,
        };
    }

    /**
     * Get entity class name.
     *
     * @return class-string<T>
     */
    public function getName(): string
    {
        return $this->entity;
    }

    /**
     * Get mapper class name.
     *
     * @return string
     */
    public function getMapperName(): string
    {
        return $this->mapper;
    }

    /**
     * Get reflection of class.
     *
     * @return ReflectionClass
     * @throws OrmException
     */
    public function getClass(): ReflectionClass
    {
        try {
            return $this->reflection ?? $this->reflection = new ReflectionClass($this->entity);
        } catch (ReflectionException $e) {
            throw new OrmException(sprintf('Unable to do reflection of "%s" entity class', $this->entity), 0, $e);
        }
    }

    /**
     * Get property.
     *
     * @param string $name
     * @param string|null $class
     *
     * @return ReflectionProperty
     * @throws OrmException
     */
    public function getProperty(string $name, ?string $class = null): ReflectionProperty
    {
        try {
            if (null === $class) {
                $propertyReflection = $this->getClass()->getProperty($name);
                PHP_VERSION_ID < 80100 && $propertyReflection->setAccessible(true);

                return $propertyReflection;
            }

            $propertyReflection = new ReflectionProperty($class, $name);
            PHP_VERSION_ID < 80100 && $propertyReflection->setAccessible(true);

            return $propertyReflection;
        } catch (ReflectionException $e) {
            throw new OrmException(sprintf('Unable to get property "%s" of entity "%s"', $name, $this->entity), 0, $e);
        }
    }

    /**
     * Get Hector data.
     *
     * @param Entity $entity
     *
     * @return EntityData
     */
    public function getHectorData(Entity $entity): EntityData
    {
        $classReflection = new ReflectionClass(Entity::class);
        $propertyReflection = $classReflection->getProperty('_hectorData');
        PHP_VERSION_ID < 80100 && $propertyReflection->setAccessible(true);

        if ($propertyReflection->isInitialized($entity)) {
            return $propertyReflection->getValue($entity);
        }

        $hectorData = new EntityData($entity);
        $propertyReflection->setValue($entity, $hectorData);

        return $hectorData;
    }

    /**
     * Get table.
     *
     * @return Table
     * @throws OrmException
     */
    public function getTable(): Table
    {
        $orm = $this->currentOrm();

        try {
            // Cache the resolved table: getTable() is called very frequently (every query
            // build, hydration, persist and relationship resolution) and each resolution is a
            // schema-container lookup. The `??` already intended this; the assignment was missing.
            return $this->tableInstance ??=
                $orm->getSchemaContainer()->getTable($this->table, $this->schema, $this->connection);
        } catch (NotFoundException $e) {
            throw new OrmException(
                sprintf('Table "%s" not found for entity "%s"', $this->table, $this->entity),
                0,
                $e
            );
        }
    }

    /**
     * Get primary index.
     *
     * @return Index|null
     * @throws OrmException
     */
    public function getPrimaryIndex(): ?Index
    {
        if (null !== $this->primaryColumns) {
            if (empty($this->primaryColumns)) {
                return null;
            }

            return new Index(
                Index::PRIMARY,
                Index::PRIMARY,
                $this->primaryColumns,
                $this->getTable(),
            );
        }

        return $this->getTable()->getPrimaryIndex();
    }

    /**
     * Get mapper.
     *
     * @return Mapper
     * @throws OrmException
     */
    public function getMapper(): Mapper
    {
        return Orm::get()->getMapper($this->entity);
    }

    /**
     * Get hidden columns.
     *
     * @return array
     */
    public function getHidden(): array
    {
        return $this->hidden;
    }

    /**
     * Get the version column declared with the Version attribute, validated against the schema.
     *
     * @return string|null
     * @throws OrmException if the version column cannot be managed by the ORM
     */
    public function getVersionColumn(): ?string
    {
        if (null === $this->version) {
            return null;
        }

        // Resolving the table first forgets a check made with a previous ORM.
        $table = $this->getTable();
        if (true === $this->versionValidated) {
            return $this->version;
        }

        $reason = null;

        if (false === $table->hasColumn($this->version)) {
            $reason = 'does not exist';
        } elseif (!in_array(strtolower($table->getColumn($this->version)->getType()), self::INTEGER_TYPES, true)) {
            $reason = 'must be an integer column';
        } elseif (true === $table->getColumn($this->version)->isGenerated()) {
            $reason = 'cannot be a generated column';
        } elseif (null === ($primaryIndex = $this->getPrimaryIndex())) {
            $reason = 'requires a primary key on the entity';
        } elseif (in_array($this->version, $primaryIndex->getColumnsName(), true)) {
            $reason = 'cannot be part of the primary key';
        }

        if (null !== $reason) {
            throw new OrmException(
                sprintf('Version column "%s" of "%s" entity %s', $this->version, $this->entity, $reason)
            );
        }

        $this->versionValidated = true;

        return $this->version;
    }

    /**
     * Get type.
     *
     * @param string $column
     *
     * @return TypeInterface|null
     * @throws OrmException
     */
    public function getType(string $column): ?TypeInterface
    {
        try {
            if (array_key_exists($column, $this->types)) {
                return $this->withStorageTimezone($column, $this->types[$column]);
            }

            $types = Orm::get()->getTypes();
            $type = $this->getTable()->getColumn($column)->getType();
            if (false === $types->has($type)) {
                return new StringType();
            }

            return $this->withStorageTimezone($column, $types->get($type));
        } catch (Exception $exception) {
            throw new OrmException(sprintf('Type error for column %s', $column), previous: $exception);
        }
    }

    /**
     * Give the schema value of a column the binding type its mapped type opted in for, to use it as a query value.
     *
     * Only a {@see MappedBindingTypeInterface} is honored: TypeInterface::getBindingType() alone is not applied.
     * A value with a binding type is no longer a scalar: do not compare it or use it as an array key.
     *
     * @param string $column
     * @param mixed $value
     *
     * @return mixed
     * @throws OrmException
     * @internal
     */
    public function bindValue(string $column, mixed $value): mixed
    {
        $bindingType = is_scalar($value) ? self::getMappedBindingType($this->getType($column)) : null;
        if (null === $bindingType) {
            return $value;
        }

        return new BoundValue($value, $bindingType);
    }

    /**
     * Get the binding type a mapped type opted in for.
     */
    private static function getMappedBindingType(TypeInterface $type): ?int
    {
        return $type instanceof MappedBindingTypeInterface ? $type->getMappedBindingType() : null;
    }

    /**
     * Give the storage timezone of the connection of the entity to a type able to receive one.
     *
     * A connection without timezone leaves the type as is, and so does a `DATE` column:
     * a date without time has no timezone to be converted to.
     *
     * @param string $column
     * @param TypeInterface $type
     *
     * @return TypeInterface
     * @throws OrmException
     */
    private function withStorageTimezone(string $column, TypeInterface $type): TypeInterface
    {
        if (!$type instanceof StorageTimezoneAwareInterface) {
            return $type;
        }

        $table = $this->getTable();
        $timezone = Orm::get()->getConnection($table->getSchema()->getConnection())->getTimezone();
        if (null === $timezone) {
            return $type;
        }

        // Reuse the type of the column while its source and the timezone are the same.
        [$source, $sourceTimezone, $storageType] = $this->storageTypes[$column] ?? [null, null, null];
        if ($type === $source && $timezone === $sourceTimezone) {
            return $storageType;
        }

        $storageType = $type;
        if (false === $table->hasColumn($column) || 'date' !== $table->getColumn($column)->getType()) {
            $storageType = $type->withStorageTimezone($timezone);
        }
        $this->storageTypes[$column] = [$type, $timezone, $storageType];

        return $storageType;
    }

    /**
     * Get the current ORM, forgetting what was resolved with another one.
     *
     * Reflections are kept for the whole process, whereas the ORM can be created again (e.g. between tests).
     *
     * @return Orm
     * @throws OrmException
     */
    private function currentOrm(): Orm
    {
        $orm = Orm::get();
        if ($orm === $this->resolvedWith?->get()) {
            return $orm;
        }

        $this->resolvedWith = WeakReference::create($orm);
        $this->tableInstance = null;
        $this->versionValidated = false;
        $this->storageTypes = [];

        return $orm;
    }

    /////////////////
    /// INSTANCES ///
    /////////////////

    public function newInstance(): Entity
    {
        return new $this->entity();
    }

    /**
     * New instance of mapper.
     *
     * @param EntityStorage $storage
     *
     * @return Mapper
     */
    public function newInstanceOfMapper(EntityStorage $storage): Mapper
    {
        return new $this->mapper($this->entity, $storage);
    }
}
