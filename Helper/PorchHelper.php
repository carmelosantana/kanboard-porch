<?php

namespace Kanboard\Plugin\Porch\Helper;

use Kanboard\Core\Base;

/** The small pieces the templates share. */
final class PorchHelper extends Base
{
    public function e(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** It can be sent more than once, because one page has several forms. */
    public function token(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . $this->token->getReusableCSRFToken() . '">';
    }

    public function page(int $id): ?array
    {
        return $this->porchPages->find($id);
    }

    /** @param array<string, scalar|null> $params */
    public function to(string $controller, string $action, int $project, array $params = []): string
    {
        return $this->helper->url->href($controller, $action, ['plugin' => 'Porch', 'project_id' => $project] + $params);
    }
}
