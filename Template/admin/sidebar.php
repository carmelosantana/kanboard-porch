<?php if ($this->user->isAdmin()): ?>
    <li <?= $this->app->checkMenuSelection('PorchAdminController', '', 'Porch') ?>><?= $this->url->link(t('Public pages'), 'PorchAdminController', 'index', ['plugin' => 'Porch']) ?></li>
<?php endif ?>
