<?php if ($this->user->hasProjectAccess('PorchController', 'index', $project['id'])): ?>
    <li><?= $this->url->icon('globe', t('Public pages'), 'PorchController', 'index', ['plugin' => 'Porch', 'project_id' => $project['id']]) ?></li>
<?php endif ?>
