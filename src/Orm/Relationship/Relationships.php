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

namespace Hector\Orm\Relationship;

use Countable;
use Hector\Orm\Assert\EntityAssert;
use Hector\Orm\Attributes\MorphTo as MorphToAttribute;
use Hector\Orm\Attributes\RelationshipAttribute;
use Hector\Orm\Entity\Entity;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Exception\RelationException;
use Throwable;

class Relationships implements Countable
{
    use EntityAssert;

    private ReflectionEntity $entity;
    private array $list = [];
    /** @var array<string, true> Non-parent BelongsTo declarations already diagnosed by this registry. */
    private array $deprecatedBelongsTo = [];
    /** @var array<string, RelationshipAttribute> */
    private array $declarations = [];
    /** @var array<string, int> Positions of this registry's active declarations in the shared path. */
    private array $resolving = [];
    /** @var list<string> Dependency path shared by synchronous resolution across mappers. */
    private static array $resolutionPath = [];

    /**
     * Relationships constructor.
     *
     * @param string $entity
     *
     * @throws OrmException
     */
    public function __construct(string $entity)
    {
        $this->entity = ReflectionEntity::get($entity);
    }

    /**
     * @inheritDoc
     */
    public function count(): int
    {
        return count($this->list + $this->declarations);
    }

    /**
     * Register an attribute without constructing its relationship.
     *
     * @internal
     */
    public function addDeclaration(RelationshipAttribute $attribute): void
    {
        $declared = $this->declarations[$attribute->name] ?? null;

        if ($attribute instanceof MorphToAttribute && $declared instanceof MorphToAttribute) {
            $declared->addSibling($attribute);

            return;
        }

        // Only polymorphic targets may share a name: another relationship would silently replace them.
        if (null !== $declared && ($attribute instanceof MorphToAttribute || $declared instanceof MorphToAttribute)) {
            throw new RelationException(sprintf(
                'Relationship "%s" of entity "%s" cannot be both polymorphic and of another kind',
                $attribute->name,
                $this->entity->getName(),
            ));
        }

        $this->declarations[$attribute->name] = $attribute;
        unset($this->list[$attribute->name]);
    }

    /**
     * Get relationship.
     *
     * @param string $name
     *
     * @return Relationship
     * @throws RelationException
     */
    public function get(string $name): Relationship
    {
        $this->assertExists($name);

        if (isset($this->resolving[$name])) {
            $path = array_slice(self::$resolutionPath, $this->resolving[$name]);
            $path[] = $this->entity->getName() . '.' . $name;

            throw RelationException::circularReference($path);
        }

        if (isset($this->list[$name])) {
            return $this->list[$name];
        }

        $this->resolving[$name] = count(self::$resolutionPath);
        self::$resolutionPath[] = $this->entity->getName() . '.' . $name;

        try {
            $relationship = $this->declarations[$name]->init($this);
            $this->list[$name] = $relationship;
            unset($this->declarations[$name]);

            return $relationship;
        } catch (Throwable $exception) {
            unset($this->list[$name]);

            throw $exception;
        } finally {
            array_pop(self::$resolutionPath);
            unset($this->resolving[$name]);
        }
    }

    /**
     * Get relationship with another entity.
     *
     * @param string $foreignEntity
     * @param string|null $name
     * @param array|null $columns
     *
     * @return Relationship
     * @throws RelationException
     */
    public function getWith(string $foreignEntity, ?string $name = null, ?array $columns = null): Relationship
    {
        // Given name so... more simple to found :)
        if (null !== $name) {
            $this->assertExists($name);
            $candidate = $this->list[$name] ?? $this->declarations[$name];
            if (false === in_array($foreignEntity, self::getTargets($candidate), true)) {
                throw RelationException::notFoundBetween($this->entity->getName(), $foreignEntity);
            }

            $relation = $this->get($name);

            if (true === in_array($foreignEntity, self::getTargets($relation), true)) {
                return $relation;
            }

            throw RelationException::notFoundBetween($this->entity->getName(), $foreignEntity);
        }

        $relationshipFounds = [];

        foreach ($this->list + $this->declarations as $relationshipName => $candidate) {
            // Same relationship entity
            if (false === in_array($foreignEntity, self::getTargets($candidate), true)) {
                continue;
            }

            // Inspect available column metadata before resolving a candidate. In particular,
            // an in-progress relationship with different columns is not a dependency of this lookup.
            if (null !== $columns) {
                $relationship = $candidate instanceof Relationship ? $candidate : $this->get((string)$relationshipName);
                if ($relationship->getSourceColumns() != $columns) {
                    continue;
                }
            }

            $relationshipFounds[] = (string)$relationshipName;
        }

        // If more than one result, it's ambiguous, and need to more descriptive
        if (count($relationshipFounds) > 1) {
            throw RelationException::ambiguous($this->entity->getName(), $foreignEntity);
        }

        // Return only result of relationship array
        if (count($relationshipFounds) === 1) {
            return $this->get(reset($relationshipFounds));
        }

        throw RelationException::notFoundBetween($this->entity->getName(), $foreignEntity);
    }

