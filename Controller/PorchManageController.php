<?php

namespace Kanboard\Plugin\Porch\Controller;

use Closure;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

/** Making, naming and publishing pages. For the project's managers. */
final class PorchManageController extends BaseController
{
    /** @param array<string, string> $errors by field */
    public function index(array $errors = [], ?array $values = null): void
    {
        $project = $this->getProject();
        $page = $this->thePage((int) $project['id']);
        $view = $this->porchActions->page($page['id'])['page'];
        $kind = $this->porchKinds->all()[$page['kind']] ?? null;
        $this->response->html($this->helper->layout->project('Porch:page/page', [
            'project' => $project, 'title' => $page['title'], 'pid' => (int) $project['id'], 'p' => $view, 'v' => ($values ?? []) + $view, 'errors' => $errors, 'kind' => $kind,
            'setup' => isset($kind['setup']) ? $kind['setup']($page) : null, 'wrong' => $this->porchKinds->refusal($page), 'open' => $this->porchSettings->isOpen(),
            'prefix' => $this->porchSettings->address() . '/porch/',
        ]));
    }

    public function create(): void
    {
        $project = $this->posted();
        $made = null;
        $this->attempt(function () use ($project, &$made): void {
            $made = $this->porchActions->create($project, $this->text('kind'), $this->text('title'))['page'];
        });
        $kind = $made === null ? null : $this->porchKinds->all()[$made['kind']];
        if (isset($kind['setup'])) { // what is on it comes first
            $this->response->redirect($kind['setup']($this->porchPages->find($made['id'])));

            return;
        }
        $made === null ? $this->go('PorchController', $project) : $this->go('PorchManageController', $project, ['page_id' => $made['id']]);
    }

    public function save(): void
    {
        $project = $this->posted();
        $page = $this->thePage($project);
        $values = [];
        foreach (['title', 'intro', 'slug', 'home', 'accent'] as $name) {
            $values[$name] = $this->text($name);
        }
        $values += ['indexed' => $this->text('indexed') === '1', 'counts' => $this->text('counts') === '1'];
        $wrong = $this->porchPages->refusals($this->porchActions->clean($values), (int) $page['id']);
        if ($wrong !== []) {
            $this->index($wrong, $values);

            return;
        }
        $this->attempt(fn () => $this->porchActions->update($page['id'], $values), t('Saved.'));
        $this->go('PorchManageController', $project, ['page_id' => $page['id']]);
    }

    public function publish(): void
    {
        $this->change(fn (int $id) => $this->porchActions->publish($id), t('Anyone can open the page now.'));
    }

    public function unpublish(): void
    {
        $this->change(fn (int $id) => $this->porchActions->unpublish($id), t('Nobody outside can open the page any more.'));
    }

    public function addDomain(): void
    {
        $this->change(fn (int $id) => $this->porchActions->addDomain($id, $this->text('host')), t('Now enter the two records where the domain is managed.'));
    }

    public function checkDomain(): void
    {
        $this->change(function (int $page): void {
            $domain = $this->porchActions->checkDomain($this->theDomain($page))['domain'];
            $domain['state'] === 'waiting' ? $this->flash->failure(match ($domain['found']) {
                'silent' => t('No name server answered. Try again in a few minutes.'),
                'taken' => t('Another plugin on this server uses that domain. Ask your administrator.'),
                'other' => t('There is a porch= record, but with another value. Copy it again from below.'),
                default => t('The record is not there yet. It can take up to an hour after you entered it. Porch keeps looking by itself for a week.'),
            }) : $this->flash->success($domain['state'] === 'works' ? t('The page shows there now.') : ($domain['points'] ? t('The domain is yours and leads here. Its certificate is not ready yet.') : t('The domain is yours. The page shows there as soon as it points here.')));
        });
    }

    public function removeDomain(): void
    {
        $this->change(fn (int $page) => $this->porchActions->removeDomain($this->theDomain($page)), t('The page is no longer on that domain.'));
    }

    public function confirm(): void
    {
        $project = $this->getProject();
        $this->response->html($this->template->render('Porch:page/remove', ['pid' => (int) $project['id'], 'page' => $this->thePage((int) $project['id'])]));
    }

    public function remove(): void
    {
        $project = $this->posted();
        $page = $this->thePage($project);
        $this->attempt(fn () => $this->porchActions->remove($page['id']), t('The page is gone.'));
        $this->go('PorchController', $project);
    }

    private function change(Closure $do, string $done = ''): void
    {
        $project = $this->posted();
        $id = (int) $this->thePage($project)['id'];
        $this->attempt(fn () => $do($id), $done);
        $this->go('PorchManageController', $project, ['page_id' => $id]);
    }

    /** The page in the address, if it belongs to the project in the address. */
    private function thePage(int $project): array
    {
        $page = $this->porchPages->find($this->number('page_id'));
        if ($page === null || (int) $page['project_id'] !== $project) {
            throw new AccessForbiddenException();
        }

        return $page;
    }

    private function theDomain(int $page): int
    {
        $domain = $this->porchDomains->find($this->number('domain_id'));
        if ($domain === null || (int) $domain['page_id'] !== $page) {
            throw new AccessForbiddenException();
        }

        return (int) $domain['id'];
    }

    /** @return int the project */
    private function posted(): int
    {
        $project = (int) $this->getProject()['id'];
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();

        return $project;
    }

    /** Runs an action. Its refusal becomes the message, a missing right the usual error page. */
    private function attempt(Closure $do, string $done = ''): void
    {
        try {
            $do();
        } catch (InvalidArgumentException $e) {
            $this->flash->failure($e->getMessage());

            return;
        } catch (AccessDeniedException) {
            throw new AccessForbiddenException();
        }
        if ($done !== '') {
            $this->flash->success($done);
        }
    }

    private function go(string $controller, int $project, array $params = []): void
    {
        $this->response->redirect($this->helper->url->to($controller, 'index', ['plugin' => 'Porch', 'project_id' => $project] + $params));
    }

    private function number(string $name): int
    {
        $value = $this->request->getRawValue($name) ?? $this->request->getStringParam($name, '0');

        return is_string($value) && ctype_digit($value) && strlen($value) < 10 ? (int) $value : 0;
    }

    private function text(string $name): string
    {
        $value = $this->request->getRawValue($name);

        return is_string($value) ? $value : '';
    }
}
