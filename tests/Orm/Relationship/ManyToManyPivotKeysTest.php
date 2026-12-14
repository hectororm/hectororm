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

use Hector\Connection\Connection;
use Hector\Orm\Attributes as OrmAttribute;
use Hector\Orm\Entity\MagicEntity;
use Hector\Orm\Entity\ReflectionEntity;
use Hector\Orm\Exception\OrmException;
use Hector\Orm\Exception\RelationException;
use Hector\Orm\Orm;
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
        $user->save();

        $this->assertSame($roles, $user->roles);
    }

    public function testTargetColumnNamedLikeAPivotAliasIsRejected(): void
    {
        $this->alterSchema('ALTER TABLE pivot_role ADD COLUMN PIVOT_DATA_note INTEGER DEFAULT 80');

        // Fetched under the same name, the pivot note would overwrite the role field.
        $this->expectException(RelationException::class);
        $this->expectExceptionMessage('"PIVOT_DATA_note"');
        PivotKeyUser::find(1)->roles;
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
