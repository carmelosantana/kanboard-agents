<?php if (! empty($wip_flagged)): ?>
<?php $wip_label = t('%d flagged work in progress', (int) $wip_flagged) ?>
<?php if (empty($wip_in_header)): ?>
<div class="agents-wip-badge-bar">
    <a class="agents-wip-badge" href="<?= $this->url->href('WipController', 'index', ['plugin' => 'Agents']) ?>" title="<?= $wip_label ?>">
        <i class="fa fa-flag" aria-hidden="true"></i><span><?= (int) $wip_flagged ?> <?= t('flagged') ?></span>
    </a>
</div>
<?php else: ?>
    <a class="agents-wip-badge agents-wip-badge--header" href="<?= $this->url->href('WipController', 'index', ['plugin' => 'Agents']) ?>" title="<?= $wip_label ?>" aria-label="<?= $wip_label ?>">
        <i class="fa fa-flag" aria-hidden="true"></i><span class="agents-wip-badge-count" aria-hidden="true"><?= $wip_flagged > 99 ? '99+' : (int) $wip_flagged ?></span>
    </a>
<?php endif ?>
<?php endif ?>
