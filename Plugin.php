<?php

namespace Kanboard\Plugin\Porch;

use Closure;
use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\Porch\Api\Procedures;
use Kanboard\Plugin\Porch\Api\Tools;
use Kanboard\Plugin\Porch\Helper\PorchHelper;
use Kanboard\Plugin\Porch\Model\Domains;
use Kanboard\Plugin\Porch\Net\Dns;
use Kanboard\Plugin\Porch\Net\Door;
use Kanboard\Plugin\Porch\Net\Entrance;
use Kanboard\Plugin\Porch\Net\Probe;
use Pimple\Container;

class Plugin extends Base
{
    public function initialize(): void
    {
        foreach (['Settings', 'Kinds', 'Pages', 'Domains', 'Access', 'Actions', 'Visits'] as $name) {
            $class = __NAMESPACE__ . '\\Model\\' . $name;
            $this->container['porch' . $name] = static fn (Container $c): object => new $class($c);
        }
        $this->container['porchDoor'] = static fn (Container $c): Door => new Door($c);
        $this->container['porchClock'] = static fn (): Closure => time(...);
        $this->container['porchDns'] = static fn (): Closure => Dns::look(...);
        $this->container['porchProbe'] = static fn (): Closure => Probe::ask(...);
        $this->container['porchAgents'] = static fn (Container $c): Closure => static fn (int $user): bool =>
            isset($c['pluginLoader'], $c['pluginLoader']->getPlugins()['Agents']) && (new AgentTable($c))->isAgent($user);

        $this->guard();
        $router = $this->router;
        unset($this->container['router']); // another plugin may have used it already, and its own steps are kept
        $this->container['router'] = new Entrance($this->container, $router);
        // A plugin loaded after this one can put its own router in our place. Then this is the last moment to answer.
        $this->dispatcher->addListener('app.bootstrap', fn () => Entrance::receive($this->container), 1000);

        if (isset($this->container['api'])) {
            (new Procedures($this->container))->register($this->api->getProcedureHandler());
        }

        $this->projectAccessMap->add('PorchController', '*', Role::PROJECT_VIEWER);
        $this->projectAccessMap->add('PorchManageController', '*', Role::PROJECT_MANAGER);
        $this->applicationAccessMap->add('PorchAdminController', '*', Role::APP_ADMIN);
        $this->helper->register('porch', PorchHelper::class);
        $this->template->hook->attach('template:project:dropdown', 'Porch:partial/dropdown');
        $this->template->hook->attach('template:config:sidebar', 'Porch:admin/sidebar');
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array => $plugin === 'Porch' ? ['settings'] : []);
        $this->hook->on('foreman:jobs', fn (): array => [[
            'id' => 'porch.domains',
            'plugin' => 'Porch',
            'title' => t('Look whether new domains are ready'),
            'interval' => 600,
            'budget' => 10,
            'run' => fn (int $deadline, string $trigger): array => $this->container['porchDomains']->round($deadline),
        ]]);
        $this->dispatcher->addListener('app.bootstrap', $this->loadAssets(...), -10); // after Harbor's kit
    }

    /** jsonrpc.php never asks the router, so a visitor's domain is closed to it here. */
    private function guard(): void
    {
        if (PHP_SAPI !== 'cli' && basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'index.php'
            && $this->container['porchDomains']->holder(Domains::plain((string) ($_SERVER['HTTP_HOST'] ?? ''))) !== null) {
            Entrance::send(['status' => 404, 'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'], 'body' => 'There is no page here.']);
        }
    }

    private function loadAssets(): void
    {
        if (strcasecmp((string) $this->router->getPlugin(), 'Porch') === 0) {
            $this->hook->on('template:layout:css', ['template' => 'plugins/Porch/Assets/css/porch.css']);
        }
    }

    /** Local handlers named by mcp-tools.json. */
    public function getMcpHandlers(): array
    {
        return (new Tools($this->container))->handlers();
    }

    /** A tool that would only be refused is not offered. */
    public function isMcpToolEnabled(string $tool): bool
    {
        return !in_array($tool, ['porch_publish', 'porch_domains'], true) || $this->porchSettings->agents() === 'all';
    }

    public function getPluginName(): string
    {
        return 'Porch';
    }

    public function getPluginDescription(): string
    {
        return t('Public pages for your projects, on your own domain. Other plugins decide what is on them.');
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginVersion(): string
    {
        return '0.1.0';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-porch';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
