<?php
/*
 * This file is part of Hector ORM.
 *
 * @license   https://opensource.org/licenses/MIT MIT License
 * @copyright 2026 Ronan GIRON
 * @author    Ronan GIRON <https://github.com/ElGigi>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, to the root.
 */

declare(strict_types=1);

namespace Hector\Orm\Tests\Relationship;

use Closure;
use Hector\Connection\Connection;
use Hector\Orm\Attributes as OrmAttribute;
use Hector\Orm\Collection\Collection;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Entity\PivotData;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Orm\Relationship\ManyToMany;
use Hector\Query\Statement\Quoted;
use Hector\Schema\Generator\Sqlite;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class ManyToManyPivotKeysTest extends TestCase
{
    private Connection $connection;
    private ?Orm $previousOrm;
    private array $previousReflections;

    protected function setUp(): void
    {
        $this->previousOrm = Orm::$instance;
        Orm::$instance = null;
        $reflections = new ReflectionProperty(ReflectionEntity::class, 'reflections');
        PHP_VERSION_ID < 80100 && $reflections->setAccessible(true);
        $this->previousReflections = $reflections->getValue();
        $reflections->setValue(null, []);

        $this->connection = new Connection('sqlite::memory:');
        $this->connection->execute('PRAGMA foreign_keys = ON');
        $this->connection->execute('CREATE TABLE pivot_user (id INTEGER PRIMARY KEY, name TEXT)');
        $this->connection->execute('CREATE TABLE pivot_role (id INTEGER PRIMARY KEY, name TEXT)');
        $this->connection->execute(
            'CREATE TABLE pivot_user_role (user_id INTEGER REFERENCES pivot_user(id), '
            . 'role_id INTEGER REFERENCES pivot_role(id), note TEXT, "1" INTEGER, weight INTEGER DEFAULT 0, '
            . 'note_length INTEGER GENERATED ALWAYS AS (length(note)), PRIMARY KEY (user_id, role_id))',
        );
        $this->connection->execute("INSERT INTO pivot_user VALUES (1, 'u1'), (2, 'u2')");
        $this->connection->execute("INSERT INTO pivot_role VALUES (1, 'r1'), (2, 'r2'), (3, 'r3')");
        $this->connection->execute(
            "INSERT INTO pivot_user_role (user_id, role_id, note) VALUES (1, 1, 'old'), (2, 3, 'other')",
        );

        new Orm($this->connection, (new Sqlite($this->connection))->generateSchemas('main'));
    }

    protected function tearDown(): void
    {
        Orm::$instance = $this->previousOrm;
        $reflections = new ReflectionProperty(ReflectionEntity::class, 'reflections');
        PHP_VERSION_ID < 80100 && $reflections->setAccessible(true);
        $reflections->setValue(null, $this->previousReflections);
    }

    public static function loadingProvider(): iterable
    {
        yield 'lazy' => [false];
        yield 'eager' => [true];
    }

    /**
     * @dataProvider loadingProvider
     */
    public function testSharedRoleKeepsPivotKeysAndExtrasPerUser(bool $eager): void
    {
        $this->connection->execute('UPDATE pivot_user_role SET role_id = 3, "1" = user_id * 10');
        $users = $eager
            ? PivotKeyUser::query()->orderBy('id')->with(['roles'])->all()
            : [PivotKeyUser::find(1), PivotKeyUser::find(2)];

        $this->assertCount(1, $users[0]->roles);
        $this->assertCount(1, $users[1]->roles);
        $first = $users[0]->roles[0]->getPivot();
        $second = $users[1]->roles[0]->getPivot();
        $this->assertEquals(
            [['user_id' => 1, 'role_id' => 3], ['note' => 'old', 1 => 10, 'weight' => 0, 'note_length' => 3]],
            [$first->getKeys(), $first->getData()],
        );
        $this->assertEquals(
            [['user_id' => 2, 'role_id' => 3], ['note' => 'other', 1 => 20, 'weight' => 0, 'note_length' => 5]],
            [$second->getKeys(), $second->getData()],
        );
    }

    public function testMissingOwnerMappingIsRejected(): void
    {
        $this->connection->execute('UPDATE pivot_user_role SET user_id = 2, role_id = 1 WHERE user_id = 1');
        Orm::get()->getMapper(PivotKeyUser::class)->getRelationships()
            ->belongsToMany(PivotKeyRole::class, 'inferred', 'pivot_user_role', null, ['role_id' => 'id']);

        // The inferred "id" owner key is not a pivot column: it must not resolve against the role table.
        $this->expectException(OrmException::class);
        PivotKeyUser::find(1)->getRelated()->getBuilder('inferred')->all();
    }

    public static function overriddenBuilderProvider(): iterable
    {
        yield 'extending the pivot join' => [PivotKeyOrderedManyToMany::class, [2, 1]];
        yield 'replacing the pivot join' => [PivotKeyUnaliasedManyToMany::class, [1, 2]];
    }

    /**
     * @dataProvider overriddenBuilderProvider
     */
    public function testSubclassOverridingNewBuilderStillLoads(string $class, array $expected): void
    {
        $this->connection->execute('INSERT INTO pivot_user_role (user_id, role_id) VALUES (1, 2), (2, 1)');
        $relationship = new $class(
            'roles',
            PivotKeyUser::class,
            PivotKeyRole::class,
            'pivot_user_role',
            ['id' => 'user_id'],
            ['role_id' => 'id'],
        );

        $this->assertSame($expected, $this->ids($relationship->getBuilder(PivotKeyUser::find(1))->all()));
    }

    public function testOwnerKeysSelectedUnderOtherAliasesStillMatchTheirOwner(): void
    {
        $relationship = new PivotKeyRenamedManyToMany(
            'roles',
            PivotKeyUser::class,
            PivotKeyRole::class,
            'pivot_user_role',
            ['id' => 'user_id'],
            ['role_id' => 'id'],
        );
        $first = PivotKeyUser::find(1);
        $second = PivotKeyUser::find(2);

        $relationship->get($first, $second);

        $this->assertSame([1], $this->ids($first->getRelated()->get('roles')));
        $this->assertSame([3], $this->ids($second->getRelated()->get('roles')));
    }

    public static function scopedLoadingProvider(): iterable
    {
        yield 'builder' => [static fn(): iterable => PivotKeyUser::find(1)->getRelated()->getBuilder('scoped')->all()];
        yield 'lazy' => [static fn(): iterable => PivotKeyUser::find(1)->scoped];
        yield 'eager' => [static fn(): iterable => PivotKeyUser::query()->with(['scoped'])->find(1)->scoped];
    }

    /**
     * @dataProvider scopedLoadingProvider
     */
    public function testOwnerIsMatchedOnThePivotJoinOfTheRelationship(Closure $load): void
    {
        // The query of the roles already joins the pivot table, before the relationship adds its own join.
        $this->connection->execute("INSERT INTO pivot_user_role (user_id, role_id, note) VALUES (1, 3, 'mine')");
        Orm::get()->getMapper(PivotKeyUser::class)->getRelationships()->belongsToMany(
            PivotKeyScopedRole::class,
            'scoped',
            'pivot_user_role',
            ['id' => 'user_id'],
            ['role_id' => 'id'],
        );

        $pivots = [];
        foreach ($load() as $role) {
            $pivots[] = [(int)$role->getPivot()->getKeys()['user_id'], $role->getPivot()->getData()['note']];
        }
        sort($pivots);

        // Role 3 is returned once per owner joined by its query, always with the pivot of user 1.
        $this->assertSame([[1, 'mine'], [1, 'mine'], [1, 'old']], $pivots);
    }

    public function testOwnerKeyIsNotResolvedAgainstTheTarget(): void
    {
        $this->alterSchema('ALTER TABLE pivot_role ADD COLUMN user_id INTEGER DEFAULT 2');

        $roles = PivotKeyUser::find(1)->roles;
        $this->assertCount(1, $roles);
        $this->assertSame('r1', $roles[0]->name);
    }

    public function testReattachedRoleKeepsInMemoryThePivotItWasLoadedThrough(): void
    {
        $role = PivotKeyUser::find(2)->roles[0];
        $user = PivotKeyUser::find(1);
        $user->roles[] = $role;
        $user->save();

        // An entity carries a single pivot: until the relation is reloaded, the one of its previous link.
        $this->assertSame($role, $user->roles[1]);
        $this->assertEquals(['user_id' => 2, 'role_id' => 3], $role->getPivot()->getKeys());
        $this->assertSame('other', $role->getPivot()->getData()['note']);

        // The new link holds its own values: nothing is copied from the previous one.
        $this->assertSame(
            [
                ['user_id' => 1, 'role_id' => 1, 'note' => 'old'],
                ['user_id' => 1, 'role_id' => 3, 'note' => null],
                ['user_id' => 2, 'role_id' => 3, 'note' => 'other'],
            ],
            $this->rows(),
        );
        $reloaded = PivotKeyUser::find(1)->roles[1]->getPivot();
        $this->assertEquals(['user_id' => 1, 'role_id' => 3], $reloaded->getKeys());
        $this->assertNull($reloaded->getData()['note']);
    }

    public function testHeldCollectionKeepsTrackingChangesAcrossSaves(): void
    {
        $user = PivotKeyUser::find(1);
        $roles = $user->roles;
        $roles[] = PivotKeyUser::find(2)->roles[0];
        $user->save();

        $roles[] = PivotKeyRole::find(2);
        $user->save();

        $this->assertSame($roles, $user->roles);
        $this->assertSame([1, 3, 2], $this->ids($roles));
        $this->assertSame([1, 2, 3], $this->roleIds(1));
        $this->assertSame([3], $this->roleIds(2));
    }

    public function testLinkingASeparateCollectionKeepsPendingChangesOfTheLoadedRelation(): void
    {
        $user = PivotKeyUser::find(1);
        $roles = $user->roles;
        $roles[] = PivotKeyRole::find(2);
        unset($roles[0]);

        $relationship = Orm::get()->getMapper(PivotKeyUser::class)->getRelationships()->get('roles');
        $relationship->linkNative($user, new Collection([PivotKeyUser::find(2)->roles[0]]));
        $this->assertSame($roles, $user->roles);
        $this->assertSame([1, 3], $this->roleIds(1));

        $user->save();
        $this->assertSame([2, 3], $this->roleIds(1));
        $this->assertSame([2, 3], $this->ids($roles));
    }

    public static function collapsedRowsProvider(): iterable
    {
        yield 'grouped relationship' => [
            static fn(ManyToMany $grants, PivotKeyUser $user): Builder => $grants
                ->groupBy('main.id')
                ->getBuilder($user),
        ];
        yield 'grouped builder' => [
            static fn(ManyToMany $grants, PivotKeyUser $user): Builder => $grants
                ->getBuilder($user)
                ->groupBy('main.id'),
        ];
        yield 'distinct builder' => [
            static fn(ManyToMany $grants, PivotKeyUser $user): Builder => $grants
                ->getBuilder($user)
                ->distinct(),
        ];
        yield 'relation condition in a closure' => [
            static function (ManyToMany $grants, PivotKeyUser $user): Builder {
                Orm::get()->getMapper(PivotKeyRole::class)->getRelationships()->belongsToMany(
                    PivotKeyUser::class,
                    'users',
                    'pivot_user_role',
                    ['id' => 'role_id'],
                    ['user_id' => 'id'],
                );

                // The condition only makes the query distinct while it is rendered.
                return $grants->getBuilder($user)->resetWhere()->where(
                    static fn($where) => $where->where('users.name', 'u1'),
                );
            },
        ];
    }

    /**
     * @dataProvider collapsedRowsProvider
     */
    public function testRowsStandingForSeveralLinksOnlyExposeTheOwnerKey(Closure $builder): void
    {
        // Without a unique key, several links may share the same pair.
        $this->alterSchema('CREATE TABLE pivot_user_grant (user_id INTEGER, role_id INTEGER, note TEXT)');
        $this->connection->execute("INSERT INTO pivot_user_grant VALUES (1, 1, 'first'), (1, 1, 'second')");
        $grants = Orm::get()->getMapper(PivotKeyUser::class)->getRelationships()->belongsToMany(
            PivotKeyRole::class,
            'grants',
            'pivot_user_grant',
            ['id' => 'user_id'],
            ['role_id' => 'id'],
        );
        $user = PivotKeyUser::find(1);
        $this->assertCount(2, $grants->getBuilder($user)->all());

        $roles = $builder($grants, $user)->all();
        $this->assertCount(1, $roles);
        $this->assertEquals(['user_id' => 1], $roles[0]->getPivot()->getKeys());
        $this->assertSame([], $roles[0]->getPivot()->getData());
    }

    public static function ownerOnlyReadProvider(): iterable
    {
        yield 'distinct' => [static fn(Builder $builder): Builder => $builder->distinct()];
        yield 'grouped' => [static fn(Builder $builder): Builder => $builder->groupBy('main.id')];
        yield 'reset where' => [static fn(Builder $builder): Builder => $builder->resetWhere()->where('user_id', 1)];
    }

    /**
     * @dataProvider ownerOnlyReadProvider
     */
    public function testSameLinkIsEqualWhateverThePivotKeysRead(Closure $read): void
    {
        $this->connection->execute("INSERT INTO pivot_user_role (user_id, role_id, note) VALUES (2, 1, 'shared')");
        $user = PivotKeyUser::find(1);
        $roles = $user->roles;
        $ownerOnly = $read($user->getRelated()->getBuilder('roles'))->all();
        $this->assertEquals(['user_id' => 1], $ownerOnly[0]->getPivot()->getKeys());

        $this->assertTrue($roles[0]->isEqualTo($ownerOnly[0]));
        $this->assertTrue($ownerOnly[0]->isEqualTo($roles[0]));
        $this->assertTrue($roles->contains($ownerOnly[0]));

        // The same role linked to another owner is another link, in both directions.
        $otherOwner = PivotKeyUser::find(2)->roles[0];
        $this->assertSame(1, (int)$otherOwner->id);
        $this->assertFalse($otherOwner->isEqualTo($ownerOnly[0]));
        $this->assertFalse($ownerOnly[0]->isEqualTo($otherOwner));

        Orm::get()->getMapper(PivotKeyUser::class)->getRelationships()->get('roles')->linkNative($user, $ownerOnly);
        $this->assertSame([1], $this->ids($user->roles));
        $this->assertSame([1], $this->roleIds(1));
    }

    public function testTargetColumnNamedLikeAPivotAliasKeepsItsValue(): void
    {
        $this->alterSchema('ALTER TABLE pivot_role ADD COLUMN PIVOT_DATA_note INTEGER DEFAULT 80');

        // Fetched under the same name, the pivot note would overwrite the role field.
        $role = PivotKeyUser::find(1)->roles[0];
        $this->assertEquals(80, $role->PIVOT_DATA_note);
        $this->assertEquals(['user_id' => 1, 'role_id' => 1], $role->getPivot()->getKeys());
        // As before, a column with a pivot prefix is read as pivot data, whatever its table.
        $this->assertEquals(80, $role->getPivot()->getData()['note']);
    }

    public function testTargetColumnOnlySharingAPivotPrefixIsHydrated(): void
    {
        $this->alterSchema('ALTER TABLE pivot_role ADD COLUMN PIVOT_DATA_rank INTEGER DEFAULT 80');

        $this->assertEquals(80, PivotKeyUser::find(1)->roles[0]->PIVOT_DATA_rank);
    }

    /**
     * @dataProvider loadingProvider
     */
    public function testDottedPivotColumnIsReadAsASingleIdentifier(bool $eager): void
    {
        $this->alterSchema('ALTER TABLE pivot_user_role ADD COLUMN "audit.by" TEXT DEFAULT \'admin\'');
        $user = $eager ? PivotKeyUser::query()->with(['roles'])->find(1) : PivotKeyUser::find(1);

        $this->assertSame('admin', $user->roles[0]->getPivot()->getData()['audit.by']);
    }

    public function testDottedPivotColumnIsWrittenAsASingleIdentifier(): void
    {
        $this->alterSchema('ALTER TABLE pivot_user_role ADD COLUMN "audit.by" TEXT DEFAULT \'admin\'');
        $role = PivotKeyUser::find(2)->roles[0];
        $role->getPivot()->setData(['audit.by' => 'attached']);
        $user = PivotKeyUser::find(1);
        $user->roles[0]->getPivot()->setData(['audit.by' => 'updated']);
        $user->roles[] = $role;
        $user->save();

        $this->assertSame(
            ['updated', 'attached', 'admin'],
            array_column(
                $this->connection->fetchAll('SELECT "audit.by" FROM pivot_user_role ORDER BY user_id, role_id'),
                'audit.by',
            ),
        );
    }

    public function testPlainSavePreservesConcurrentPivotChange(): void
    {
        $user = PivotKeyUser::find(1);
        $this->assertCount(1, $user->roles);
        $this->connection->execute("UPDATE pivot_user_role SET note = 'concurrent' WHERE user_id = 1");
        $user->save();

        $this->assertSame('concurrent', $this->rows()[0]['note']);
    }

    public function testMergedPivotDataOnlyWritesSuppliedColumns(): void
    {
        $user = PivotKeyUser::find(1);
        $pivot = $user->roles[0]->getPivot();
        $pivot->setData(['weight' => 7], replace: false);
        $this->assertSame('old', $pivot->getData()['note']);

        $this->connection->execute("UPDATE pivot_user_role SET note = 'concurrent' WHERE user_id = 1");
        $user->save();

        $this->assertEquals(
            ['note' => 'concurrent', 'weight' => 7],
            $this->connection->fetchOne('SELECT note, weight FROM pivot_user_role WHERE user_id = 1'),
        );
    }

    public static function pivotDataProvider(): iterable
    {
        yield 'source key with extra' => [['user_id' => 2, 'note' => 'new'], true];
        yield 'target key with extra' => [['role_id' => 2, 'note' => 'new'], true];
        yield 'both keys with extra' => [['user_id' => 2, 'role_id' => 2, 'note' => 'new'], true];
        yield 'uppercase key with extra' => [['USER_ID' => 2, 'note' => 'new'], true];
        yield 'numeric tuple matching a column name' => [[1 => ['user_id', 2], 'note' => 'new'], true];
        yield 'generated column with extra' => [['note_length' => 42, 'note' => 'new'], true];
        yield 'keys only' => [['user_id' => 2, 'role_id' => 2], false];
    }

    /**
     * @dataProvider pivotDataProvider
     */
    public function testExistingLinkPreservesKeys(array $data, bool $hasExtra): void
    {
        $user = PivotKeyUser::find(1);
        $user->roles[0]->getPivot()->setData($data);
        $user->save();

        $this->assertSame(
            [
                ['user_id' => 1, 'role_id' => 1, 'note' => $hasExtra ? 'new' : 'old'],
                ['user_id' => 2, 'role_id' => 3, 'note' => 'other'],
            ],
            $this->rows(),
        );
    }

    /**
     * @dataProvider pivotDataProvider
     */
    public function testNewLinkPreservesKeys(array $data, bool $hasExtra): void
    {
        $role = PivotKeyUser::find(2)->roles[0];
        $role->getPivot()->setData($data);
        $user = PivotKeyUser::find(1);
        $user->roles[] = $role;
        $user->save();

        $this->assertSame(
            [
                ['user_id' => 1, 'role_id' => 1, 'note' => 'old'],
                ['user_id' => 1, 'role_id' => 3, 'note' => $hasExtra ? 'new' : null],
                ['user_id' => 2, 'role_id' => 3, 'note' => 'other'],
            ],
            $this->rows(),
        );
    }

    private function ids(iterable $entities): array
    {
        $ids = [];
        foreach ($entities as $entity) {
            $ids[] = (int)$entity->id;
        }

        return $ids;
    }

    private function roleIds(int $user): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT role_id FROM pivot_user_role WHERE user_id = ? ORDER BY role_id',
            [$user],
        );

        return array_map('intval', array_column([...$rows], 'role_id'));
    }

    private function alterSchema(string $statement): void
    {
        $this->connection->execute($statement);
        Orm::$instance = null;
        new Orm($this->connection, (new Sqlite($this->connection))->generateSchemas('main'));
    }

    private function rows(): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT user_id, role_id, note FROM pivot_user_role ORDER BY user_id, role_id',
        );

        foreach ($rows as $index => $row) {
            $rows[$index]['user_id'] = (int)$row['user_id'];
            $rows[$index]['role_id'] = (int)$row['role_id'];
        }

        return $rows;
    }
}

