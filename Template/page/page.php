<?php
$e = $this->porch->e(...);
$id = $p['id'];
$live = $p['state'] === 'live';
$button = fn (string $action, string $label, string $class = 'btn', array $fields = []): string => '<form method="post" action="' . $this->porch->to('PorchManageController', $action, $pid) . '">' . $this->porch->token()
    . implode('', array_map(static fn (string $n, mixed $f): string => '<input type="hidden" name="' . $n . '" value="' . $e($f) . '">', array_keys($fields + ['page_id' => $id]), $fields + ['page_id' => $id])) . '<button type="submit" class="' . $class . '">' . $label . '</button></form>';
$field = function (string $name, string $label, string $help, string $input, string $width = 'lg') use ($errors, $e): void { ?>
    <div data-slot="setting" data-width="<?= $width ?>">
        <label for="pp-<?= $name ?>"><?= $label ?></label>
        <p class="form-help" data-part="desc" id="pp-<?= $name ?>-desc"><?= $help ?></p>
        <div data-part="control"><?= $input ?><p data-part="error" id="pp-<?= $name ?>-error"<?= isset($errors[$name]) ? '' : ' hidden' ?>><?= $e($errors[$name] ?? '') ?></p></div>
    </div>
<?php };
$attrs = fn (string $name): string => 'id="pp-' . $name . '" name="' . $name . '" aria-describedby="pp-' . $name . '-desc pp-' . $name . '-error"' . (isset($errors[$name]) ? ' aria-invalid="true"' : '');
$toggle = function (string $name, string $label, string $help, bool $on, bool $off = false): void { ?>
    <div data-slot="setting" data-kind="toggle">
        <label for="pp-<?= $name ?>"><?= $label ?></label>
        <p class="form-help" data-part="desc" id="pp-<?= $name ?>-desc"><?= $help ?></p>
        <div data-part="control"><input type="checkbox" role="switch" data-slot="switch" id="pp-<?= $name ?>" name="<?= $name ?>" value="1" aria-describedby="pp-<?= $name ?>-desc"<?= $on ? ' checked' : '' ?>></div>
    </div>
<?php };
$shown = preg_replace('~^https?://|/$~', '', $p['address']);
?>
<div class="page-header"><h2><?= $e($p['title']) ?> <span class="pp-state <?= $p['state'] ?>"><?= match ($p['state']) { 'live' => t('Live'), 'stopped' => t('Taken down'), default => t('Draft') } ?></span></h2>
    <ul><li><a href="<?= $this->porch->to('PorchController', 'index', $pid) ?>"><?= t('All public pages') ?></a></li><?php if ($setup !== null): ?><li><a href="<?= $e($setup) ?>"><?= t('What is on it') ?></a></li><?php endif ?></ul></div>
