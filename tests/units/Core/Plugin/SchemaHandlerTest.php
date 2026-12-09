<?php

namespace KanboardTests\units\Core\Plugin;

use KanboardTests\units\Base;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\SchemaBehind\Schema\MigrationCalls as BehindMigrationCalls;
use Kanboard\Plugin\SchemaDowngrade\Schema\MigrationCalls as DowngradeMigrationCalls;
use Kanboard\Plugin\SchemaNoop\Schema\MigrationCalls;
use Kanboard\Plugin\SchemaNumericString\Schema\MigrationCalls as NumericStringMigrationCalls;
use Kanboard\Plugin\SchemaThrows\Schema\MigrationFailure;
use PicoDb\Database;

class SchemaHandlerTest extends Base
{
    public function testGetSchemaVersion()
    {
        $p = new SchemaHandler($this->container);
        $this->assertEquals(0, $p->getSchemaVersion('not_found'));

        $this->assertTrue($p->setSchemaVersion('plugin1', 1));
        $this->assertEquals(1, $p->getSchemaVersion('plugin1'));

        $this->assertTrue($p->setSchemaVersion('plugin2', 33));
        $this->assertEquals(33, $p->getSchemaVersion('plugin2'));

        $this->assertTrue($p->setSchemaVersion('plugin1', 2));
        $this->assertEquals(2, $p->getSchemaVersion('plugin1'));
    }

    public function testMigrateSchemaSkipsWhenVersionIsCurrent()
    {
        MigrationCalls::$version1 = 0;
        MigrationCalls::$version2 = 0;

        $db = $this->container['db'];
        $driver = $db->getDriver();
        $disableForeignKeysCalls = 0;
        $driverSpy = $this->createPartialMock(get_class($driver), array('disableForeignKeys', 'enableForeignKeys', 'upsert'));
        $driverSpy->expects($this->once())->method('disableForeignKeys')->willReturnCallback(function () use ($driver, &$disableForeignKeysCalls) {
            $disableForeignKeysCalls++;
            $driver->disableForeignKeys();
        });
        $driverSpy->method('enableForeignKeys')->willReturnCallback(array($driver, 'enableForeignKeys'));
        $driverSpy->method('upsert')->willReturnCallback(array($driver, 'upsert'));

        $startTransactionCalls = 0;
        $dbSpy = $this->createPartialMock(Database::class, array('startTransaction', 'getDriver', 'getConnection', 'table', 'closeConnection'));
        $dbSpy->expects($this->once())->method('startTransaction')->willReturnCallback(function () use ($db, &$startTransactionCalls) {
            $startTransactionCalls++;
            $db->startTransaction();
        });
        $dbSpy->method('getDriver')->willReturn($driverSpy);
        $dbSpy->method('getConnection')->willReturnCallback(array($db, 'getConnection'));
        $dbSpy->method('table')->willReturnCallback(array($db, 'table'));
        $dbSpy->method('closeConnection')->willReturnCallback(array($db, 'closeConnection'));
        $this->container['db'] = $dbSpy;

        try {
            $handler = new class($this->container) extends SchemaHandler {
                public $setSchemaVersionCalls = 0;

                public function setSchemaVersion($plugin, $version)
                {
                    $this->setSchemaVersionCalls++;
                    return parent::setSchemaVersion($plugin, $version);
                }
            };

            $this->assertSame(0, $handler->getSchemaVersion('SchemaNoop'));
            $handler->migrateSchema('SchemaNoop');

            $this->assertFalse($db->getConnection()->inTransaction());
            $this->assertSame(2, $handler->getSchemaVersion('SchemaNoop'));
            $this->assertSame(1, MigrationCalls::$version1);
            $this->assertSame(1, MigrationCalls::$version2);
            $this->assertSame(1, $startTransactionCalls);
            $this->assertSame(1, $disableForeignKeysCalls);
            $this->assertSame(1, $handler->setSchemaVersionCalls);

            $startTransactionCalls = 0;
            $disableForeignKeysCalls = 0;
            $handler->setSchemaVersionCalls = 0;
            $handler->migrateSchema('SchemaNoop');

            $this->assertFalse($db->getConnection()->inTransaction());
            $this->assertSame(2, $handler->getSchemaVersion('SchemaNoop'));
            $this->assertSame(1, MigrationCalls::$version1);
            $this->assertSame(1, MigrationCalls::$version2);
            $this->assertSame(
                array('startTransaction' => 0, 'disableForeignKeys' => 0, 'setSchemaVersion' => 0),
                array(
                    'startTransaction' => $startTransactionCalls,
                    'disableForeignKeys' => $disableForeignKeysCalls,
                    'setSchemaVersion' => $handler->setSchemaVersionCalls,
                )
            );
        } finally {
            $this->container['db'] = $db;
        }
    }

