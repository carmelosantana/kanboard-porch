<?php

namespace Kanboard\Plugin\Porch\Controller;

use Kanboard\Controller\BaseController;

/** The project's public pages, for every member to see. */
final class PorchController extends BaseController
{
    public function index(): void
    {
        $project = $this->getProject();
        $id = (int) $project['id'];
        $kinds = $this->porchKinds->all();
        $this->response->html($this->helper->layout->project('Porch:page/index', [
            'project' => $project, 'title' => t('Public pages'), 'pid' => $id, 'pages' => $this->porchActions->pages($id)['pages'], 'kinds' => $kinds,
            'manage' => $this->porchAccess->may('show', $id), 'open' => $this->porchSettings->isOpen(),
        ]));
    }
}
