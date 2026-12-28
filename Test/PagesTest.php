<?php

namespace Kanboard\Plugin\Porch\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Porch\Model\Access;
use Kanboard\Plugin\Porch\Model\Pages;

require_once __DIR__ . '/PorchTestCase.php';

final class PagesTest extends PorchTestCase
{
    public function testAManagerMakesAPageAndPublishesIt(): void
    {
        $project = $this->managed();
        $made = $this->container['porchActions']->create($project, 'uptime', '  Sunroom   status ')['page'];

        $this->assertSame(['uptime', 'Sunroom status', 'sunroom-status', 'draft', 'https://kb.example/porch/sunroom-status'], [$made['kind'], $made['title'], $made['slug'], $made['state'], $made['address']]);
        $this->assertNull($this->visit('https://kb.example/porch/sunroom-status')['cache'] ?? null);
        $this->assertSame(404, $this->visit('https://kb.example/porch/sunroom-status')['status']);

        $live = $this->container['porchActions']->publish($made['id'])['page'];
        $this->assertSame(['live', '2027-01-15T08:00:00Z'], [$live['state'], $live['published_at']]);
        $this->assertSame('All good.', $this->visit('https://kb.example/porch/sunroom-status')['body']);
        $this->assertSame([['created', 'sunroom-status'], ['published', 'sunroom-status']], $this->told);

        $this->container['porchActions']->unpublish($made['id']);
        $this->assertSame(404, $this->visit('https://kb.example/porch/sunroom-status')['status'], 'also right away, whatever was kept');
    }

    public function testAPageWaitsUntilItsKindIsReady(): void
    {
        $id = $this->container['porchActions']->create($this->managed(), 'uptime', 'Sunroom')['page']['id'];
        $this->notReady = 'Choose what is on it first.';
        $this->expectExceptionMessage('Choose what is on it first.');
        $this->container['porchActions']->publish($id);
    }

