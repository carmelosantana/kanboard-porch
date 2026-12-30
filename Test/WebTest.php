<?php

namespace Kanboard\Plugin\Porch\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;

require_once __DIR__ . '/PorchTestCase.php';

/** The managers' and the administrator's pages, asked the way the router would. */
final class WebTest extends PorchTestCase
{
    /** @var array{string, mixed} html or redirect */
    private array $answer = ['none', ''];
    private int $project = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $response = $this->createMock(Response::class);
        foreach (['html', 'redirect'] as $kind) {
            $response->method($kind)->willReturnCallback(function (string $data) use ($kind): void {
                $this->answer = [$kind, $data];
            });
        }
        $this->container['response'] = $response;
        $this->project = $this->managed();
    }

    public function testAManagerMakesNamesAndPublishesAPage(): void
    {
        $this->assertStringContainsString('No page yet.', $this->ask('PorchController', 'index'));
        $this->assertStringContainsString('page_id=1', html_entity_decode($this->post('create', ['kind' => 'uptime', 'title' => 'Sunroom <status>'])));
        $page = $this->ask('PorchManageController', 'index', ['page_id' => 1]);
        $this->assertStringContainsString('Sunroom &lt;status&gt;', $page);
        $this->assertStringContainsString('kb.example/porch/sunroom-status', $page);
        $this->assertStringContainsString('<code>https://kb.example/porch/</code>', $page, 'tags in a sentence are tags');
        $this->assertStringNotContainsString('&lt;strong', $page);

        $this->post('save', ['page_id' => 1, 'title' => 'Sunroom', 'intro' => 'Plants.', 'slug' => 'sunroom', 'home' => '', 'accent' => '#2f6f4f', 'indexed' => '1']);
        $saved = $this->container['porchPages']->find(1);
        $this->assertSame(['Sunroom', 'sunroom', 1, 0], [$saved['title'], $saved['slug'], (int) $saved['indexed'], (int) $saved['counts']]);
        $this->post('publish', ['page_id' => 1]);
        $this->assertSame(200, $this->visit('https://kb.example/porch/sunroom')['status']);
        $this->post('unpublish', ['page_id' => 1]);
        $this->assertSame(404, $this->visit('https://kb.example/porch/sunroom')['status']);
        $this->assertStringContainsString('Remove this page?', $this->ask('PorchManageController', 'confirm', ['page_id' => 1]));
        $this->post('remove', ['page_id' => 1]);
        $this->assertNull($this->container['porchPages']->find(1));
    }

    public function testAMistakeStaysOnItsFieldWithWhatWasTyped(): void
    {
        $id = $this->live($this->project);
        $html = $this->post('save', ['page_id' => $id, 'title' => 'New name', 'intro' => '', 'slug' => 'No good', 'home' => 'nowhere', 'accent' => '']);
        foreach (['An address has small letters', 'Enter a web address', 'value="New name"', 'value="No good"', 'value="nowhere"', 'aria-invalid="true"'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertSame('Sunroom status', $this->container['porchPages']->find($id)['title']);
    }

    public function testTheTwoRecordsAreShownUntilTheDomainWorks(): void
    {
        $id = $this->live($this->project);
        $this->post('addDomain', ['page_id' => $id, 'host' => 'status.sunroom.example']);
        $domain = $this->container['porchDomains']->ofPage($id)[0];
        $html = $this->ask('PorchManageController', 'index', ['page_id' => $id]);
        foreach (['_porch.status.sunroom.example', 'porch=' . $domain['token'], 'CNAME', 'kb.example', 'Look now'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->dns['_porch.status.sunroom.example'] = ['porch=' . $domain['token']];
        $this->post('checkDomain', ['page_id' => $id, 'domain_id' => $domain['id']]);
        $this->assertStringContainsString('Not reachable yet', $this->ask('PorchManageController', 'index', ['page_id' => $id]));
        $this->reach[] = 'https://status.sunroom.example';
        $this->post('checkDomain', ['page_id' => $id, 'domain_id' => $domain['id']]);
        $html = $this->ask('PorchManageController', 'index', ['page_id' => $id]);
        $this->assertStringContainsString('https://status.sunroom.example/', $html);
        $this->assertStringNotContainsString('porch=' . $domain['token'], $html);
        $this->post('removeDomain', ['page_id' => $id, 'domain_id' => $domain['id']]);
        $this->assertSame([], $this->container['porchDomains']->ofPage($id));
    }

    public function testNobodyReachesAnotherProjectsPage(): void
    {
        $id = $this->live($this->project);
        $domain = (int) $this->container['porchActions']->addDomain($id, 'status.sunroom.example')['domain']['id'];
        $mine = $this->live($this->managed('ben'), 'mine');
        $this->project = 2;
        foreach (['save', 'publish', 'unpublish', 'addDomain', 'remove'] as $action) {
            $this->forbidden(fn () => $this->post($action, ['page_id' => $id, 'host' => 'a.example']));
        }
        foreach (['checkDomain', 'removeDomain'] as $action) {
            $this->forbidden(fn () => $this->post($action, ['page_id' => $mine, 'domain_id' => $domain]));
        }
        $this->forbidden(fn () => $this->ask('PorchManageController', 'publish', ['page_id' => $mine]));
        $this->forbidden(fn () => $this->post('publish', ['page_id' => $mine, 'csrf_token' => 'wrong']));
    }

    /** Before 1.2.55 Kanboard believed the first address in X-Forwarded-For, which the visitor writes. */
    public function testItAsksForAKanboardThatKnowsWhoItsVisitorIs(): void
    {
        $asked = json_decode((string) file_get_contents(__DIR__ . '/../plugin.json'), true)['kanboard_version'];
        $this->assertSame($asked, (new \Kanboard\Plugin\Porch\Plugin($this->container))->getCompatibleVersion());
        $this->assertTrue(version_compare(ltrim($asked, '>='), '1.2.55', '>='));
    }

    /** A server may lock settings that Porch needs, and then no page is shown. Test/fpm has the real thing. */
    public function testAnAdministratorHearsWhyNoPageIsShown(): void
    {
        $before = [ini_get('display_errors'), ini_get('error_prepend_string'), error_reporting()];
        $this->assertStringNotContainsString('No public page can be shown', $this->ask('PorchAdminController', 'index'));
        $this->assertSame($before, [ini_get('display_errors'), ini_get('error_prepend_string'), error_reporting()], 'looking changes nothing');
        $html = $this->container['template']->render('Porch:admin/index', ['locked' => ['display_errors'], 'errors' => [], 'open' => true, 'agents' => true, 'home' => 'kb.example', 'v' => ['target' => '', 'service' => '', 'resolver' => '', 'entry' => ''], 'ask' => '', 'traefik' => '', 'pages' => [], 'titles' => [], 'domains' => []]);
        $this->assertStringContainsString('don&#039;t let Porch change <code>display_errors</code>', str_replace("don't", 'don&#039;t', $html));
    }

    public function testAnAdministratorDecidesForTheServer(): void
    {
        $id = $this->live($this->project);
        $domain = $this->proven($id, 'status.sunroom.example');
        $this->login('root', Role::APP_ADMIN);
        $html = $this->ask('PorchAdminController', 'index');
        foreach (['Sunroom status', 'status.sunroom.example', '/porch/-/ask/' . $this->container['porchSettings']->key(), 'Take down'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertStringNotContainsString('Give it back', $html);
        $this->assertStringNotContainsString('&lt;code', $html);

        $this->assertStringContainsString('Enter a name such as pages.example.com', $this->post('save', ['open' => '1', 'target' => 'not a name'], 'PorchAdminController'));
        $this->post('save', ['agents' => '1', 'target' => '198.51.100.7', 'service' => 'kanboard@docker'], 'PorchAdminController');
        $this->assertSame([false, 'all', '198.51.100.7'], [$this->container['porchSettings']->isOpen(), $this->container['porchSettings']->agents(), $this->container['porchSettings']->target()]);
        $this->post('save', ['open' => '1', 'target' => ''], 'PorchAdminController');
        $this->assertSame([true, 'draft'], [$this->container['porchSettings']->isOpen(), $this->container['porchSettings']->agents()]);

        $this->post('stop', ['page_id' => $id, 'stop' => '1'], 'PorchAdminController');
        $this->assertSame(404, $this->visit('https://kb.example/porch/sunroom')['status']);
        $this->post('stop', ['page_id' => $id, 'stop' => '0'], 'PorchAdminController');
        $this->assertSame(200, $this->visit('https://kb.example/porch/sunroom')['status']);

        $this->forbidden(fn () => $this->post('release', ['domain_id' => $domain], 'PorchAdminController'));
        $this->container['porchPages']->remove($id);
        $this->assertStringContainsString('Give it back', $this->ask('PorchAdminController', 'index'));
        $this->post('release', ['domain_id' => $domain], 'PorchAdminController');
        $this->assertNull($this->visit('https://status.sunroom.example/'));
        $key = $this->container['porchSettings']->key();
        $this->post('newKey', [], 'PorchAdminController');
        $this->assertNotSame($key, $this->container['porchSettings']->key());
    }

    private function post(string $action, array $fields, string $controller = 'PorchManageController'): string
    {
        return $this->ask($controller, $action, [], array_map(strval(...), $fields) + ['csrf_token' => $this->container['token']->getReusableCSRFToken()]);
    }

    private function ask(string $controller, string $action, array $query = [], ?array $post = null): string
    {
        $this->answer = ['none', ''];
        $this->container['memoryCache']->flush(); // lives for one request
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $post === null ? 'GET' : 'POST', 'PHP_SELF' => '/index.php', 'QUERY_STRING' => ''],
            array_map(strval(...), $query) + ['project_id' => (string) $this->project, 'controller' => $controller, 'action' => $action, 'plugin' => 'Porch'], $post ?? []);
        $class = 'Kanboard\\Plugin\\Porch\\Controller\\' . $controller;
        (new $class($this->container))->$action();
        $this->container['memoryCache']->flush();

        return $this->answer[1];
    }

    private function forbidden(\Closure $do): void
    {
        try {
            $do();
            $this->fail('This was allowed.');
        } catch (AccessForbiddenException) {
            $this->addToAssertionCount(1);
        }
    }
}
