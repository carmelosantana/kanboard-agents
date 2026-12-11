<div class="page-header"><h2><?= t('My Agents') ?></h2></div>
<?= $this->asset->css('plugins/Agents/Assets/agents.css') ?>
<?= $this->asset->js('plugins/Agents/Assets/agents.js') ?>

<form method="post" action="<?= $this->url->href('AgentController', 'create', ['plugin' => 'Agents']) ?>" class="form-inline">
    <?= $this->form->csrf() ?>
    <?= $this->form->label(t('Kind'), 'kind') ?>
    <?= $this->render('Agents:agent/kind_select', ['id' => 'form-kind']) ?>
    <?= $this->form->label(t('Label (optional)'), 'label') ?>
    <?= $this->form->text('label', [], [], ['placeholder' => t('Display name')]) ?>
    <button type="submit" class="btn btn-blue"><?= t('Create agent') ?></button>
</form>

<?php if ($is_admin): ?>
<h3><?= t('Adopt an existing user') ?></h3>
<form method="post" action="<?= $this->url->href('AgentController', 'adopt', ['plugin' => 'Agents']) ?>" class="form-inline">
    <?= $this->form->csrf() ?>
    <?= $this->form->label(t('User'), 'agent_user_id') ?>
    <?= $this->form->select('agent_user_id', $users, [], []) ?>
    <?= $this->form->label(t('Owner'), 'owner_user_id') ?>
    <?= $this->form->select('owner_user_id', $users, [], []) ?>
    <label for="form-adopt-kind"><?= t('Kind') ?></label>
    <?= $this->render('Agents:agent/kind_select', ['id' => 'form-adopt-kind', 'extra_kinds' => $custom_kinds ?? []]) ?>
    <button type="submit" class="btn btn-blue"><?= t('Adopt') ?></button>
</form>
<?php endif ?>

<table class="table-striped">
    <tr><th><?= t('Agent') ?></th><th><?= t('Kind') ?></th><?= $is_admin ? '<th>'.t('Owner').'</th>' : '' ?><th><?= t('Status') ?></th><th><?= t('Actions') ?></th></tr>
    <?php foreach ($agents as $a): ?>
    <tr>
        <td><?= $this->text->e($a['username']) ?></td>
        <td><?= $this->render('Agents:agent/kind', ['kind' => $a['kind']]) ?></td>
        <?php if ($is_admin): ?><td><?= (int) $a['owner_user_id'] ?></td><?php endif ?>
        <td><?= $a['is_active'] ? t('Active') : t('Disabled') ?></td>
        <td>
            <?php if ($a['is_active']): ?>
                <?= $this->url->link('<i class="fa fa-ban fa-fw" aria-hidden="true"></i> '.t('Disable'), 'AgentController', 'confirmDisable', ['plugin' => 'Agents', 'agent_user_id' => $a['agent_user_id']], false, 'btn btn-red agents-disable js-modal-confirm', t('Disable this agent')) ?>
            <?php endif ?>
        </td>
    </tr>
    <?php endforeach ?>
</table>

