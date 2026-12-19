<?php
namespace Kanboard\Plugin\Agents\Schema;

const VERSION = 6;

function version_1($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agents (
        id INT NOT NULL AUTO_INCREMENT,
        owner_user_id INT NOT NULL,
        agent_user_id INT NOT NULL,
        kind VARCHAR(50) NOT NULL,
        created_at INT NOT NULL DEFAULT 0,
        PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function version_2($pdo)
{
    // Once v4 is installed, historical repairs must not touch newer activity.
    if (has_column($pdo, 'agents', 'all_projects')) {
        return;
    }

    require_once __DIR__.'/../Model/ProvenanceBackfill.php';
    \Kanboard\Plugin\Agents\Model\ProvenanceBackfill::run($pdo);
}

function version_3($pdo)
{
    // Once v4 is installed, historical repairs must not touch newer activity.
    if (has_column($pdo, 'agents', 'all_projects')) {
        return;
    }

    require_once __DIR__.'/../Model/ProvenanceRelabel.php';
    \Kanboard\Plugin\Agents\Model\ProvenanceRelabel::run($pdo);
}

function version_4($pdo)
{
    if (!has_column($pdo, 'agents', 'all_projects')) {
        $pdo->exec("ALTER TABLE agents ADD COLUMN all_projects TINYINT(1) NOT NULL DEFAULT 0");
    }
    if (!has_column($pdo, 'agents', 'all_projects_role')) {
        $pdo->exec("ALTER TABLE agents ADD COLUMN all_projects_role VARCHAR(25) NOT NULL DEFAULT 'project-member'");
    }
    // Rows the "All my projects" switch added; gone with their project or user.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_project_grants (
        agent_user_id INT NOT NULL,
        project_id INT NOT NULL,
        role VARCHAR(25) NOT NULL,
        created_at INT NOT NULL DEFAULT 0,
        PRIMARY KEY(agent_user_id, project_id),
        FOREIGN KEY(agent_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // Which agent created a project, and for which owner, written once at creation (projects.owner_id is editable);
    // granted_at: when the owner was given Manager there, once, so a later removal sticks.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agent_made_projects (
        project_id INT NOT NULL,
        agent_user_id INT NOT NULL,
        owner_user_id INT NOT NULL,
        created_at INT NOT NULL DEFAULT 0,
        granted_at INT NOT NULL DEFAULT 0,
        PRIMARY KEY(project_id),
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY(agent_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function version_5($pdo)
{
    // Older rows may be adopted users. Only an administrator can approve those.
    if (!has_column($pdo, 'agents', 'mcp_owner_grant')) {
        $pdo->exec("ALTER TABLE agents ADD COLUMN mcp_owner_grant VARCHAR(64) NOT NULL DEFAULT ''");
    }
}

function version_6($pdo)
{
    if (!has_column($pdo, 'agents', 'provision_token_id')) {
        $pdo->exec("ALTER TABLE agents ADD COLUMN provision_token_id INTEGER NOT NULL DEFAULT 0");
    }
}

function has_column($pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);

    return $st->fetchColumn() !== false;
}
