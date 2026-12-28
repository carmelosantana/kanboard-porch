<?php

namespace Kanboard\Plugin\Porch\Api;

use Closure;
use Kanboard\Core\Base;
use Kanboard\Plugin\Porch\Model\Access;

/** The handlers behind mcp-tools.json. Whoever signed in, an MCP call counts as an agent's. */
final class Tools extends Base
{
    /** @return array<string, Closure> */
    public function handlers(): array
    {
        $do = fn (string $action, Closure $args): Closure => function (array $a) use ($action, $args): array {
            $this->porchAccess->via(Access::MCP);

            return $this->porchActions->$action(...$args($a));
        };
        $page = static fn (array $a): array => [$a['page_id']];

        return [
            'listPages' => $do('pages', static fn (array $a): array => [$a['project_id']]),
            'getPage' => $do('page', $page),
            'createPage' => $do('create', static fn (array $a): array => [$a['project_id'], $a['kind'], $a['title'], $a['slug'] ?? null]),
            'updatePage' => $do('update', static fn (array $a): array => [$a['page_id'], array_diff_key($a, ['page_id' => 1])]),
            'publishPage' => $do('publish', $page),
            'unpublishPage' => $do('unpublish', $page),
            'addDomain' => $do('addDomain', static fn (array $a): array => [$a['page_id'], $a['host']]),
            'checkDomain' => $do('checkDomain', static fn (array $a): array => [$a['domain_id']]),
            'removeDomain' => $do('removeDomain', static fn (array $a): array => [$a['domain_id'], $a['page_id']]),
            'removePage' => $do('remove', $page),
        ];
    }
}
