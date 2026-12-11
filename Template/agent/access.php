<?php
/** One agent's project access: the "All my projects" switch, its role, and a plain-words description. */
$s = $summary;
$roles = [
    'project-viewer'  => t('Viewer'),
    'project-member'  => t('Member'),
    'project-manager' => t('Manager'),
];
$id = 'agents-all-'.(int) $agent_user_id;
?>
<form method="post" action="<?= $this->url->href('AgentController', 'access', ['plugin' => 'Agents']) ?>" class="agents-access js-agents-access">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="agent_user_id" value="<?= (int) $agent_user_id ?>">
    <label class="agents-switch" for="<?= $id ?>">
        <input type="checkbox" role="switch" name="all_projects" value="1" id="<?= $id ?>" <?= $s['all'] ? 'checked' : '' ?> <?= $is_active ? '' : 'disabled' ?>>
        <span class="agents-switch-track" aria-hidden="true"></span>
        <span><?= t('All my projects') ?></span>
    </label>
    <select name="role" aria-label="<?= t('Role on all my projects') ?>" <?= $is_active ? '' : 'disabled' ?>>
        <?php foreach ($roles as $value => $label): ?>
            <option value="<?= $value ?>" <?= $s['role'] === $value ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach ?>
    </select>
    <noscript><button type="submit" class="btn"><?= t('Save') ?></button></noscript>
    <p class="agents-access-text">
        <?php if ($s['all']): ?>
            <?= t('Every project you are on, as %s (never above your own role) — new ones too.', $roles[$s['role']]) ?>
        <?php else: ?>
            <?= t('Only projects shared with it or that it made.') ?>
        <?php endif ?>
        <?= $s['projects'] === 1 ? t('1 project') : t('%d projects', $s['projects']) ?><?php if ($s['made'] > 0): ?> · <?= $s['made'] === 1 ? t('made 1') : t('made %d', $s['made']) ?><?php endif ?>.
    </p>
</form>
