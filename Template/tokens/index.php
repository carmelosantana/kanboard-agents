<?php
use Kanboard\Plugin\McpServer\Auth\TokenStore;

$params = ['plugin' => 'Agents', 'agent_user_id' => $agent['id']];
$scopes = ['read' => t('Read-only'), 'write' => t('Read-write')];
$expiries = [];
foreach ($expiryDays as $days) {
    $expiries[$days] = $days === '' ? t('Never') : t('%d days', $days);
}
?>
<?= $this->asset->css('plugins/Agents/Assets/agents.css') ?>
<div class="agents-token-page">
<div class="page-header"><h2><?= t('MCP tokens for %s', $this->text->e($agent['username'])) ?></h2></div>
<p><?= $this->url->link(t('Back to My Agents'), 'AgentController', 'index', ['plugin' => 'Agents']) ?></p>

<?php if (! empty($owner)): ?>
<details class="agents-owner-access">
    <summary><?= t('Owner token management for %s', $this->text->e($owner)) ?> · <?= $agent['owner_allowed'] ? t('Allowed') : t('Admin only') ?></summary>
    <p><?= t('The owner can issue credentials with this agent’s permissions (%s), rotate and revoke tokens. Removing access leaves issued tokens active. Revoke those separately.', $this->text->e($agent['role'])) ?></p>
    <form method="post" action="<?= $this->url->href('AgentTokenController', 'ownerAccess', ['plugin' => 'Agents']) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="agent_user_id" value="<?= $agent['id'] ?>">
        <input type="hidden" name="owner_user_id" value="<?= $agent['owner_user_id'] ?>">
        <input type="hidden" name="role" value="<?= $this->text->e($agent['role']) ?>">
        <input type="hidden" name="allow" value="<?= $agent['owner_allowed'] ? '0' : '1' ?>">
        <button type="submit" class="btn"><?= $agent['owner_allowed'] ? t('Remove owner access') : t('Allow owner to manage tokens') ?></button>
    </form>
</details>
<?php endif ?>
<?php if ($replace): ?>
    <p class="alert"><?= t('Rotating %s. Create a replacement, update the client and verify the agent with whoami. Then revoke the old token.', TokenStore::PREFIX.(int) $replace['id'].'_…') ?></p>
<?php else: ?>
    <p><?= t('Create one named token per client.') ?></p>
<?php endif ?>
<p><?= t('Choose read-write for Packet and task edits. The agent’s project permissions still apply.') ?></p>
<form method="post" action="<?= $this->url->href('AgentTokenController', 'create', ['plugin' => 'Agents']) ?>" class="agents-form">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="agent_user_id" value="<?= $agent['id'] ?>">
    <?php if ($replace): ?>
        <input type="hidden" name="replace_id" value="<?= (int) $replace['id'] ?>">
    <?php endif ?>
    <input type="hidden" name="nonce" value="<?= $this->text->e($nonce) ?>">
    <span class="agents-field">
        <?= $this->form->label(t('Name'), 'name') ?>
        <?= $this->form->text('name', $form, [], ['required', 'placeholder="T3 Linux · Codex"', 'maxlength="'.TokenStore::NAME_MAX.'"']) ?>
    </span>
    <span class="agents-field">
        <?= $this->form->label(t('Scope'), 'scope') ?>
        <?= $this->form->select('scope', $scopes, $form) ?>
    </span>
    <span class="agents-field">
        <?= $this->form->label(t('Expiry'), 'expiry') ?>
        <?= $this->form->select('expiry', $expiries, $form) ?>
    </span>
    <button type="submit" class="btn btn-blue"><?= $replace ? t('Create replacement') : t('Create token') ?></button>
</form>

<?php if (empty($tokens)): ?>
    <p><?= t('No MCP tokens yet.') ?></p>
<?php else: ?>
<?php if (! empty($canDelegate)): ?>
<p><?= t('One read-write token at a time can create agents on your roster. Allowing another replaces the previous permission. New agents start without credentials or project access.') ?></p>
<?php endif ?>
<div class="agents-table">
<table class="table-striped">
    <thead>
        <tr>
            <th><?= t('Name') ?></th>
            <th><?= t('Token prefix') ?></th>
            <th><?= t('Scope') ?></th>
            <th><?= t('Created') ?></th>
            <th><?= t('Expires') ?></th>
            <th><?= t('Last used') ?></th>
            <th><?= t('Actions') ?></th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($tokens as $token): ?>
        <tr>
            <td data-label="<?= $this->text->e(t('Name')) ?>"><?= $this->text->e($token['name']) ?></td>
            <td data-label="<?= $this->text->e(t('Token prefix')) ?>"><code><?= TokenStore::PREFIX.(int) $token['id'].'_…' ?></code></td>
            <td data-label="<?= $this->text->e(t('Scope')) ?>"><?= $scopes[$token['scope']] ?></td>
            <td data-label="<?= $this->text->e(t('Created')) ?>"><?= $this->text->e($this->dt->datetime((int) $token['created_at'])) ?></td>
            <td data-label="<?= $this->text->e(t('Expires')) ?>">
                <?= $token['expires_at'] === null ? t('Never') : $this->text->e($this->dt->datetime((int) $token['expires_at'])) ?>
                <?php if ($token['expires_at'] !== null && $token['expires_at'] <= time()): ?>
                    <strong><?= t('Expired') ?></strong>
                <?php endif ?>
            </td>
            <td data-label="<?= $this->text->e(t('Last used')) ?>"><?= $token['last_used_at'] === null ? t('Never') : $this->text->e($this->dt->datetime((int) $token['last_used_at'])) ?></td>
            <td>
                <?= $this->url->link(t('Rotate'), 'AgentTokenController', 'index', $params + ['replace_id' => $token['id']], false, 'btn') ?>
                <?= $this->url->link(t('Revoke'), 'AgentTokenController', 'confirmRevoke', $params + ['token_id' => $token['id']], false, 'btn btn-red') ?>
                <?php if (! empty($canDelegate) && $token['scope'] === 'write' && ($token['expires_at'] === null || $token['expires_at'] > time())): ?>
                    <?php $delegated = $agent['provision_token_id'] === (int) $token['id'] ?>
                    <form method="post" action="<?= $this->url->href('AgentTokenController', 'provision', ['plugin' => 'Agents']) ?>">
                        <?= $this->form->csrf() ?>
                        <input type="hidden" name="agent_user_id" value="<?= $agent['id'] ?>">
                        <input type="hidden" name="token_id" value="<?= (int) $token['id'] ?>">
                        <input type="hidden" name="allow" value="<?= $delegated ? '0' : '1' ?>">
                        <button type="submit" class="btn"><?= $delegated ? t('Stop agent creation') : t('Allow agent creation') ?></button>
                    </form>
                <?php endif ?>
            </td>
        </tr>
        <?php endforeach ?>
    </tbody>
</table>
</div>
<?php endif ?>
</div>