#[OrmAttribute\Table('pivot_user')]
#[OrmAttribute\BelongsToMany(
    PivotKeyRole::class,
    'roles',
    'pivot_user_role',
    ['id' => 'user_id'],
    ['role_id' => 'id'],
)]
class PivotKeyUser extends MagicEntity
{
}

#[OrmAttribute\Table('pivot_role')]
class PivotKeyRole extends MagicEntity
{
}

class PivotKeyOrderedManyToMany extends ManyToMany
{
    protected function newBuilder(): Builder
    {
        return parent::newBuilder()->orderBy('main.id', 'DESC');
    }
}

class PivotKeyUnaliasedManyToMany extends ManyToMany
{
    protected function newBuilder(): Builder
    {
        return PivotKeyRole::query()
            ->innerJoin('pivot_user_role', 'pivot_user_role.role_id = main.id')
            ->orderBy('main.id');
    }
}

class PivotKeyRenamedManyToMany extends ManyToMany
{
    protected function newBuilder(): Builder
    {
        return PivotKeyRole::query()
            ->innerJoin('pivot_user_role', 'pivot_user_role.role_id = main.id')
            ->withPivotColumn('pivot_user_role.user_id', PivotData::PIVOT_KEY_PREFIX . 'owner')
            ->orderBy('main.id');
    }
}

#[OrmAttribute\Table('pivot_role')]
class PivotKeyScopedRole extends MagicEntity
{
    public static function query(): Builder
    {
        return parent::query()->innerJoin(new Quoted('main.pivot_user_role'), 'scope.role_id = main.id', 'scope');
    }
}