    public function testTheAddressIsFreeAndPlain(): void
    {
        $project = $this->managed();
        $this->assertSame('sunroom', $this->container['porchActions']->create($project, 'uptime', 'Sunroom')['page']['slug']);
        $this->assertSame('sunroom-2', $this->container['porchActions']->create($project, 'uptime', 'Sunroom')['page']['slug'], 'a name nobody typed gets a number');
        $this->assertSame('cafe-gruen-and-more', $this->container['porchActions']->create($project, 'uptime', 'Café Grün & more')['page']['slug']);
        $this->assertSame('page', $this->container['porchActions']->create($project, 'uptime', '温室')['page']['slug']);
        foreach (['sunroom', 'Sun room', '-', 'a/b', str_repeat('a', 64), 'über'] as $slug) {
            try {
                $this->container['porchActions']->create($project, 'uptime', 'Other', $slug);
                $this->fail($slug);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testChangesAreCheckedBeforeAnythingIsSaved(): void
    {
        $id = $this->live($this->managed());
        $page = $this->container['porchActions']->update($id, ['title' => 'Is it up?', 'intro' => "Plants.\nAnd shelves.", 'home' => 'https://sunroom.example/', 'accent' => '#2F6F4F', 'indexed' => false])['page'];
        $this->assertSame(['Is it up?', "Plants.\nAnd shelves.", 'https://sunroom.example/', '#2f6f4f', false], [$page['title'], $page['intro'], $page['home'], $page['accent'], $page['indexed']]);

        foreach ([['title' => ''], ['title' => str_repeat('a', 81)], ['intro' => str_repeat('a', 401)], ['home' => 'javascript:alert(1)'], ['home' => 'https://a b/'], ['accent' => 'red;}'], ['slug' => 'No'], ['owner' => 2], []] as $wrong) {
            try {
                $this->container['porchActions']->update($id, $wrong + ($wrong === [] ? [] : ['intro' => 'changed'] + $wrong));
                $this->fail(json_encode($wrong));
            } catch (InvalidArgumentException) {
                $this->assertSame("Plants.\nAnd shelves.", $this->container['porchActions']->page($id)['page']['intro']);
            }
        }
    }

    public function testOnlyManagersChangePagesAndOnlyMembersReadThem(): void
    {
        $project = $this->managed();
        $id = $this->live($project);
        $member = $this->login('ben');
        $this->container['projectUserRoleModel']->addUser($project, $member, Role::PROJECT_MEMBER);
        $this->container['memoryCache']->flush();
        $this->assertCount(1, $this->container['porchActions']->pages($project)['pages']);
        $this->refused(['update', $id, ['title' => 'Mine']], ['create', $project, 'uptime', 'Mine'], ['publish', $id], ['unpublish', $id], ['remove', $id], ['addDomain', $id, 'status.sunroom.example']);

        $this->login('eve');
        $this->refused(['pages', $project], ['page', $id], ['update', $id, ['title' => 'Mine']], ['page', 999], ['page', 'x']);
    }

    public function testAgentsMayWorkOnPagesUnlessAnAdministratorKeepsThatForPeople(): void
    {
        $project = $this->managed();
        $id = $this->container['porchActions']->create($project, 'uptime', 'Sunroom')['page']['id'];
        $this->container['porchAccess']->via(Access::MCP);
        $this->assertSame('live', $this->container['porchActions']->publish($id)['page']['state']);

        $this->container['configModel']->save(['porch_agents' => 'draft']);
        $this->assertSame('Shop', $this->container['porchActions']->update($this->container['porchActions']->create($project, 'uptime', 'Draft')['page']['id'], ['title' => 'Shop'])['page']['title'], 'nobody sees a draft');
        $this->refused(['publish', $id], ['unpublish', $id], ['remove', $id], ['update', $id, ['title' => 'Other']], ['addDomain', $id, 'status.sunroom.example']);
        $this->assertCount(2, $this->container['porchActions']->pages($project)['pages']);
    }

    public function testRemovingAPageTakesItAway(): void
    {
        $project = $this->managed();
        $id = $this->live($project);
        $this->assertSame(['removed' => $id], $this->container['porchActions']->remove($id));
        $this->assertSame(404, $this->visit('https://kb.example/porch/sunroom')['status']);
        $this->assertSame(['removed', 'sunroom'], end($this->told));
        $this->assertSame([], $this->container['porchActions']->pages($project)['pages']);
    }

    public function testAProjectHoldsAFewPages(): void
    {
        $project = $this->managed();
        for ($i = 0; $i < 10; ++$i) {
            $this->container['porchActions']->create($project, 'uptime', 'Page');
        }
        $this->expectException(InvalidArgumentException::class);
        $this->container['porchActions']->create($project, 'uptime', 'Page');
    }

    private function refused(array ...$calls): void
    {
        foreach ($calls as $call) {
            $action = array_shift($call);
            try {
                $this->container['porchActions']->$action(...$call);
                $this->fail($action);
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** The page is a draft when an agent asks, and published before its change is in. */
    public function testADraftPublishedMeanwhileIsNotChanged(): void
    {
        $id = $this->container['porchActions']->create($this->managed(), 'uptime', 'Sunroom status', 'sunroom')['page']['id'];
        $this->container['configModel']->save(['porch_agents' => 'draft']);
        $this->container['porchAccess']->via('mcp');
        unset($this->container['porchPages']);
        $this->container['porchPages'] = new class ($this->container) extends Base {
            private Pages $pages;

            public function hold(int $id): ?array
            {
                $this->db->table('porch_pages')->eq('id', $id)->update(['published_at' => 1]);

                return $this->pages()->hold($id);
            }

            public function __call(string $name, array $args): mixed
            {
                return $this->pages()->$name(...$args);
            }

            private function pages(): Pages
            {
                return $this->pages ??= new Pages($this->container);
            }
        };
        foreach (['update' => [['title' => 'Mine now']], 'remove' => []] as $action => $args) {
            try {
                $this->container['porchActions']->$action($id, ...$args);
                $this->fail($action);
            } catch (AccessDeniedException) {
                $this->assertSame(['Sunroom status', null], array_values(array_intersect_key($this->container['porchPages']->find($id), ['title' => 1, 'published_at' => 1])));
            }
        }
    }
}
