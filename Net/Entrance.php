<?php

namespace Kanboard\Plugin\Porch\Net;

use Kanboard\Core\Http\Router;
use Pimple\Container;

/**
 * Stands in front of Kanboard's router, whose dispatch() is the first thing index.php does once all plugins are loaded
 * and before a session opens. A visitor of a public page is answered there and the request ends.
 */
final class Entrance extends Router
{
    private static bool $asked = false;

    public function __construct(Container $container, private readonly Router $delegate)
    {
        parent::__construct($container);
    }

    public function dispatch(): void
    {
        self::receive($this->container);
        $this->delegate->dispatch();
    }

    /** Ends the request if it is for a public page. A second call in one request does nothing. */
    public static function receive(Container $container): void
    {
        if (self::$asked || PHP_SAPI === 'cli') {
            return;
        }
        self::$asked = true;
        ini_set('display_errors', '0');
        $answer = $container['porchDoor']->answer($_SERVER, $_GET, static fn (int $most): string => (string) file_get_contents('php://input', length: $most + 1));
        if ($answer !== null) {
            self::send($answer);
        }
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $answer */
    public static function send(array $answer): never
    {
        header_remove();
        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $answer['body'];
        exit;
    }

    public function getPlugin() { return $this->delegate->getPlugin(); }
    public function getController() { return $this->delegate->getController(); }
    public function getAction() { return $this->delegate->getAction(); }
    public function getPath() { return $this->delegate->getPath(); }
    public function sanitize($value, $default = '') { return $this->delegate->sanitize($value, $default); }
}
