<?php

namespace Kanboard\Plugin\Porch\Test;

require_once __DIR__ . '/PorchTestCase.php';

/** Footfall stands in here as the few calls Porch makes. The real one is used in VisitsWithFootfallTest. */
final class VisitsTest extends PorchTestCase
{
    /** @var array<int, array> */
    private array $sites = [];
    private array $hits = [];
    private bool $full = false;

    protected function setUp(): void
    {
        parent::setUp();
        $sites = &$this->sites;
        $hits = &$this->hits;
        $full = &$this->full;
        $this->container['footfallSites'] = function () use (&$sites, &$full): object { return new class ($sites, $full) {
            public function __construct(private array &$sites, private bool &$full)
            {
            }

            public function create(int $project, string $name, string $domain, int $now): int
            {
                if ($this->full) {
                    return 0;
                }
                $id = count($this->sites) + 1;
                $this->sites[$id] = ['id' => $id, 'project_id' => $project, 'public_id' => 'site' . $id, 'name' => $name, 'domain' => $domain, 'enabled' => 1];

                return $id;
            }

            public function update(int $project, int $id, string $name, string $domain): bool
            {
                $this->sites[$id] = ['name' => $name, 'domain' => $domain] + $this->sites[$id];

                return true;
            }

            public function setEnabled(int $project, int $id, bool $on): bool
            {
                $this->sites[$id]['enabled'] = (int) $on;

                return true;
            }

            public function find(int $project, int $id): ?array
            {
                return $this->sites[$id] ?? null;
            }
        }; };
        $this->container['footfallIngest'] = function () use (&$hits): object { return new class ($hits) {
            public function __construct(private array &$hits)
            {
            }

            public function record(string $body, array $server, string $ip, int $now): string
            {
                $this->hits[] = json_decode($body, true) + ['ip' => $ip, 'origin' => $server['HTTP_ORIGIN'] ?? null, 'agent' => $server['HTTP_USER_AGENT'] ?? ''];

                return 'ok';
            }
        }; };
        $this->answers['/'] = ['page' => ['title' => 'Up', 'body' => 'Up', 'count' => '/'], 'cache' => 15];
    }

    public function testAPublishedPageIsCountedWithoutAnyoneSettingItUp(): void
    {
        $id = $this->live($this->managed());
        $this->assertSame(['name' => 'Sunroom status', 'domain' => 'kb.example', 'enabled' => 1], array_intersect_key($this->sites[1], ['name' => 1, 'domain' => 1, 'enabled' => 1]));
        $this->assertSame(['on', 1], [$this->container['porchVisits']->state($this->container['porchPages']->find($id)), $this->siteOf($id)]);
        $this->assertSame([1], $this->container['porchVisits']->sites());

        $html = $this->visit('https://kb.example/porch/sunroom')['body'];
        $this->assertStringContainsString('data-to="/porch/sunroom/hit" data-path="/"', $html);
        $this->assertStringNotContainsString('site1', $html);
        $sent = $this->visit('https://kb.example/porch/sunroom/hit', 'POST', '{"p":"/","r":"sunroom.example","l":"en","w":390}', ['HTTP_ORIGIN' => 'https://kb.example', 'HTTP_USER_AGENT' => 'Phone']);
        $this->assertSame([204, ''], [$sent['status'], $sent['body']]);
        $this->assertSame([['s' => 'site1', 'h' => 'kb.example', 'p' => '/', 'r' => 'sunroom.example', 'l' => 'en', 'w' => 390, 'ip' => '203.0.113.9', 'origin' => null, 'agent' => 'Phone']], $this->hits);
    }

    public function testTheCountFollowsThePageToItsDomain(): void
    {
        $id = $this->live($this->managed());
        $this->proven($id, 'status.sunroom.example');
        $this->visit('https://status.sunroom.example/');
        $this->assertSame('status.sunroom.example', $this->sites[1]['domain'], 'from the first visit there');
        $this->visit('https://kb.example/porch/sunroom/hit', 'POST', '{"p":"/"}', ['HTTP_ORIGIN' => 'https://kb.example']);
        $this->assertSame('status.sunroom.example', $this->hits[0]['h'], 'both addresses are one page');
        $this->container['porchActions']->update($id, ['title' => 'Is it up?']);
        $this->assertSame('Is it up?', $this->sites[1]['name']);
        $this->assertCount(1, $this->sites);
    }

    public function testWhatIsNotAPageViewIsNotCounted(): void
    {
        $this->live($this->managed());
        $hit = fn (string $body, array $server = ['HTTP_ORIGIN' => 'https://kb.example']): int => $this->visit('https://kb.example/porch/sunroom/hit', 'POST', $body, $server)['status'];
        foreach (['', '[]', '{"p":7}', '{"p":"/r/7Kq2mXv9"}', '{"p":"//evil"}', '{"p":"/a?b=c"}', '{"p":"/' . str_repeat('a', 300) . '"}', str_repeat('a', 3000)] as $body) {
            $this->assertSame(204, $hit($body), 'the page must not notice');
        }
        $this->assertSame(403, $hit('{"p":"/"}', ['HTTP_ORIGIN' => 'https://evil.example']));
        $this->assertSame([], $this->hits);
    }

    public function testAManagerCanTurnItOffAndUnpublishingPausesIt(): void
    {
        $id = $this->live($this->managed());
        $this->container['porchActions']->update($id, ['counts' => false]);
        $this->assertSame([0, 'off'], [$this->sites[1]['enabled'], $this->container['porchActions']->page($id)['page']['visits']]);
        $this->assertStringNotContainsString('data-to', $this->visit('https://kb.example/porch/sunroom')['body']);
        $this->container['porchActions']->update($id, ['counts' => true]);
        $this->assertSame(1, $this->sites[1]['enabled']);
        $this->container['porchActions']->unpublish($id);
        $this->assertSame(0, $this->sites[1]['enabled']);
        $this->container['porchActions']->publish($id);
        $this->container['porchActions']->remove($id);
        $this->assertSame([0, 1], [$this->sites[1]['enabled'], count($this->sites)], 'the history stays in Footfall');
    }

    public function testWithoutFootfallOrRoomThePageStillWorks(): void
    {
        $this->full = true;
        $id = $this->live($this->managed());
        $this->assertSame(['full', 200], [$this->container['porchActions']->page($id)['page']['visits'], $this->visit('https://kb.example/porch/sunroom')['status']]);
        unset($this->container['footfallSites'], $this->container['footfallIngest']);
        $this->assertSame('none', $this->container['porchActions']->page($id)['page']['visits']);
        $this->assertSame(204, $this->visit('https://kb.example/porch/sunroom/hit', 'POST', '{"p":"/"}', ['HTTP_ORIGIN' => 'https://kb.example'])['status']);
    }

    public function testThePrivacyPageSaysWhatIsTrue(): void
    {
        $id = $this->live($this->managed());
        $on = $this->visit('https://kb.example/porch/sunroom/privacy')['body'];
        $this->assertStringContainsString('counts visits', $on);
        $this->container['porchActions']->update($id, ['counts' => false]);
        $off = $this->visit('https://kb.example/porch/sunroom/privacy')['body'];
        $this->assertStringContainsString('does not count visits', $off);
        $this->assertStringContainsString('no cookies', $off);
    }

    private function siteOf(int $page): int
    {
        return (int) $this->container['porchPages']->find($page)['site_id'];
    }
}
