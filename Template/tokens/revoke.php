<?php use Kanboard\Plugin\McpServer\Auth\TokenStore; ?>
<div class="page-header"><h2><?= t('Revoke MCP token') ?></h2></div>
<p><?= t('Revoke "%s" (%s) for %s?', $this->text->e($token['name']), TokenStore::PREFIX.(int) $token['id'].'_…', $this->text->e($agent['username'])) ?></p>
<p class="alert alert-error"><?= t('Clients using this token will lose access immediately. This action cannot be undone.') ?></p>
<?php if ($agent['provision_token_id'] === (int) $token['id']): ?>
    <p class="alert"><?= t('This token can create agents. A machine key cannot take that over. Allow another read-write token first if this agent still needs it.') ?></p>
<?php endif ?>
<form method="post" action="<?= $this->url->href('AgentTokenController', 'revoke', ['plugin' => 'Agents']) ?>">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="agent_user_id" value="<?= $agent['id'] ?>">
    <input type="hidden" name="token_id" value="<?= (int) $token['id'] ?>">
    <button type="submit" class="btn btn-red"><?= t('Revoke token') ?></button>
    <?= $this->url->link(t('Cancel'), 'AgentTokenController', 'index', ['plugin' => 'Agents', 'agent_user_id' => $agent['id']]) ?>
</form>
