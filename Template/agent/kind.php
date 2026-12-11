<?php $h = \Kanboard\Plugin\Agents\Model\HarnessCatalog::get($kind) ?>
<span class="agents-kind" title="<?= $this->text->e($kind) ?>">
    <img class="agents-kind-icon" src="<?= $this->url->href('AgentController', 'icon', ['plugin' => 'Agents', 'kind' => $kind]) ?>" data-fallback="<?= $this->url->href('AgentController', 'icon', ['plugin' => 'Agents', 'kind' => $kind, 'monogram' => 1]) ?>" width="16" height="16" alt="" loading="lazy">
    <?php if ($h !== null): ?>
        <a href="<?= $this->text->e($h['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $this->text->e($h['name']) ?></a>
    <?php else: ?>
        <?= $this->text->e($kind) ?>
    <?php endif ?>
</span>
