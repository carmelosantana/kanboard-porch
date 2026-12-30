<?php
$e = $this->porch->e(...);
$toggle = function (string $name, string $label, string $help, bool $on): void { ?>
    <div data-slot="setting" data-kind="toggle">
        <label for="pp-<?= $name ?>"><?= $label ?></label>
        <p class="form-help" data-part="desc" id="pp-<?= $name ?>-desc"><?= $help ?></p>
        <div data-part="control"><input type="checkbox" role="switch" data-slot="switch" id="pp-<?= $name ?>" name="<?= $name ?>" value="1" aria-describedby="pp-<?= $name ?>-desc"<?= $on ? ' checked' : '' ?>></div>
    </div>
<?php };
$field = function (string $name, string $label, string $help, string $placeholder) use ($errors, $v, $e): void { ?>
    <div data-slot="setting" data-width="lg">
        <label for="pp-<?= $name ?>"><?= $label ?></label>
        <p class="form-help" data-part="desc" id="pp-<?= $name ?>-desc"><?= $help ?></p>
        <div data-part="control"><input type="text" id="pp-<?= $name ?>" name="<?= $name ?>" value="<?= $e($v[$name]) ?>" placeholder="<?= $e($placeholder) ?>" spellcheck="false" autocapitalize="none" aria-describedby="pp-<?= $name ?>-desc pp-<?= $name ?>-error"<?= isset($errors[$name]) ? ' aria-invalid="true"' : '' ?>>
            <p data-part="error" id="pp-<?= $name ?>-error"<?= isset($errors[$name]) ? '' : ' hidden' ?>><?= $e($errors[$name] ?? '') ?></p></div>
    </div>
<?php };
$button = fn (string $action, string $label, array $fields = []): string => '<form method="post" action="' . $this->url->href('PorchAdminController', $action, ['plugin' => 'Porch']) . '">' . $this->porch->token()
    . implode('', array_map(static fn (string $n, mixed $f): string => '<input type="hidden" name="' . $n . '" value="' . $e($f) . '">', array_keys($fields), $fields)) . '<button type="submit" class="btn">' . $label . '</button></form>';
?>
<div class="page-header"><h2><?= t('Public pages') ?></h2></div>
<div data-slot="settings-page" data-layout="indexed">
    <div data-slot="settings-intro"><p><?= t('Pages that projects show to anyone. Project managers make them. Here you decide for the whole server.') ?></p></div>
    <?php if ($locked !== []): ?><p class="alert alert-error"><?= e('No public page can be shown. This server\'s PHP settings don\'t let Porch change %s. In the PHP-FPM pool, use php_flag and php_value for them instead of php_admin_flag and php_admin_value.', '<code>' . implode('</code>, <code>', $locked) . '</code>') ?></p><?php endif ?>
    <nav data-slot="settings-index" aria-label="<?= t('Settings sections') ?>"></nav>
    <form method="post" action="<?= $this->url->href('PorchAdminController', 'save', ['plugin' => 'Porch']) ?>" data-settings-form>
        <?= $this->porch->token() ?>
        <section data-slot="settings-section" id="pp-who"><header><h3><?= t('What is allowed') ?></h3></header><div data-part="body">
            <?php $toggle('open', t('Show public pages'), t('Off closes every one of them at once. Nothing is deleted.'), $open) ?>
            <?php $toggle('agents', t('Let agents publish'), t('Agents and scripts can do what their role in the project allows. Off, they can only prepare drafts and read.'), $agents) ?>
        </div></section>
        <section data-slot="settings-section" id="pp-where"><header><h3><?= t('Domains') ?></h3></header><div data-part="body">
            <?php $field('target', t('Where domains point'), $home === '' ? t('Set the application URL in Kanboard\'s settings first. Without it nobody can add a domain.') : e('Managers are told to point their domain here. Leave it empty for %s, or enter an IP address if domains without a prefix have to work.', '<code>' . $e($home) . '</code>'), $home) ?>
        </div></section>
        <section data-slot="settings-section" id="pp-traefik"><header><h3><?= t('Traefik') ?></h3></header><div data-part="body">
            <p><?= t('A new domain needs a certificate, and your proxy has to know the name for that. Set this up once and every later domain works by itself.') ?></p>
            <?php $field('service', t('Service'), t('Traefik\'s name for this Kanboard, as its dashboard shows it. Empty means the list below stays empty.'), 'kanboard@docker') ?>
            <?php $field('resolver', t('Certificate resolver'), t('The name in your Traefik settings.'), 'letsencrypt') ?>
            <?php $field('entry', t('Entry point'), t('The one for HTTPS.'), 'websecure') ?>
        </div></section>
        <div class="form-actions" data-slot="save-bar"><span data-part="state" role="status"><?= t('All changes saved') ?></span><button type="button" class="btn" data-action="discard"><?= t('Discard') ?></button><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></div>
    </form>
    <section data-slot="settings-section" id="pp-proxy" data-own-actions><header><h3><?= t('For your proxy') ?></h3></header><div data-part="body">
        <p><?= t('Caddy, on-demand TLS, "ask":') ?><br><code class="pp-long"><?= $e($ask) ?></code></p>
        <p><?= t('Traefik, HTTP provider, "endpoint":') ?><br><code class="pp-long"><?= $e($traefik) ?></code></p>
        <p class="form-help"><?= t('They only tell which domains show a page. The README has both examples.') ?></p>
        <?= $button('newKey', t('Make new addresses')) ?>
    </div></section>
    <section data-slot="settings-section" id="pp-all" data-own-actions><header><h3><?= t('Published pages') ?></h3></header><div data-part="body">
        <?php if ($pages === []): ?><p><?= t('None yet.') ?></p><?php else: ?>
        <div data-slot="record-list"><?php foreach ($pages as $p): ?>
            <div data-part="record">
                <div data-part="title"><a href="<?= $e($p['address']) ?>" target="_blank" rel="noopener"><?= $e($p['title']) ?></a></div>
                <div data-part="meta"><?= $e($p['project']) ?> · <?= $e(preg_replace('~^https?://|/$~', '', $p['address'])) ?><?= $p['stopped_at'] !== null ? ' · ' . t('Down since %s', $this->dt->datetime($p['stopped_at'])) : '' ?></div>
                <div data-part="actions"><?= $button('stop', $p['stopped_at'] === null ? t('Take down') : t('Let it back up'), ['page_id' => $p['id'], 'stop' => $p['stopped_at'] === null ? 1 : 0]) ?></div>
            </div>
        <?php endforeach ?></div><?php endif ?>
    </div></section>
    <section data-slot="settings-section" id="pp-held" data-own-actions><header><h3><?= t('Domains on this server') ?></h3></header><div data-part="body">
        <?php if ($domains === []): ?><p><?= t('None yet.') ?></p><?php else: ?>
        <div data-slot="record-list"><?php foreach ($domains as $d): $title = $d['page_id'] === null ? null : $titles[$d['page_id']] ?? null; $gone = $d['page_id'] === null || $this->porch->page((int) $d['page_id']) === null; ?>
            <div data-part="record">
                <div data-part="title"><?= $e($d['host']) ?></div>
                <div data-part="meta"><?= $gone ? t('Its page is gone. It shows nothing, so that nobody meets a login there.') : $e($title ?? t('Its page is not published.')) ?></div>
                <div data-part="actions"><?= $gone ? $button('release', t('Give it back'), ['domain_id' => $d['id']]) : '' ?></div>
            </div>
        <?php endforeach ?></div><?php endif ?>
    </div></section>
</div>