    public function testMigrateSchemaStillMigratesWhenBehind()
    {
        BehindMigrationCalls::$versions = array();
        $handler = new SchemaHandler($this->container);
        $this->assertTrue($handler->setSchemaVersion('SchemaBehind', 1));

        $handler->migrateSchema('SchemaBehind');

        $this->assertSame(array(2), BehindMigrationCalls::$versions);
        $this->assertSame(2, $handler->getSchemaVersion('SchemaBehind'));
    }

    public function testMigrateSchemaDowngradeKeepsCurrentBehaviour()
    {
        DowngradeMigrationCalls::$versions = array();
        $handler = new SchemaHandler($this->container);
        $this->assertTrue($handler->setSchemaVersion('SchemaDowngrade', 3));

        $spy = $this->getMockBuilder(SchemaHandler::class)
            ->setConstructorArgs(array($this->container))
            ->onlyMethods(array('setSchemaVersion'))
            ->getMock();
        $spy->expects($this->once())
            ->method('setSchemaVersion')
            ->with($this->identicalTo('SchemaDowngrade'), $this->identicalTo(3))
            ->willReturnCallback(array($handler, 'setSchemaVersion'));

        $spy->migrateSchema('SchemaDowngrade');

        $this->assertSame(array(), DowngradeMigrationCalls::$versions);
        $this->assertSame(3, $handler->getSchemaVersion('SchemaDowngrade'));
    }

    public function testMigrateSchemaNumericStringVersion()
    {
        NumericStringMigrationCalls::$versions = array();
        $handler = new SchemaHandler($this->container);
        $spy = $this->getMockBuilder(SchemaHandler::class)
            ->setConstructorArgs(array($this->container))
            ->onlyMethods(array('setSchemaVersion'))
            ->getMock();
        $spy->expects($this->once())
            ->method('setSchemaVersion')
            ->with($this->identicalTo('SchemaNumericString'), $this->identicalTo(2))
            ->willReturnCallback(array($handler, 'setSchemaVersion'));

        $this->assertSame(0, $spy->getSchemaVersion('SchemaNumericString'));
        $spy->migrateSchema('SchemaNumericString');
        $this->assertSame(array(1, 2), NumericStringMigrationCalls::$versions);
        $this->assertSame(2, $spy->getSchemaVersion('SchemaNumericString'));

        $spy->migrateSchema('SchemaNumericString');
        $this->assertSame(array(1, 2), NumericStringMigrationCalls::$versions);
        $this->assertSame(2, $spy->getSchemaVersion('SchemaNumericString'));
    }