<div data-slot="settings-page" data-layout="split" data-scope="project">
    <section data-slot="settings-section" id="pp-status" data-own-actions><header><h3><?= t('Who can open it') ?></h3></header><div data-part="body">
        <div class="pp-status" data-slot="setting" data-kind="action">
            <?php if ($p['state'] === 'stopped'): ?>
                <span data-part="label"><?= t('Nobody') ?></span>
                <p class="form-help" data-part="desc"><?= t('An administrator took this page down. Ask them before anything else.') ?></p>
            <?php elseif ($live): ?>
                <span data-part="label"><?= $open ? t('Anyone, at') : t('Nobody right now. Otherwise anyone, at') ?> <a href="<?= $e($p['address']) ?>" target="_blank" rel="noopener"><?= $e($shown) ?></a></span>
                <?php if (!$open): ?><p class="form-help" data-part="desc"><?= t('An administrator closed all public pages.') ?></p><?php endif ?>
                <div data-part="control"><?= $button('unpublish', t('Take it offline')) ?></div>
            <?php else: ?>
                <span data-part="label"><?= t('Only this project') ?></span>
                <?php if ($wrong !== null): ?>
                    <p class="form-help" data-part="desc"><?= $e($wrong) ?></p>
                    <?php if ($setup !== null): ?><div data-part="control"><a class="btn btn-blue" href="<?= $e($setup) ?>"><?= t('Do that now') ?></a></div><?php endif ?>
                <?php else: ?>
                    <p class="form-help" data-part="desc"><?= e('Once you publish it, anyone can open it at %s.', '<strong>' . $e($shown) . '</strong>') ?></p>
                    <div data-part="control"><?= $button('publish', t('Publish'), 'btn btn-blue') ?></div>
                <?php endif ?>
            <?php endif ?>
        </div>
    </div></section>
    <form method="post" action="<?= $this->porch->to('PorchManageController', 'save', $pid) ?>" data-settings-form>
        <?= $this->porch->token() ?><input type="hidden" name="page_id" value="<?= $id ?>">
        <section data-slot="settings-section" id="pp-about"><header><h3><?= t('Name and look') ?></h3></header><div data-part="body">
            <?php $field('title', t('Name'), t('What visitors see at the top and in the browser\'s tab.'), '<input type="text" ' . $attrs('title') . ' required maxlength="80" value="' . $e($v['title']) . '">') ?>
            <?php $field('intro', t('Introduction'), t('One or two sentences for people who don\'t know the project. Optional.'), '<textarea ' . $attrs('intro') . ' rows="3" maxlength="400">' . $e($v['intro']) . '</textarea>', 'full') ?>
            <?php $field('home', t('Your website'), t('Linked at the bottom. Optional.'), '<input type="url" ' . $attrs('home') . ' maxlength="500" placeholder="https://example.com" value="' . $e($v['home']) . '">') ?>
            <?php $field('accent', t('Colour'), t('The line at the top of the page. Such as #2f6f4f. Optional.'), '<input type="text" ' . $attrs('accent') . ' maxlength="7" pattern="#[0-9A-Fa-f]{6}" placeholder="#2f6f4f" value="' . $e($v['accent']) . '">', 'sm') ?>
        </div></section>
        <section data-slot="settings-section" id="pp-visitors"><header><h3><?= t('Visitors') ?></h3></header><div data-part="body">
            <?php $toggle('indexed', t('Let search engines list it'), t('Off means it can only be found by people who have the address.'), (bool) $v['indexed']) ?>
            <?php $toggle('counts', t('Count visits'), match ($p['visits']) {
                'none' => t('Needs the Footfall plugin, which is not installed here.'),
                'full' => t('Footfall takes no more sites for this project. Remove one there first.'),
                default => t('Footfall counts them without cookies, beside the project\'s other sites.'),
            }, (bool) $v['counts']) ?>
        </div></section>
        <section data-slot="settings-section" id="pp-address"><header><h3><?= t('Address') ?></h3></header><div data-part="body">
            <?php $field('slug', t('Address on this Kanboard'), e('It starts with %s. Links to the old address stop working when you change it.', '<code>' . $e($prefix) . '</code>'), '<input type="text" ' . $attrs('slug') . ' required maxlength="63" spellcheck="false" autocapitalize="none" value="' . $e($v['slug']) . '">') ?>
        </div></section>
        <div class="form-actions" data-slot="save-bar"><span data-part="state" role="status"><?= t('All changes saved') ?></span><button type="button" class="btn" data-action="discard"><?= t('Discard') ?></button><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></div>
    </form>
    <section data-slot="settings-section" id="pp-domains" data-own-actions><header><h3><?= t('Your own domain') ?></h3></header><div data-part="body">
        <?php if ($p['domains'] === []): ?><p><?= t('Show the page at an address like status.example.com. The one above keeps working.') ?></p><?php endif ?>
        <?php foreach ($p['domains'] as $d): ?>
            <article class="pp-domain">
                <h4><?= $e($d['host']) ?> <span class="pp-state <?= $d['state'] ?>"><?= match ($d['state']) { 'works' => t('Works'), 'proven' => t('Waiting for its first visit'), default => t('Waiting for your records') } ?></span></h4>
                <?php if ($d['state'] !== 'works'): ?>
                    <p><?= $d['state'] === 'proven' ? t('We know it is yours. If the page does not open there, check the second record, and ask your administrator whether the proxy knows the domain.') : t('Enter both records where the domain is managed. Porch looks for them every ten minutes for a week.') ?></p>
                    <table class="pp-records"><thead><tr><th><?= t('Type') ?></th><th><?= t('Name') ?></th><th><?= t('Value') ?></th><th></th></tr></thead><tbody>
                        <?php foreach ([[$d['proof'], $d['state'] !== 'waiting'], [$d['point'], $d['points']]] as [$r, $found]): ?>
                            <tr><td><?= $e($r['type']) ?></td><td><code><?= $e($r['name']) ?></code></td><td><code><?= $e($r['value']) ?></code></td><td><?= $found ? t('Found') : '' ?></td></tr>
                        <?php endforeach ?>
                    </tbody></table>
                <?php endif ?>
                <div class="pp-actions"><?php if ($d['state'] === 'waiting'): ?><?= $button('checkDomain', t('Look now'), 'btn', ['domain_id' => $d['id']]) ?><?php endif ?><?= $button('removeDomain', t('Remove'), 'btn', ['domain_id' => $d['id']]) ?></div>
            </article>
        <?php endforeach ?>
        <?php if (count($p['domains']) < 3): ?>
            <form method="post" class="pp-new" action="<?= $this->porch->to('PorchManageController', 'addDomain', $pid) ?>"><?= $this->porch->token() ?><input type="hidden" name="page_id" value="<?= $id ?>">
                <label for="pp-host"><?= $p['domains'] === [] ? t('Domain') : t('Another domain') ?></label>
                <input type="text" id="pp-host" name="host" required maxlength="253" placeholder="status.example.com" spellcheck="false" autocapitalize="none"><button type="submit" class="btn"><?= t('Add it') ?></button></form>
        <?php endif ?>
    </div></section>
    <section data-slot="settings-section" data-tone="danger" id="pp-remove" data-own-actions><header><h3><?= t('Remove') ?></h3></header><div data-part="body">
        <div data-slot="setting" data-kind="action">
            <span data-part="label"><?= t('Remove this page') ?></span>
            <p class="form-help" data-part="desc"><?= t('Deletes the page and what is written on it.') ?></p>
            <div data-part="control"><a class="btn js-modal-confirm" data-variant="danger-outline" href="<?= $this->porch->to('PorchManageController', 'confirm', $pid, ['page_id' => $id]) ?>"><?= t('Remove…') ?></a></div>
        </div>
    </div></section>
</div>
