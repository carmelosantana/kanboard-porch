<?php

namespace Kanboard\Plugin\Porch\Test;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Porch\Plugin;
use KanboardTests\units\Base;

require_once 'tests/units/Base.php';

/** A Kanboard at https://kb.example with Porch, one kind of page, a clock that stands still and DNS that says what the test says. */
abstract class PorchTestCase extends Base
{
    protected const NOW = 1_800_000_000;

    protected int $now = self::NOW;
    /** name => TXT values, or false for a name server that did not answer */
    protected array $dns = [];
    /** name => addresses. Everything points here unless a test says otherwise. */
    protected array $hosts = [];
    /** Addresses such as https://status.example that lead here from outside. */
    protected array $reach = [];
    /** What Porch tried to reach: [url, addresses]. */
    protected array $probed = [];
    /** What the kind was asked: [slug, path, base]. */
    protected array $asked = [];
    /** What the kind answers by path. */
    protected array $answers = [];
    /** Pages the kind was told about: [what, slug]. */
    protected array $told = [];
    protected ?string $notReady = null;

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        $this->container['porchClock'] = $this->container->protect(fn (): int => $this->now);
        $this->container['porchDns'] = $this->container->protect(fn (string $name, string $type): array|false => $type === 'TXT' ? $this->dns[$name] ?? [] : $this->hosts[$name] ?? ['198.51.100.7']);
        $this->container['porchProbe'] = $this->container->protect(function (string $url, array $addresses): ?string {
            $this->probed[] = [$url, $addresses];

            return in_array(substr($url, 0, (int) strpos($url, '/', 8)), $this->reach, true) ? $this->visit($url)['body'] : null;
        });
        (new SchemaHandler($this->container))->loadSchema('Porch');
        $this->container['configModel']->save(['application_url' => 'https://kb.example/']);
        $this->answers = ['/' => ['type' => 'text/plain', 'body' => 'All good.', 'cache' => 15]];
        $this->container['hook']->on('porch:kinds', fn (): array => [[
            'kind' => 'uptime', 'plugin' => 'Lookout', 'title' => 'Uptime', 'about' => 'What works.',
            'answer' => function (array $page, array $request): ?array {
                $this->asked[] = [$page['slug'], $request['path'], $request['base']];
                $answer = $this->answers[$request['path']] ?? null;

                return $answer instanceof \Closure ? $answer($page, $request) : $answer;
            },
            'query' => ['/' => ['about']],
            'ready' => fn (array $page): ?string => $this->notReady,
            'changed' => function (array $page, string $what): void {
                $this->told[] = [$what, $page['slug']];
            },
        ]]);
    }

    protected function project(string $name = 'Sunroom'): int
    {
        return $this->container['projectModel']->create(['name' => $name]);
    }

    protected function login(string $name, string $role = Role::APP_USER): int
    {
        $id = $this->container['userModel']->create(['username' => $name, 'email' => $name . '@example.com', 'role' => $role]);
        $this->actAs($id);

        return $id;
    }

    protected function actAs(int $id): void
    {
        $this->container['memoryCache']->flush(); // core remembers a role by project, not by user
        $this->container['userSession']->initialize($this->container['userModel']->getById($id));
    }

    /** A project with its manager signed in. */
    protected function managed(string $user = 'ana'): int
    {
        $project = $this->project();
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($project, $this->login($user), Role::PROJECT_MANAGER));

        return $project;
    }

    /** @return int a page anyone can open */
    protected function live(int $project, string $slug = 'sunroom', array $changes = []): int
    {
        $id = $this->container['porchActions']->create($project, 'uptime', 'Sunroom status', $slug)['page']['id'];
        $this->container['porchActions']->publish($id);
        if ($changes !== []) {
            $this->container['porchActions']->update($id, $changes);
        }

        return $id;
    }

    /** A domain that proved itself. */
    protected function proven(int $page, string $host): int
    {
        $domain = $this->container['porchActions']->addDomain($page, $host)['domain'];
        $this->dns['_porch.' . $host] = [$domain['proof']['value']];
        $this->container['porchActions']->checkDomain($domain['id']);

        return $domain['id'];
    }

    /** A domain that proved itself and that the outside reaches with a good certificate. */
    protected function working(int $page, string $host): int
    {
        $this->reach[] = 'https://' . $host;

        return $this->proven($page, $host);
    }

    /** What a visitor gets, or null where Kanboard goes on by itself. */
    protected function visit(string $url, string $method = 'GET', string $body = '', array $server = []): ?array
    {
        $parts = parse_url($url);
        $query = [];
        parse_str($parts['query'] ?? '', $query);

        return $this->container['porchDoor']->answer($server + [
            'REQUEST_METHOD' => $method, 'HTTP_HOST' => $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''), 'SCRIPT_NAME' => '/index.php',
            'REQUEST_URI' => ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''), 'HTTPS' => $parts['scheme'] === 'https' ? 'on' : '', 'REMOTE_ADDR' => '203.0.113.9',
        ], $query, static fn (int $most): string => substr($body, 0, $most + 1));
    }
}
