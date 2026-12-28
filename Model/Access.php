<?php

namespace Kanboard\Plugin\Porch\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** Who may do what. The page, the API and the MCP tools all ask here. */
final class Access extends Base
{
    public const PAGE = 'page';
    public const API = 'api';
    public const MCP = 'mcp';

    private string $via = self::PAGE;

    /** Says where the calls come from, for the rest of this request. */
    public function via(string $via): void
    {
        $this->via = $via;
    }

    /** The application token has no user, whatever session is around. */
    public function userId(): int
    {
        return isset($this->container['api']) && $this->api->getUsername() === 'jsonrpc' ? 0 : (int) $this->userSession->getId();
    }

    public function isAgent(): bool
    {
        return $this->via === self::MCP || ($this->porchAgents)($this->userId());
    }

    /**
     * @param string $action read, draft (nobody outside sees it) or show (somebody might)
     */
    public function may(string $action, mixed $project): bool
    {
        $id = self::positive($project);

        // Core lets administrators into projects that do not exist, so that comes first.
        return $id !== 0 && $this->userId() !== 0 && $this->projectModel->exists($id)
            && $this->projectPermissionModel->isUserAllowed($id, $this->userId())
            && $this->helper->user->hasProjectAccess($action === 'read' ? 'PorchController' : 'PorchManageController', 'index', $id)
            && ($action !== 'show' || !$this->isAgent() || $this->porchSettings->agents() === 'all');
    }

    /** @return int the project's id */
    public function need(string $action, mixed $project): int
    {
        if (!$this->may($action, $project)) {
            throw new AccessDeniedException();
        }

        return self::positive($project);
    }

    public function page(string $action, mixed $id): array
    {
        $id = self::positive($id);
        $page = $id === 0 ? null : $this->porchPages->find($id);
        // What is already published can be seen, so changing it is showing something.
        $this->need($action === 'draft' && ($page['published_at'] ?? null) !== null ? 'show' : $action, $page['project_id'] ?? 0);

        return $page;
    }

    /** @return array{array, array} the domain and its page */
    public function domain(string $action, mixed $id): array
    {
        $id = self::positive($id);
        $domain = $id === 0 ? null : $this->porchDomains->find($id);

        return [$domain ?? [], $this->page($action, $domain['page_id'] ?? 0)];
    }

    private static function positive(mixed $id): int
    {
        if (is_string($id) && ctype_digit($id)) {
            $id = filter_var(ltrim($id, '0'), FILTER_VALIDATE_INT);
        }

        return is_int($id) && $id > 0 && $id <= 2147483647 ? $id : 0; // Postgres keys are 32-bit
    }
}
