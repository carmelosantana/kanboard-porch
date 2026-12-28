<?php

namespace Kanboard\Plugin\Porch\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Http\Request;
use Throwable;

/**
 * Counts visits with Footfall where it is installed. Each page gets a site of its own there, made when it is published
 * and following it to its domain. The site's id stays on the server, and nothing here may ever break the page.
 */
final class Visits extends Base
{
    /** @return string on, off (a manager's choice), none (no Footfall) or full (Footfall took no more sites) */
    public function state(array $page): string
    {
        return match (true) {
            !isset($this->container['footfallSites'], $this->container['footfallIngest']) => 'none',
            (int) $page['counts'] === 0 => 'off',
            $page['published_at'] !== null && $this->site($page) === null => 'full',
            default => 'on',
        };
    }

    /** Makes the page's site, or brings its name and domain up to date. */
    public function follow(array $page): void
    {
        if (!isset($this->container['footfallSites'])) {
            return;
        }
        if ((int) $page['counts'] === 0) {
            $this->stop($page);

            return;
        }
        $project = (int) $page['project_id'];
        $host = (string) parse_url($this->porchPages->address($page), PHP_URL_HOST);
        $site = $this->site($page);
        try {
            if ($site === null) {
                $id = $this->footfallSites->create($project, $page['title'], $host, ($this->porchClock)());
                $this->db->table(Pages::TABLE)->eq('id', $page['id'])->update(['site_id' => $id > 0 ? $id : null]);

                return;
            }
            if ($site['domain'] !== $host || $site['name'] !== $page['title']) {
                $this->footfallSites->update($project, (int) $site['id'], $page['title'], $host);
            }
            if ((int) $site['enabled'] === 0) {
                $this->footfallSites->setEnabled($project, (int) $site['id'], true);
            }
        } catch (Throwable $e) {
            $this->logger->error('Porch: Footfall did not take the page (' . get_class($e) . ')');
        }
    }

    /** Pauses the count. What was counted stays in Footfall. */
    public function stop(array $page): void
    {
        $site = $this->site($page);
        if ($site !== null && (int) $site['enabled'] === 1) {
            $this->footfallSites->setEnabled((int) $page['project_id'], (int) $site['id'], false);
        }
    }

    /** One page view, as the page's own script tells it. Anything odd is let go without a word. */
    public function hit(array $page, string $body, array $server): void
    {
        $sent = strlen($body) > 1500 ? null : json_decode($body, true, 4);
        $path = is_array($sent) ? $sent['p'] ?? null : null;
        if (!is_string($path) || preg_match('~\A/(?!r/)(?:[a-z0-9][a-z0-9/_-]{0,80})?\z~', $path) !== 1 || $this->state($page) !== 'on') {
            return;
        }
        $site = $this->site($page);
        $hit = ['s' => $site['public_id'] ?? '', 'h' => $site['domain'] ?? '', 'p' => $path];
        foreach (['r' => 200, 'l' => 20] as $name => $most) {
            if (is_string($sent[$name] ?? null)) {
                $hit[$name] = substr($sent[$name], 0, $most);
            }
        }
        if (is_int($sent['w'] ?? null)) {
            $hit['w'] = $sent['w'];
        }
        try {
            // Both addresses of a page are one site, and the door has already seen that the page itself sent this.
            unset($server['HTTP_ORIGIN']);
            $this->footfallIngest->record((string) json_encode($hit, JSON_UNESCAPED_SLASHES), $server, $this->ip($server), ($this->porchClock)());
        } catch (Throwable $e) {
            $this->logger->error('Porch: a visit was not counted (' . get_class($e) . ')');
        }
    }

    /** The visitor's address, through the proxies this Kanboard trusts. */
    public function ip(array $server): string
    {
        return (new Request($this->container, $server, [], [], [], []))->getIpAddress();
    }

    /** Footfall sites that are ours, so others can leave them alone. @return list<int> */
    public function sites(): array
    {
        return array_map(intval(...), $this->db->table(Pages::TABLE)->notNull('site_id')->findAllByColumn('site_id'));
    }

    private function site(array $page): ?array
    {
        return ($page['site_id'] ?? null) === null || !isset($this->container['footfallSites']) ? null : ($this->footfallSites->find((int) $page['project_id'], (int) $page['site_id']) ?: null);
    }
}
