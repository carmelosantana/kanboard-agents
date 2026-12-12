<?php if (! empty($agent_projects)): ?>
<?= $this->asset->css('plugins/Agents/Assets/agents.css') ?>
<details class="agents-made-section" open>
    <summary><?= t('Made by your agents') ?> <span class="agents-made-count"><?= count($agent_projects) ?></span></summary>
    <ul class="agents-made-list">
        <?php foreach ($agent_projects as $p): ?>
        <li>
            <img class="agents-kind-icon" src="<?= $this->url->href('AgentController', 'icon', ['plugin' => 'Agents', 'kind' => $p['kind']]) ?>" width="16" height="16" alt="" loading="lazy">
            <?= $this->url->link($this->text->e($p['name']), 'BoardViewController', 'show', ['project_id' => $p['id']], false, (int) $p['is_active'] === 0 ? 'status-closed' : '') ?>
            <?php if ((int) $p['is_private'] === 1): ?><i class="fa fa-lock fa-fw" title="<?= t('Personal project') ?>" aria-label="<?= t('Personal project') ?>"></i><?php endif ?>
            <span class="agents-made-by"><?= $this->text->e($p['agent_username']) ?></span>
        </li>
        <?php endforeach ?>
    </ul>
</details>
<?php endif ?>
