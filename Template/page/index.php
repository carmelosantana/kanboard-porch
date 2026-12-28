<?php $e = $this->porch->e(...) ?>
<div class="page-header"><h2><?= t('Public pages') ?></h2></div>
<div data-slot="settings-page" data-layout="split" data-scope="project">
    <div data-slot="settings-intro"><p><?= t('Pages anyone can open without a login. They show only what you choose, never the board.') ?></p></div>
    <?php if (!$open): ?><p class="alert"><?= t('An administrator closed all public pages. Nobody outside can open them.') ?></p><?php endif ?>
    <section data-slot="settings-section" id="pp-pages" data-own-actions><header><h3><?= t('Pages') ?></h3></header><div data-part="body">
        <?php if ($pages === []): ?><p><?= t('No page yet.') ?></p><?php else: ?>
        <div data-slot="record-list"><?php foreach ($pages as $p): ?>
            <div data-part="record">
                <div data-part="title"><?php if ($manage): ?><a href="<?= $this->porch->to('PorchManageController', 'index', $pid, ['page_id' => $p['id']]) ?>"><?= $e($p['title']) ?></a><?php else: ?><?= $e($p['title']) ?><?php endif ?>
                    <span class="pp-state <?= $p['state'] ?>"><?= match ($p['state']) { 'live' => t('Live'), 'stopped' => t('Taken down'), default => t('Draft') } ?></span></div>
                <div data-part="meta"><?= $e($kinds[$p['kind']]['title'] ?? $p['kind']) ?><?php if ($p['state'] === 'live'): ?> · <a href="<?= $e($p['address']) ?>" target="_blank" rel="noopener"><?= $e(preg_replace('~^https?://|/$~', '', $p['address'])) ?></a><?php endif ?></div>
                <div data-part="actions"></div>
            </div>
        <?php endforeach ?></div><?php endif ?>
    </div></section>
    <?php if ($manage): ?>
        <section data-slot="settings-section" id="pp-new" data-own-actions><header><h3><?= t('New page') ?></h3></header><div data-part="body">
            <?php if ($kinds === []): ?><p><?= t('No plugin here has a public page to offer. Lookout has one for uptime.') ?></p><?php endif ?>
            <?php foreach ($kinds as $kind): ?>
                <form method="post" class="pp-new" action="<?= $this->porch->to('PorchManageController', 'create', $pid) ?>">
                    <?= $this->porch->token() ?><input type="hidden" name="kind" value="<?= $e($kind['kind']) ?>">
                    <label for="pp-title-<?= $e($kind['kind']) ?>"><?= $e($kind['title']) ?></label>
                    <p class="form-help" id="pp-about-<?= $e($kind['kind']) ?>"><?= $e($kind['about'] ?? '') ?></p>
                    <input type="text" id="pp-title-<?= $e($kind['kind']) ?>" name="title" aria-describedby="pp-about-<?= $e($kind['kind']) ?>" required maxlength="80" value="<?= $e(t('%s status', $project['name'])) ?>">
                    <button type="submit" class="btn btn-blue"><?= t('Make a draft') ?></button>
                </form>
            <?php endforeach ?>
        </div></section>
    <?php endif ?>
</div>
