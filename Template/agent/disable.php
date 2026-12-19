<div class="page-header">
    <h2><?= t('Disable agent') ?></h2>
</div>

<div class="confirm">
    <p class="alert alert-error">
        <i class="fa fa-exclamation-triangle fa-fw" aria-hidden="true"></i>
        <?= t('Disable "%s"? This action is not reversible: the agent stops working at once and My Agents cannot turn it back on. Only a Kanboard administrator can re-enable the user. Its private projects are closed and stay closed.', $username) ?>
    </p>

    <?= $this->modal->confirmButtons('AgentController', 'disable', ['plugin' => 'Agents', 'agent_user_id' => $agent_user_id], t('Disable')) ?>
</div>