    /**
     * Get the target entities of a resolved or declared relationship: a polymorphic one may have several.
     *
     * @return list<string>
     */
    private static function getTargets(Relationship|RelationshipAttribute $candidate): array
    {
        if ($candidate instanceof MorphTo) {
            return $candidate->getTargetEntities();
        }

        if ($candidate instanceof MorphToAttribute) {
            return $candidate->getTargets();
        }

        return [$candidate instanceof Relationship ? $candidate->getTargetEntity() : $candidate->target];
    }

    /**
     * Exists?
     *
     * @param string $name
     *
     * @return bool
     */
    public function exists(string $name): bool
    {
        return array_key_exists($name, $this->list) || array_key_exists($name, $this->declarations);
    }

    /**
     * Assert exists.
     *
     * @param string $name
     *
     * @throws RelationException
     */
    public function assertExists(string $name): void
    {
        if ($this->exists($name)) {
            return;
        }

        throw RelationException::notFound($name, $this->entity->getName());
    }

    /**
     * Has many.
     *
     * @param string $target
     * @param string $name
     * @param array|null $columns
     * @param bool|null $orphanRemoval Null preserves historical orphan deletion until v2.
     *
     * @return OneToMany
     * @throws OrmException
     */
    public function hasMany(
        string $target,
        string $name,
        ?array $columns = null,
        ?bool $orphanRemoval = null,
    ): OneToMany
    {
        $this->assertEntity($target);

        return $this->list[$name] =
            new OneToMany(
                $name,
                $this->entity->getName(),
                $target,
                $columns,
                $orphanRemoval,
            );
    }

    /**
     * Has one.
     *
     * @param string $target
     * @param string $name
     * @param array|null $columns
     *
     * @return ManyToOne
     * @throws OrmException
     */
    public function hasOne(string $target, string $name, ?array $columns = null): ManyToOne
    {
        $this->assertEntity($target);

        return $this->list[$name] =
            new ManyToOne(
                $name,
                $this->entity->getName(),
                $target,
                $columns
            );
    }

    /**
     * Declare a scalar relationship with an explicit or inferred parent role.
     */
    public function oneToOne(
        string $target,
        string $name,
        ?array $columns = null,
        ?bool $isParent = null,
        ?bool $orphanRemoval = null,
    ): OneToOne {
        $this->assertEntity($target);

        return $this->list[$name] = new OneToOne(
            $name,
            $this->entity->getName(),
            $target,
            $columns,
            $isParent,
            $orphanRemoval,
        );
    }

    /**
     * Declare a single child on the target side, without implicit orphan deletion.
     */
    public function hasOneChild(
        string $target,
        string $name,
        ?array $columns = null,
        bool $orphanRemoval = false,
    ): OneToOne {
        return $this->oneToOne($target, $name, $columns, isParent: true, orphanRemoval: $orphanRemoval);
    }

    /**
     * Declare a polymorphic collection of children, identified among other parent types by a discriminator.
     *
     * @param array<string, string> $columns Source column to target column
     * @param array<string, int|string> $discriminator Target column to the value identifying this entity
     *
     * @throws OrmException
     */
    public function morphMany(
        string $target,
        string $name,
        array $columns,
        array $discriminator,
        bool $orphanRemoval = false,
    ): MorphMany {
        $this->assertEntity($target);

        return $this->list[$name] = new MorphMany(
            $name,
            $this->entity->getName(),
            $target,
            $columns,
            $discriminator,
            $orphanRemoval,
        );
    }

    /**
     * Declare a single polymorphic child, identified among other parent types by a discriminator.
     *
     * @param array<string, string> $columns Source column to target column
     * @param array<string, int|string> $discriminator Target column to the value identifying this entity
     *
     * @throws OrmException
     */
    public function morphOne(
        string $target,
        string $name,
        array $columns,
        array $discriminator,
        bool $orphanRemoval = false,
    ): MorphOne {
        $this->assertEntity($target);

        return $this->list[$name] = new MorphOne(
            $name,
            $this->entity->getName(),
            $target,
            $columns,
            $discriminator,
            $orphanRemoval,
        );
    }

    /**
     * Declare a target of a polymorphic reference; call again with the same name to add another target.
     *
     * @param array<string, string> $columns Source column to target column
     * @param array<string, int|string> $discriminator Source column to the value identifying the target
     *
     * @throws OrmException
     */
    public function morphTo(string $target, string $name, array $columns, array $discriminator): MorphTo
    {
        $this->assertEntity($target);

        $relationship = $this->list[$name] ?? null;
        if ($relationship instanceof MorphTo) {
            return $relationship->addType($target, $columns, $discriminator);
        }

        return $this->list[$name] = new MorphTo($name, $this->entity->getName(), $target, $columns, $discriminator);
    }

