<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\Agents\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\Agents\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();

        $project = $this->container['projectModel']->create(['name' => 'Replay']);
        $task = $this->container['taskCreationModel']->create(['project_id' => $project, 'title' => 'New activity']);
        $db->table('project_activities')->insert([
            'project_id' => $project, 'task_id' => $task, 'event_name' => 'task.close',
            'creator_id' => 1, 'date_creation' => 123, 'data' => '{}',
        ]);
        $other = $this->container['taskCreationModel']->create(['project_id' => $project, 'title' => 'New stamp']);
        $this->container['taskMetadataModel']->save($other, ['moved_by_uid' => '1', 'moved_by_kind' => 'human']);
        $db->table('agents')->insert(['owner_user_id' => 2, 'agent_user_id' => 1, 'kind' => 'codex']);

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertArrayNotHasKey('moved_at', $this->container['taskMetadataModel']->getAll($task));
        $this->assertSame('human', $this->container['taskMetadataModel']->getAll($other)['moved_by_kind']);
    }
}
