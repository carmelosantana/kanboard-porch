<?php

namespace Kanboard\Plugin\Porch\Api;

use Closure;
use JsonRPC\ProcedureHandler;
use Kanboard\Core\Base;
use Kanboard\Plugin\Porch\Model\Access;

/** The JSON-RPC procedures. Each one only names its arguments; Actions checks who is asking and what for. */
final class Procedures extends Base
{
    public function register(ProcedureHandler $handler): void
    {
        foreach ($this->all() as $name => $procedure) {
            $handler->withCallback($name, $procedure);
        }
    }

    /** @return array<string, Closure> */
    public function all(): array
    {
        $do = function (string $action, mixed ...$args): array {
            $this->porchAccess->via(Access::API);

            return $this->porchActions->$action(...$args);
        };

        return [
            'getPorchPages' => static fn ($project_id = null) => $do('pages', $project_id),
            'getPorchPage' => static fn ($page_id = null) => $do('page', $page_id),
            'createPorchPage' => static fn ($project_id = null, $kind = null, $title = null, $slug = null) => $do('create', $project_id, $kind, $title, $slug),
            'updatePorchPage' => static fn ($page_id = null, $title = null, $intro = null, $slug = null, $home = null, $accent = null, $indexed = null, $counts = null) =>
                $do('update', $page_id, compact('title', 'intro', 'slug', 'home', 'accent', 'indexed', 'counts')),
            'publishPorchPage' => static fn ($page_id = null) => $do('publish', $page_id),
            'unpublishPorchPage' => static fn ($page_id = null) => $do('unpublish', $page_id),
            'removePorchPage' => static fn ($page_id = null) => $do('remove', $page_id),
            'addPorchDomain' => static fn ($page_id = null, $host = null) => $do('addDomain', $page_id, $host),
            'checkPorchDomain' => static fn ($domain_id = null) => $do('checkDomain', $domain_id),
            'removePorchDomain' => static fn ($domain_id = null) => $do('removeDomain', $domain_id),
        ];
    }
}
