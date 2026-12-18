<?php
use Kanboard\Plugin\McpServer\Auth\TokenStore;

$username = $this->text->e($agent['username']);
$endpoint = $this->url->to('McpController', 'full', ['plugin' => 'McpServer']);
?>
<?= $this->asset->css('plugins/McpServer/Assets/setup.css') ?>
<div class="mcp-setup">
    <div class="page-header"><h2><?= t('MCP token created for %s', $username) ?></h2></div>
    <p><?= $this->text->e($name) ?> · <?= $scope === 'read' ? t('Read-only') : t('Read-write') ?>
        · <?= $expiresAt === null ? t('No expiry') : t('Expires %s', $this->text->e($this->dt->datetime($expiresAt))) ?></p>
    <p class="alert"><?= t('Save this token now. It is shown only once.') ?></p>
    <label for="mcp-url"><?= t('Server URL for Streamable HTTP') ?></label>
    <div class="mcp-copy">
        <input id="mcp-url" type="text" readonly value="<?= $this->text->e($endpoint) ?>">
        <button type="button" class="btn" data-mcp-copy="url" hidden><?= t('Copy URL') ?></button>
    </div>
    <label for="mcp-token"><?= t('MCP token') ?></label>
    <div class="mcp-copy">
        <input id="mcp-token" type="password" readonly autocomplete="off" spellcheck="false"
               value="<?= $this->text->e($token) ?>" data-username="<?= $username ?>">
        <button type="button" class="btn" data-mcp-copy="token" hidden><?= t('Copy token') ?></button>
    </div>
    <p><?= t('Use this bearer token format') ?> <code><?= $username ?>:&lt;token&gt;</code></p>
    <button type="button" class="btn btn-blue" data-mcp-copy="bearer" hidden><?= t('Copy username and token') ?></button>
    <p id="mcp-status" role="status"></p>
    <details>
        <summary><?= t('Connect a stdio client') ?></summary>
        <p><?= t('Run this command from your local McpServer directory and paste just the token when prompted.') ?></p>
        <code id="mcp-install"><?= $this->text->e('bash scripts/install-token.sh '.escapeshellarg($agent['username'])) ?></code>
    </details>
    <p><?= t('Save the connection and call whoami. Confirm it returns %s.', $username) ?></p>
    <?php if ($replace): ?>
        <p><?= t('After verifying the replacement, revoke the old token %s from the agent’s list.', TokenStore::PREFIX.(int) $replace['id'].'_…') ?></p>
    <?php endif ?>
    <p><?= $this->url->link(t('Back to agent tokens'), 'AgentTokenController', 'index', ['plugin' => 'Agents', 'agent_user_id' => $agent['id']]) ?></p>
</div>
<?= $this->asset->js('plugins/McpServer/Assets/setup.js') ?>