    public function testMigrateSchemaRollsBackWhenAMigrationThrows()
    {
        $handler = new SchemaHandler($this->container);
        $connection = $this->container['db']->getConnection();
        MigrationFailure::$exception = new \RuntimeException('boom');

        if (DB_DRIVER === 'sqlite') {
            // SQLite ignores changes to foreign_keys inside a transaction.
            $connection->exec('PRAGMA foreign_keys = OFF');
        }

        try {
            $handler->migrateSchema('SchemaThrows');
            $this->fail('Expected the migration exception to be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame(MigrationFailure::$exception, $e);
        }

        $this->assertFalse($connection->inTransaction());
        if (DB_DRIVER === 'sqlite') {
            $this->assertSame(1, (int) $connection->query('PRAGMA foreign_keys')->fetchColumn());
        } elseif (DB_DRIVER === 'mysql') {
            $this->assertSame(1, (int) $connection->query('SELECT @@FOREIGN_KEY_CHECKS')->fetchColumn());
        }
        $this->assertFalse($this->container['db']->table(SchemaHandler::TABLE_SCHEMA)->eq('plugin', 'schema_throws_probe')->exists());
        $this->assertSame(0, $handler->getSchemaVersion('SchemaThrows'));
    }

    public function testMigrateSchemaNonNumericVersionKeepsCurrentBehaviour()
    {
        $db = $this->container['db'];
        $dbSpy = $this->createPartialMock(Database::class, array('startTransaction', 'getDriver', 'getConnection', 'table', 'closeConnection'));
        $dbSpy->expects($this->once())->method('startTransaction')->willReturnCallback(array($db, 'startTransaction'));
        $dbSpy->method('getDriver')->willReturn($db->getDriver());
        $dbSpy->method('getConnection')->willReturnCallback(array($db, 'getConnection'));
        $dbSpy->method('table')->willReturnCallback(array($db, 'table'));
        $dbSpy->method('closeConnection')->willReturnCallback(array($db, 'closeConnection'));
        $this->container['db'] = $dbSpy;

        try {
            $handler = new SchemaHandler($this->container);
            $spy = $this->getMockBuilder(SchemaHandler::class)
                ->setConstructorArgs(array($this->container))
                ->onlyMethods(array('setSchemaVersion'))
                ->getMock();
            $spy->expects($this->once())
                ->method('setSchemaVersion')
                ->with($this->identicalTo('SchemaNonNumeric'), $this->identicalTo(0))
                ->willReturnCallback(array($handler, 'setSchemaVersion'));

            $this->assertSame(0, $spy->getSchemaVersion('SchemaNonNumeric'));
            $spy->migrateSchema('SchemaNonNumeric');
        } finally {
            $this->container['db'] = $db;
        }
    }
}

namespace Kanboard\Plugin\SchemaNoop\Schema;

const VERSION = 2;

class MigrationCalls
{
    public static $version1 = 0;
    public static $version2 = 0;
}

function version_1($pdo)
{
    MigrationCalls::$version1++;
}

function version_2($pdo)
{
    MigrationCalls::$version2++;
}

namespace Kanboard\Plugin\SchemaBehind\Schema;

const VERSION = 2;

class MigrationCalls
{
    public static $versions = array();
}

function version_1($pdo)
{
    MigrationCalls::$versions[] = 1;
}

function version_2($pdo)
{
    MigrationCalls::$versions[] = 2;
}

namespace Kanboard\Plugin\SchemaDowngrade\Schema;

const VERSION = 2;

class MigrationCalls
{
    public static $versions = array();
}

function version_2($pdo)
{
    MigrationCalls::$versions[] = 2;
}

function version_3($pdo)
{
    MigrationCalls::$versions[] = 3;
}

namespace Kanboard\Plugin\SchemaNumericString\Schema;

const VERSION = '2';

class MigrationCalls
{
    public static $versions = array();
}

function version_1($pdo)
{
    MigrationCalls::$versions[] = 1;
}

function version_2($pdo)
{
    MigrationCalls::$versions[] = 2;
}

namespace Kanboard\Plugin\SchemaThrows\Schema;

const VERSION = 1;

class MigrationFailure
{
    public static $exception;
}

function version_1($pdo)
{
    $pdo->exec("INSERT INTO plugin_schema_versions (plugin, version) VALUES ('schema_throws_probe', 1)");
    throw MigrationFailure::$exception;
}

namespace Kanboard\Plugin\SchemaNonNumeric\Schema;

const VERSION = '0foo';