    /**
     * Structurally invert an explicitly named relationship on the target mapper.
     *
     * @throws OrmException
     */
    public function inverseOf(string $target, string $name, string $foreignName): Relationship
    {
        $targetReflection = ReflectionEntity::get($target);
        $source = $this->entity->getName();
        $target = $targetReflection->getName();
        $foreign = $targetReflection->getMapper()->getRelationships()->getWith($source, $foreignName);

        if ($foreign->getSourceEntity() !== $target) {
            throw new RelationException(sprintf(
                'Relationship "%s.%s" must originate from "%s" to be inverted as "%s.%s"',
                $target,
                $foreignName,
                $target,
                $source,
                $name,
            ));
        }

        $inverse = $foreign->reverse($name);
        if (
            $inverse === $foreign
            || $inverse->getName() !== $name
            || $inverse->getSourceEntity() !== $source
            || $inverse->getTargetEntity() !== $target
        ) {
            throw new RelationException(sprintf(
                'Relationship "%s.%s" returned an invalid inverse for "%s.%s"',
                $target,
                $foreignName,
                $source,
                $name,
            ));
        }

        // Inversion reuses structure, never the opposite declaration's read view.
        $inverse->resetWhere()->resetGroup()->resetHaving()->resetOrder()->resetLimit();

        // A new inversion must not acquire OneToMany's historical destructive default.
        if ($inverse instanceof OneToMany || ($inverse instanceof OneToOne && true === $inverse->isParent())) {
            $inverse->setOrphanRemoval(false);
        }

        return $this->list[$name] = $inverse;
    }

    /**
     * Belongs to.
     *
     * @param string $target
     * @param string $name
     * @param string|null $foreignName
     *
     * @return Relationship
     * @throws OrmException
     */
    public function belongsTo(string $target, string $name, ?string $foreignName = null): Relationship
    {
        $targetReflection = ReflectionEntity::get($target);

        /** @var Entity $target */
        $foreignRelationships = $targetReflection->getMapper()->getRelationships();
        $foreignRelationship = $foreignRelationships->getWith($this->entity->getName(), $foreignName);

        $relationship = $foreignRelationship->reverse($name);
        $nonParentReference = $relationship instanceof OneToMany
            || $relationship instanceof ManyToMany
            || ($relationship instanceof OneToOne && true === $relationship->isParent());

        if ($nonParentReference && !isset($this->deprecatedBelongsTo[$name])) {
            $this->deprecatedBelongsTo[$name] = true;
            trigger_error(sprintf(
                'BelongsTo "%s.%s" resolves to a collection or a parent-side relation; '
                . 'this usage is deprecated and will be rejected in v2. '
                . 'Use InverseOf(target: "%s", name: "%s", foreignName: "%s"). '
                . 'Specify orphanRemoval: true if preserving historical deletion of detached children.',
                $this->entity->getName(),
                $name,
                $targetReflection->getName(),
                $name,
                $foreignRelationship->getName(),
            ), E_USER_DEPRECATED);
        }

        return $this->list[$name] = $relationship;
    }

    /**
     * Belongs to many.
     *
     * @param string $target
     * @param string $name
     * @param string|null $pivotTable
     * @param array|null $columnsFrom
     * @param array|null $columnsTo
     *
     * @return ManyToMany
     * @throws OrmException
     */
    public function belongsToMany(
        string $target,
        string $name,
        ?string $pivotTable = null,
        ?array $columnsFrom = null,
        ?array $columnsTo = null
    ): ManyToMany {
        $this->assertEntity($target);

        return $this->list[$name] =
            new ManyToMany(
                $name,
                $this->entity->getName(),
                $target,
                $pivotTable,
                $columnsFrom,
                $columnsTo,
            );
    }

    /**
     * Declare a many-to-many relationship through a pivot table shared with other entities, whose rows are
     * identified by a discriminator.
     *
     * @param array<string, string> $columnsFrom Source column to pivot column
     * @param array<string, string> $columnsTo Pivot column to target column
     * @param array<string, int|string> $discriminator Pivot column to the value identifying the rows
     *
     * @throws OrmException
     */
    public function morphToMany(
        string $target,
        string $name,
        string $pivotTable,
        array $columnsFrom,
        array $columnsTo,
        array $discriminator,
    ): MorphToMany {
        $this->assertEntity($target);

        return $this->list[$name] = new MorphToMany(
            $name,
            $this->entity->getName(),
            $target,
            $pivotTable,
            $columnsFrom,
            $columnsTo,
            $discriminator,
        );
    }
}
