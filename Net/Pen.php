<?php

namespace Kanboard\Plugin\Porch\Net;

use Kanboard\Core\Helper;
use Kanboard\Core\Template;

/** Kanboard's templates for a visitor's page. When PHP shows a fatal error inside one, its words go on to the outlet. */
final class Pen extends Template
{
    public function __construct(private readonly Template $before, Helper $helper)
    {
        parent::__construct($helper);
    }

    public function render($__template_name, array $__template_args = [])
    {
        $__said = '';
        $__level = ob_get_level();
        ob_start(static function (string $more) use (&$__said): string {
            if (Outlet::dying()) {
                return $more;
            }
            $__said .= $more;

            return '';
        }, 1);
        try {
            (function (string $__file, array $__args): void {
                extract($__args);
                include $__file;
            })($this->getTemplateFile($__template_name), $__template_args);
        } finally {
            while (ob_get_level() > $__level && ob_end_clean()) {
            }
        }

        return $__said;
    }

    public function setTemplateOverride($original_template, $new_template)
    {
        $this->before->setTemplateOverride($original_template, $new_template);
    }

    public function getTemplateFile($template)
    {
        return $this->before->getTemplateFile($template);
    }
}
