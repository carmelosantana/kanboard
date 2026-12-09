<?php

namespace KanboardTests\units\Schema;

use Kanboard\Model\ConfigModel;
use KanboardTests\units\Base;
use PDO;
use PicoDb\Database;
use PHPUnit\Framework\Attributes\DataProvider;

class MigrationTest extends Base
{
    private const SQLITE_INDEXES = array(
        'tasks_project_idx' => array('tasks', 'project_id'),
        'tasks_reference_idx' => array('tasks', 'reference'),
        'comments_task_idx' => array('comments', 'task_id'),
        'comments_reference_idx' => array('comments', 'reference'),
    );

    public function testRotateLeakedTokens()
    {
        $leakedToken = '0fde96ab43568a586f9e4ab95e6a38e7a955dcc6124a073f023e951a4197';
        $configModel = new ConfigModel($this->container);
        $this->assertTrue($configModel->save(array('api_token' => $leakedToken)));
        $webhookToken = $configModel->getOption('webhook_token');

        \Schema\rotate_leaked_tokens($this->container['db']->getConnection());

        $apiToken = $configModel->getOption('api_token');
        $this->assertNotEquals($leakedToken, $apiToken);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{60}$/', $apiToken);
        $this->assertSame($webhookToken, $configModel->getOption('webhook_token'));
    }

    public function testSqliteHasTaskAndCommentIndexes()
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('SQLite indexes only');
        }

        $this->assertSqliteIndexes($this->container['db']->getConnection());
    }

    public static function wrongSqliteIndexes(): array
    {
        return array(
            'partial' => array('comments_task_idx', 'CREATE INDEX comments_task_idx ON comments(task_id) WHERE id > 5'),
            'wrong column' => array('tasks_reference_idx', 'CREATE INDEX tasks_reference_idx ON tasks(project_id)'),
            'wrong table' => array('tasks_project_idx', 'CREATE INDEX tasks_project_idx ON comments(task_id)'),
            'wrong table with matching column' => array('tasks_reference_idx', 'CREATE INDEX tasks_reference_idx ON comments(reference)'),
            'unique' => array('comments_reference_idx', 'CREATE UNIQUE INDEX comments_reference_idx ON comments(reference)'),
            'descending' => array('comments_reference_idx', 'CREATE INDEX comments_reference_idx ON comments(reference DESC)'),
            'collation' => array('tasks_reference_idx', 'CREATE INDEX tasks_reference_idx ON tasks(reference COLLATE NOCASE)'),
            'extra key column' => array('tasks_project_idx', 'CREATE INDEX tasks_project_idx ON tasks(project_id, id)'),
            'expression key' => array('comments_task_idx', 'CREATE INDEX comments_task_idx ON comments(task_id + 0)'),
        );
    }

    #[DataProvider('wrongSqliteIndexes')]
    public function testIndexMigrationReplacesWrongSameNamedIndex(string $name, string $sql)
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('SQLite indexes only');
        }

        $pdo = $this->container['db']->getConnection();
        $pdo->exec('DROP INDEX '.$pdo->quote($name));
        $pdo->exec($sql);

        \Schema\version_130($pdo);

        $this->assertSqliteIndexes($pdo);
    }

    public function testIndexMigrationIsIdempotent()
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('SQLite indexes only');
        }

        $pdo = $this->container['db']->getConnection();
        $schemaVersion = $pdo->query('PRAGMA schema_version')->fetchColumn();

        \Schema\version_130($pdo);

        $this->assertSame($schemaVersion, $pdo->query('PRAGMA schema_version')->fetchColumn());
        $this->assertSqliteIndexes($pdo);
        foreach (self::SQLITE_INDEXES as list($table, $column)) {
            $statement = $pdo->prepare('
                SELECT COUNT(*) FROM pragma_index_list(?) AS indexes
                WHERE (SELECT COUNT(*) FROM pragma_index_xinfo(indexes.name) WHERE key = 1) = 1
                AND EXISTS (SELECT 1 FROM pragma_index_xinfo(indexes.name) WHERE key = 1 AND name = ?)
            ');
            $statement->execute(array($table, $column));
            $this->assertSame(1, (int) $statement->fetchColumn(), "$table.$column");
        }
    }

    public function testIndexMigrationRollsBackOnFailure()
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('SQLite indexes only');
        }

        $db = new Database(array('driver' => 'sqlite', 'filename' => ':memory:'));
        $schema = $db->schema();
        $pdo = $db->getConnection();
        $this->assertTrue($schema->check(\Schema\VERSION - 1));
        $pdo->exec('CREATE INDEX tasks_project_idx ON tasks(project_id) WHERE id > 0');
        $indexSql = "SELECT sql FROM sqlite_master WHERE type = 'index' AND name = 'tasks_project_idx'";
        $originalSql = $pdo->query($indexSql)->fetchColumn();
        $this->assertIsString($originalSql);
        $pdo->exec('CREATE TABLE comments_reference_idx (id INTEGER PRIMARY KEY)');

        $this->assertFalse($schema->check(\Schema\VERSION));
        $this->assertSame($originalSql, $pdo->query($indexSql)->fetchColumn());
        foreach (array('tasks_reference_idx', 'comments_task_idx', 'comments_reference_idx') as $name) {
            $this->assertNull($this->getSqliteIndexDefinition($pdo, $name), $name);
        }
        $this->assertSame(\Schema\VERSION - 1, (int) $pdo->query('PRAGMA user_version')->fetchColumn());

        $pdo->exec('DROP TABLE comments_reference_idx');
        $this->assertTrue($schema->check(\Schema\VERSION));
        $this->assertSqliteIndexes($pdo);
        $this->assertSame(\Schema\VERSION, (int) $pdo->query('PRAGMA user_version')->fetchColumn());
    }

    private function assertSqliteIndexes(PDO $pdo): void
    {
        foreach (self::SQLITE_INDEXES as $name => list($table, $column)) {
            $this->assertSame(
                array('table' => $table, 'unique' => false, 'partial' => false, 'columns' => array(array($column, 'BINARY', false))),
                $this->getSqliteIndexDefinition($pdo, $name),
                $name
            );
        }
    }

    private function getSqliteIndexDefinition(PDO $pdo, string $name): ?array
    {
        $statement = $pdo->prepare("SELECT tbl_name FROM sqlite_master WHERE type = 'index' AND name = ?");
        $statement->execute(array($name));
        $table = $statement->fetchColumn();
        if ($table === false) {
            return null;
        }

        foreach ($pdo->query('PRAGMA index_list('.$pdo->quote($table).')') as $index) {
            if ($index['name'] !== $name) {
                continue;
            }

            $columns = array();
            foreach ($pdo->query('PRAGMA index_xinfo('.$pdo->quote($name).')') as $column) {
                if ((int) $column['key'] === 1) {
                    $columns[] = array($column['name'], $column['coll'], (bool) $column['desc']);
                }
            }

            return array('table' => $table, 'unique' => (bool) $index['unique'], 'partial' => (bool) $index['partial'], 'columns' => $columns);
        }

        return null;
    }
}
