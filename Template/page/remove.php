<div class="page-header"><h2><?= t('Remove this page?') ?></h2></div>
<div class="confirm">
    <p class="alert alert-info"><?= t('Its address, its settings and everything written on "%s" are deleted. To hide it and keep all that, take it offline instead.', $page['title']) ?></p>
    <form method="post" action="<?= $this->porch->to('PorchManageController', 'remove', $pid) ?>"><?= $this->porch->token() ?><input type="hidden" name="page_id" value="<?= (int) $page['id'] ?>">
        <div class="form-actions"><button type="submit" class="btn btn-red"><?= t('Remove it') ?></button> <?= t('or') ?> <a href="#" class="js-modal-close"><?= t('cancel') ?></a></div></form>
</div>
