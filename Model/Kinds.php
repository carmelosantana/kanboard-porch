<?php

namespace Kanboard\Plugin\Porch\Model;

use Kanboard\Core\Base;
use RuntimeException;

/** What a page can be. Plugins register theirs on the hook `porch:kinds`; the README describes the entry. */
final class Kinds extends Base
{
    /** @return array<string, array> */
    public function all(): array
    {
        $kinds = [];
        $loaded = isset($this->container['pluginLoader']) ? $this->pluginLoader->getPlugins() : null;
        foreach ($this->hook->getListeners('porch:kinds') as $listener) {
            foreach (is_callable($listener) ? $listener() : [] as $kind) {
                if ($loaded !== null && !isset($loaded[$kind['plugin']])) {
                    continue; // it registered this and then failed, so nobody knows what works
                }
                $kinds[$kind['kind']] = $kind;
            }
        }

        return $kinds;
    }

    /** Whether the plugin behind this page is there and loaded. */
    public function isThere(array $page): bool
    {
        return isset($this->all()[$page['kind']]);
    }

    /** What the page shows at this path, or null for "there is nothing here". */
    public function answer(array $page, array $request): ?array
    {
        $kind = $this->all()[$page['kind']] ?? null;

        return $kind === null ? throw new RuntimeException('The plugin behind this page is not there.') : $kind['answer']($page, $request);
    }

    /** What visitors may add to this path, out of everything they sent. @return array<string, string> */
    public function query(array $page, string $path, array $sent): array
    {
        return array_filter(array_intersect_key($sent, array_flip($this->all()[$page['kind']]['query'][$path] ?? [])), is_string(...));
    }

    /** @return ?string why this page can't be shown yet */
    public function refusal(array $page): ?string
    {
        $kind = $this->all()[$page['kind']] ?? null;

        return $kind === null ? e('The plugin behind this page is not installed.') : (isset($kind['ready']) ? $kind['ready']($page) : null);
    }

    /** @param string $what created, published, unpublished, moved or removed */
    public function tell(array $page, string $what): void
    {
        $kind = $this->all()[$page['kind']] ?? null;
        if (isset($kind['changed'])) {
            $kind['changed']($page, $what);
        }
    }
}
