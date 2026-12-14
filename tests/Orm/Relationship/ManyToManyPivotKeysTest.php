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
use Hector\Connection\Log\LogEntry;
use Hector\Connection\Log\Logger;
use Hector\Orm\Attributes as OrmAttribute;
use Hector\Orm\Collection\Collection;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Entity\PivotData;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Orm;
use Hector\Orm\Query\Builder;
use Hector\Orm\Relationship\ManyToMany;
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

        $this->connection = new Connection('sqlite::memory:', logger: new Logger());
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

    public function testLoadedPivotRecordsItsTable(): void
    {
        $table = Orm::get()->getSchemaContainer()->getTable('pivot_user_role')->getFullName();
        $builder = PivotKeyUser::find(1)->getRelated()->getBuilder('roles');

        $this->assertSame($table, PivotKeyUser::find(1)->roles[0]->getPivot()->getTable());
        $this->assertSame($table, PivotKeyUser::query()->with(['roles'])->find(1)->roles[0]->getPivot()->getTable());
        $this->assertSame($table, $builder->all()[0]->getPivot()->getTable());
        $this->assertSame($table, $builder->get()->getPivot()->getTable());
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

    public function testOwnerKeyIsNotResolvedAgainstTheTarget(): void
    {
        $this->alterSchema('ALTER TABLE pivot_role ADD COLUMN user_id INTEGER DEFAULT 2');

        $roles = PivotKeyUser::find(1)->roles;
        $this->assertCount(1, $roles);
        $this->assertSame('r1', $roles[0]->name);
    }

    public function testReattachedRoleDoesNotExposeThePreviousLink(): void
    {
        $role = PivotKeyUser::find(2)->roles[0];
        $user = PivotKeyUser::find(1);
        $user->roles[] = $role;
        $user->save();

        $pivots = [];
        foreach ($user->roles as $loaded) {
            $pivots[] = $loaded->getPivot()->getKeys() + ['note' => $loaded->getPivot()->getData()['note']];
        }
        $this->assertEquals(
            [
                ['user_id' => 1, 'role_id' => 1, 'note' => 'old'],
                ['user_id' => 1, 'role_id' => 3, 'note' => null],
            ],
            $pivots,
        );
        $this->assertEquals(['user_id' => 2, 'role_id' => 3], $role->getPivot()->getKeys());
        $this->assertSame('other', $role->getPivot()->getData()['note']);
    }

    public function testSaveOfUnchangedLinksKeepsTheLoadedRelation(): void
    {
        $user = PivotKeyUser::find(1);
        $roles = $user->roles;
        $roles[0]->getPivot()->setData(['note' => 'new']);
        $queries = $this->queries(fn() => $user->save());

        // As before: refresh of the role, lookup and update of the link, refresh of the user.
        $this->assertSame($roles, $user->roles);
        $this->assertCount(4, $queries);
        $this->assertSame([], preg_grep('/ JOIN /', $queries));
    }

    public function testPivotOfUnknownOriginIsLeftUntouched(): void
    {
        $user = PivotKeyUser::find(1);
        $role = $user->roles[0];
        // As unserialized from a payload of a version that did not record the pivot table.
        ReflectionEntity::get(PivotKeyRole::class)->getHectorData($role)->setPivot(new PivotData(['user_id' => 1]));

        $this->assertSame([], preg_grep('/ JOIN /', $this->queries(fn() => $user->save())));
        $this->assertSame($role, $user->roles[0]);
    }

    public function testHeldCollectionKeepsTrackingChangesAfterAReattachment(): void
    {
        $user = PivotKeyUser::find(1);
        $roles = $user->roles;
        $role = PivotKeyUser::find(2)->roles[0];
        $roles[] = $role;
        $queries = $this->queries(fn() => $user->save());

        // Only the entry carrying the pivot of another link is replaced, by the single query added to the save.
        $this->assertCount(7, $queries);
        $this->assertCount(1, preg_grep('/ JOIN /', $queries));
        $this->assertSame($roles, $user->roles);
        $this->assertSame([1, 3], $this->ids($roles));
        $this->assertEquals(['user_id' => 1, 'role_id' => 3], $roles[1]->getPivot()->getKeys());
        $this->assertEquals(['user_id' => 2, 'role_id' => 3], $role->getPivot()->getKeys());

        $roles[] = PivotKeyRole::find(2);
        $this->assertSame([], preg_grep('/ JOIN /', $this->queries(fn() => $user->save())));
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

    public function testNewOwnerExposesItsOwnLinkOfAReattachedRole(): void
    {
        $role = PivotKeyUser::find(2)->roles[0];
        $user = new PivotKeyUser();
        $user->id = 3;
        $user->roles = new Collection([$role]);
        $user->save();

        $pivot = $user->roles[0]->getPivot();
        $this->assertEquals(['user_id' => 3, 'role_id' => 3], $pivot->getKeys());
        $this->assertNull($pivot->getData()['note']);
        $this->assertEquals(['user_id' => 2, 'role_id' => 3], $role->getPivot()->getKeys());
    }

    public function testExplicitExtrasOfAReattachedPivotAreWrittenToTheNewLink(): void
    {
        $role = PivotKeyUser::find(2)->roles[0];
        $role->getPivot()->setData(['weight' => 7], replace: false);
        $user = PivotKeyUser::find(1);
        $user->roles[] = $role;
        $user->save();

        $pivot = $user->roles[1]->getPivot();
        $this->assertEquals(['user_id' => 1, 'role_id' => 3], $pivot->getKeys());
        $this->assertNull($pivot->getData()['note']);
        $this->assertEquals(7, $pivot->getData()['weight']);
        $this->assertSame(7, (int)$this->connection->fetchOne(
            'SELECT weight FROM pivot_user_role WHERE user_id = 1 AND role_id = 3',
        )['weight']);
    }

    public static function otherPivotProvider(): iterable
    {
        yield 'same key columns' => ['user_id', 'role_id'];
        yield 'other key columns' => ['member_id', 'granted_role_id'];
    }

    /**
     * @dataProvider otherPivotProvider
     */
    public function testPivotLoadedFromAnotherTableIsNotReused(string $ownerColumn, string $roleColumn): void
    {
        $grants = $this->grants($ownerColumn, $roleColumn);
        $user = PivotKeyUser::find(1);
        $role = $user->roles[0];
        $user->grants[] = $role;
        $user->save();

        $pivot = $user->grants[0]->getPivot();
        $this->assertEquals([$ownerColumn => 1, $roleColumn => 1], $pivot->getKeys());
        $this->assertEquals(['note' => 'granted'], $pivot->getData());
        $this->assertSame('old', $role->getPivot()->getData()['note']);
        $this->assertSame($role, $user->roles[0]);
        $this->assertCount(1, $grants->getBuilder($user)->all());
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
    }

    /**
     * @dataProvider collapsedRowsProvider
     */
    public function testRowsStandingForSeveralLinksOnlyExposeTheOwnerKey(Closure $builder): void
    {
        $grants = $this->grants('user_id', 'role_id');
        $this->connection->execute("INSERT INTO pivot_user_grant VALUES (1, 1, 'first'), (1, 1, 'second')");
        $user = PivotKeyUser::find(1);
        $this->assertCount(2, $grants->getBuilder($user)->all());

        $roles = $builder($grants, $user)->all();
        $this->assertCount(1, $roles);
        $this->assertEquals(['user_id' => 1], $roles[0]->getPivot()->getKeys());
        $this->assertSame([], $roles[0]->getPivot()->getData());
    }

    public function testSaveOfAGroupedRelationDoesNotReload(): void
    {
        $this->grants('user_id', 'role_id')->groupBy('main.id');
        $this->connection->execute("INSERT INTO pivot_user_grant VALUES (1, 1, 'first'), (1, 1, 'second')");
        $user = PivotKeyUser::find(1);
        $grants = $user->grants;
        $this->assertCount(1, $grants);

        $this->assertSame([], preg_grep('/ JOIN /', $this->queries(fn() => $user->save())));
        $this->assertSame($grants, $user->grants);
    }

    public function testTargetColumnNamedLikeAPivotAliasKeepsItsValue(): void
    {
        $this->alterSchema('ALTER TABLE pivot_role ADD COLUMN PIVOT_DATA_note INTEGER DEFAULT 80');

        // Fetched under the same name, the pivot note would overwrite the role field.
        $role = PivotKeyUser::find(1)->roles[0];
        $this->assertEquals(80, $role->PIVOT_DATA_note);
        $this->assertEquals(['user_id' => 1, 'role_id' => 1], $role->getPivot()->getKeys());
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

    private function grants(string $ownerColumn, string $roleColumn): ManyToMany
    {
        $this->alterSchema(sprintf(
            "CREATE TABLE pivot_user_grant (%s INTEGER, %s INTEGER, note TEXT DEFAULT 'granted')",
            $ownerColumn,
            $roleColumn,
        ));

        return Orm::get()->getMapper(PivotKeyUser::class)->getRelationships()->belongsToMany(
            PivotKeyRole::class,
            'grants',
            'pivot_user_grant',
            ['id' => $ownerColumn],
            [$roleColumn => 'id'],
        );
    }

    /**
     * Statements run by a callback: those reading through a pivot table contain a join.
     *
     * @return string[]
     */
    private function queries(callable $callback): array
    {
        $logger = $this->connection->getLogger();
        $offset = count($logger);
        $callback();

        return array_map(
            static fn(LogEntry $entry): string => $entry->getStatement(),
            array_slice($logger->getLogs(), $offset),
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
