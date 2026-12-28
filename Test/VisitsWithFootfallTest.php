<?php

namespace Kanboard\Plugin\Porch\Test;

use Kanboard\Core\Plugin\SchemaHandler;

require_once __DIR__ . '/PorchTestCase.php';

/** The same promise with the real Footfall, where it lies beside Porch. */
final class VisitsWithFootfallTest extends PorchTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $dir = array_find([PLUGINS_DIR . '/Footfall', __DIR__ . '/../../Footfall'], static fn (string $dir): bool => is_dir($dir));
        if ($dir === null) {
            $this->markTestSkipped('Footfall is not here.');
        }
        spl_autoload_register(static function (string $class) use ($dir): void {
            $file = $dir . '/' . str_replace('\\', '/', substr($class, strlen('Kanboard\\Plugin\\Footfall\\'))) . '.php';
            if (str_starts_with($class, 'Kanboard\\Plugin\\Footfall\\') && is_file($file)) {
                require_once $file;
            }
        });
        require_once $dir . '/Plugin.php';
        (new \Kanboard\Plugin\Footfall\Plugin($this->container))->initialize();
        require_once $dir . '/Schema/' . ucfirst(DB_DRIVER) . '.php';
        $db = $this->container['db']->getConnection();
        for ($i = 1; $i <= constant('Kanboard\\Plugin\\Footfall\\Schema\\VERSION'); ++$i) {
            ('Kanboard\\Plugin\\Footfall\\Schema\\version_' . $i)($db);
        }
        $this->answers['/'] = ['page' => ['title' => 'Up', 'body' => 'Up', 'count' => '/'], 'cache' => 15];
    }

    private function hit(string $url, string $path): int
    {
        $origin = substr($url, 0, strpos($url, '/', 8));

        return $this->visit($url, 'POST', json_encode(['p' => $path, 'r' => 'sunroom.example', 'l' => 'en-GB', 'w' => 390]), ['HTTP_ORIGIN' => $origin, 'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'])['status'];
    }

    public function testVisitsOfBothAddressesAreCountedOnOneSite(): void
    {
        $project = $this->managed();
        $id = $this->live($project);
        $sites = $this->container['footfallSites']->forProject($project);
        $this->assertSame([['Sunroom status', 'kb.example']], array_map(static fn (array $s): array => [$s['name'], $s['domain']], $sites));
        $this->assertSame('on', $this->container['porchVisits']->state($this->container['porchPages']->find($id)));

        $this->assertSame([204, 204], [$this->hit('https://kb.example/porch/sunroom/hit', '/'), $this->hit('https://kb.example/porch/sunroom/hit', '/history')]);
        $this->working($id, 'status.sunroom.example');
        $this->visit('https://status.sunroom.example/');
        $this->assertSame(['status.sunroom.example'], array_column($this->container['footfallSites']->forProject($project), 'domain'));
        $this->assertSame([204, 204], [$this->hit('https://status.sunroom.example/hit', '/'), $this->hit('https://status.sunroom.example/hit', '/r/abcdefghijklmnopqrstuv')]);

        $views = $this->container['db']->table('footfall_events')->eq('site_id', $sites[0]['id'])->findAllByColumn('path');
        sort($views);
        $this->assertSame(['/', '/', '/history'], $views, 'and never a private link');
        $this->container['porchActions']->unpublish($id);
        $this->assertSame(0, (int) $this->container['footfallSites']->find($project, (int) $sites[0]['id'])['enabled']);
    }
}
