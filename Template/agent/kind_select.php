<?php
// The Kind dropdown: the harness catalogue, grouped and A to Z, Claude Code preselected. $extra_kinds (adopt
// only) adds an "In use" group for kinds already on the roster that the catalogue doesn't know.
use Kanboard\Plugin\Agents\Model\HarnessCatalog;

$groups = HarnessCatalog::options();
if (! empty($extra_kinds)) {
    $groups[t('In use')] = array_combine($extra_kinds, $extra_kinds);
}
?>
<select name="kind" id="<?= $this->text->e($id) ?>" required>
    <?php foreach ($groups as $group => $kinds): ?>
    <optgroup label="<?= $this->text->e($group) ?>">
        <?php foreach ($kinds as $kind => $name): ?>
        <option value="<?= $this->text->e($kind) ?>"<?= $kind === HarnessCatalog::DEFAULT_KIND ? ' selected' : '' ?>><?= $this->text->e($name) ?></option>
        <?php endforeach ?>
    </optgroup>
    <?php endforeach ?>
</select>
