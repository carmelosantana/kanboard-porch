<?php

namespace Kanboard\Plugin\Porch\Test;

use Kanboard\Plugin\Porch\Api\Procedures;
use Kanboard\Plugin\Porch\Api\Tools;
use Kanboard\Plugin\Porch\Plugin;

require_once __DIR__ . '/PorchTestCase.php';

/** Whatever a manager can do in the page, a script and an agent can do too, with the same answers. */
final class ApiTest extends PorchTestCase
{
    public function testAScriptTakesAPageFromNothingToItsOwnDomain(): void
    {
        $project = $this->managed();
        $call = (new Procedures($this->container))->all();
        $page = $call['createPorchPage']($project, 'uptime', 'Sunroom')['page']['id'];
        $this->assertSame('Is it up?', $call['updatePorchPage']($page, title: 'Is it up?')['page']['title']);
        $this->assertSame('live', $call['publishPorchPage']($page)['page']['state']);
        $domain = $call['addPorchDomain']($page, 'status.sunroom.example')['domain'];
        $this->dns[$domain['proof']['name']] = [$domain['proof']['value']];
        $this->assertSame('proven', $call['checkPorchDomain']($domain['id'])['domain']['state']);
        $this->assertSame([$page, ['uptime']], [$call['getPorchPages']($project)['pages'][0]['id'], array_column($call['getPorchPages']($project)['kinds'], 'kind')]);
        $this->assertSame([], $call['removePorchDomain']($domain['id'])['page']['domains']);
        $this->assertSame('draft', $call['unpublishPorchPage']($page)['page']['state']);
        $this->assertSame($page, $call['getPorchPage']($page)['page']['id']);
        $this->assertSame(['removed' => $page], $call['removePorchPage']($page));
    }

    public function testAnAgentTakesTheSameWay(): void
    {
        $project = $this->managed();
        $call = (new Tools($this->container))->handlers();
        $page = $call['createPage'](['project_id' => $project, 'kind' => 'uptime', 'title' => 'Sunroom'])['page']['id'];
        $this->assertSame('#2f6f4f', $call['updatePage'](['page_id' => $page, 'accent' => '#2f6f4f'])['page']['accent']);
        $this->assertSame('live', $call['publishPage'](['page_id' => $page])['page']['state']);
        $domain = $call['addDomain'](['page_id' => $page, 'host' => 'status.sunroom.example'])['domain']['id'];
        $this->assertSame('missing', $call['checkDomain'](['domain_id' => $domain])['domain']['found']);
        $other = $call['createPage'](['project_id' => $project, 'kind' => 'uptime', 'title' => 'Another'])['page']['id'];
        try {
            $call['removeDomain'](['page_id' => $other, 'domain_id' => $domain]);
            $this->fail('Confirmed one page and changed another.');
        } catch (\InvalidArgumentException) {
            $this->assertSame($page, $call['removePage'](['page_id' => $other]) === ['removed' => $other] ? $page : 0);
        }
        $this->assertSame($domain, $call['removeDomain'](['page_id' => $page, 'domain_id' => $domain])['removed']);
        $this->assertCount(1, $call['listPages'](['project_id' => $project])['pages']);
        $this->assertSame($page, $call['getPage'](['page_id' => $page])['page']['id']);
        $this->assertSame('draft', $call['unpublishPage'](['page_id' => $page])['page']['state']);
        $this->assertSame($page, $call['removePage'](['page_id' => $page])['removed']);
    }

    public function testAToolThatWouldBeRefusedIsNotOffered(): void
    {
        $plugin = new Plugin($this->container);
        $offered = fn (): array => array_values(array_filter(['porch_read', 'porch_pages', 'porch_publish', 'porch_domains', 'porch_removal'], $plugin->isMcpToolEnabled(...)));
        $this->assertCount(5, $offered());
        $this->container['configModel']->save(['porch_agents' => 'draft']);
        $this->assertSame(['porch_read', 'porch_pages', 'porch_removal'], $offered());
    }

    public function testTheVersionAndWordsAreTheSameEverywhere(): void
    {
        $plugin = new Plugin($this->container);
        $file = json_decode((string) file_get_contents(__DIR__ . '/../plugin.json'), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame([$file['name'], $file['version'], $file['author'], $file['homepage'], $file['kanboard_version'], $file['description']], [
            $plugin->getPluginName(), $plugin->getPluginVersion(), $plugin->getPluginAuthor(), $plugin->getPluginHomepage(), $plugin->getCompatibleVersion(), html_entity_decode($plugin->getPluginDescription(), ENT_QUOTES),
        ]);
        $this->assertStringContainsString('## ' . $file['version'], (string) file_get_contents(__DIR__ . '/../CHANGELOG.md'));
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        foreach (array_keys((new Procedures($this->container))->all()) as $name) {
            $this->assertStringContainsString("`$name`", $readme);
        }
    }
}
