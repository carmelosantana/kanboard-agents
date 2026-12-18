<div class="page-header"><h2><?= t('Agent created') ?></h2></div>
<p><strong><?= t('Username') ?>:</strong> <?= $this->text->e($result['username']) ?></p>
<?php if (! empty($mcp_tokens)): ?>
    <p><?= t('To connect an MCP client, create a named token. This agent is already selected.') ?></p>
    <p><?= $this->url->link(t('MCP tokens'), 'AgentTokenController', 'index', ['plugin' => 'Agents', 'agent_user_id' => $result['agent_user_id']], false, 'btn btn-blue') ?></p>
<?php endif ?>
<details<?= empty($mcp_tokens) ? ' open' : '' ?>>
    <summary><?= t('Personal API access for JSON-RPC') ?></summary>
    <p class="alert"><?= t('This personal API token is for JSON-RPC only. Copy it now if needed. It is shown only once.') ?></p>
    <p><strong><?= t('Endpoint') ?>:</strong> <code><?= $this->text->e($endpoint) ?></code></p>
    <p><strong><?= t('Personal API token') ?>:</strong> <code><?= $this->text->e($result['token']) ?></code></p>
</details>
<p><?= $this->url->link(t('Back to My Agents'), 'AgentController', 'index', ['plugin' => 'Agents']) ?></p>
