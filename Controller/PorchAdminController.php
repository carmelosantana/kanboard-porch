<?php

namespace Kanboard\Plugin\Porch\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Porch\Net\Outlet;

/** The whole server's switches, its domains and every page on it. Administrators only, and only in the page. */
final class PorchAdminController extends BaseController
{
    /** @param array<string, string> $errors by field */
    public function index(array $errors = [], ?array $values = null): void
    {
        $settings = $this->porchSettings;
        $names = $this->projectModel->getList(false);
        $pages = array_map(fn (array $p): array => $p + ['project' => $names[$p['project_id']] ?? '#' . $p['project_id'], 'address' => $this->porchPages->address($p)], $this->db->table('porch_pages')->notNull('published_at')->asc('title')->findAll());
        $this->response->html($this->helper->layout->config('Porch:admin/index', [
            'title' => t('Settings') . ' &gt; Porch', 'errors' => $errors, 'open' => $settings->isOpen(), 'locked' => Outlet::locked(), 'agents' => $settings->agents() === 'all', 'home' => $settings->home(),
            'v' => ($values ?? []) + ['target' => $settings->target() === $settings->home() ? '' : $settings->target()] + $settings->traefik(),
            'ask' => $settings->address() . '/porch/-/ask/' . $settings->key(), 'traefik' => $settings->address() . '/porch/-/traefik/' . $settings->key(),
            'pages' => $pages, 'titles' => array_column($pages, 'title', 'id'), 'domains' => $this->db->table('porch_domains')->notNull('held')->asc('host')->findAll(),
        ]));
    }

    public function save(): void
    {
        $values = $this->posted();
        $wrong = $this->porchSettings->save($values);
        if ($wrong !== []) {
            $this->index($wrong, array_filter($values, is_string(...)));

            return;
        }
        $this->done(t('Settings saved successfully.'));
    }

    public function newKey(): void
    {
        $this->posted();
        $this->configModel->save(['porch_key' => '']);
        $this->done(t('The old addresses stopped working. Put the new ones into your proxy.'));
    }

    /** Takes a page down for good measure, or lets it back up. */
    public function stop(): void
    {
        $values = $this->posted();
        $page = $this->porchPages->find((int) ($values['page_id'] ?? 0));
        if ($page === null) {
            throw new AccessForbiddenException();
        }
        $this->porchPages->update((int) $page['id'], ['stopped_at' => ($values['stop'] ?? '') === '1' ? ($this->porchClock)() : null]);
        $this->done(t('Saved.'));
    }

    /** Gives a host back that shows nothing any more. */
    public function release(): void
    {
        $domain = $this->porchDomains->find((int) ($this->posted()['domain_id'] ?? 0));
        if ($domain === null || $domain['page_id'] !== null && $this->porchPages->find((int) $domain['page_id']) !== null) {
            throw new AccessForbiddenException();
        }
        $this->porchDomains->release((int) $domain['id']);
        $this->done(t('This server treats the domain like any other again.'));
    }

    private function posted(): array
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();

        return $this->request->getRawFormValues();
    }

    private function done(string $said): void
    {
        $this->flash->success($said);
        $this->response->redirect($this->helper->url->to('PorchAdminController', 'index', ['plugin' => 'Porch']));
    }
}
