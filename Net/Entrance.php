<?php

namespace Kanboard\Plugin\Porch\Net;

use DirectoryIterator;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Router;
use Kanboard\Plugin\Porch\Model\Domains;
use Pimple\Container;
use Throwable;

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

    /**
     * Ends every request for a visitor's domain while Porch is being loaded, so no other router and no jsonrpc.php gets
     * to see it, whichever plugin comes first. The plugins that are still missing are loaded here, because the page may
     * be theirs. An error never leads on to Kanboard.
     */
    public static function alone(Container $container): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $host = Domains::plain((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if (($_SERVER['HTTP_HOST'] ?? '') !== '' && !Domains::isHost($host)) {
            self::send(Door::unclear()); // it could be a visitor's domain in a spelling we do not know
        }
        try {
            if ($container['porchDomains']->holder($host) === null) {
                return;
            }
        } catch (Throwable $e) {
            if ($container['porchSettings']->home() === '') {
                throw $e;
            }
            self::send(Door::broken()); // it is not Kanboard's own address, and nobody can say whose it is
        }
        try {
            if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'index.php') {
                $domains = $container['porchDomains'];
                $owner = $domains->owner($host);
                if ($owner !== null && !isset($container['pluginLoader']->getPlugins()[$owner])) {
                    $container['pluginLoader']->initializePlugin($owner); // an administrator gave it this host, and it answers while it loads
                }
                self::loadOthers($container);
                $domains->learn(); // what was written down may be from before an administrator changed something
                if ($domains->owner($host) === null) {
                    self::receive($container);
                } elseif ($owner === null) {
                    self::send(Door::broken()); // its plugin did not see this request, but it gets the next one
                }
            }
        } catch (Throwable $e) {
            $container['logger']->error('Porch: a visitor could not be answered (' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            self::send(Door::broken());
        }
        self::send(Door::nothing());
    }

    /**
     * What Kanboard's loader would do next. A plugin may answer while it loads, so until all are there none of them hears
     * of the visitor: they see somebody open Kanboard's start page. If one ends the request all the same, whatever it said
     * is thrown away.
     */
    private static function loadOthers(Container $container): void
    {
        $loading = true;
        $before = 0;
        $visitor = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES, $_REQUEST];
        header_register_callback(static function () use (&$loading): void {
            $loading && self::head(Door::broken()); // flush() sends headers at once, whatever is buffered
        });
        ob_start(static function (string $said) use (&$loading, &$before): string {
            if (!$loading) {
                return substr($said, $before);
            }
            headers_sent() || self::head(Door::broken());

            return Door::broken()['body'];
        }, 0, 0); // nobody can empty or remove this one
        $level = ob_get_level();
        try {
            self::pretend($container['porchSettings']->home());
            self::askAgain($container);
            $loader = $container['pluginLoader'];
            foreach (new DirectoryIterator(PLUGINS_DIR) as $folder) {
                $name = $folder->getFilename();
                if ($folder->isDir() && !str_starts_with($name, '.') && $name !== 'Porch' && !isset($loader->getPlugins()[$name]) && !isset($loader->getIncompatiblePlugins()[$name])) {
                    $loader->initializePlugin($name);
                }
            }
        } finally {
            [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES, $_REQUEST] = $visitor;
            self::askAgain($container);
            while (ob_get_level() > $level && @ob_end_clean()) {
            }
            $before = (int) ob_get_length();
            if (headers_sent()) {
                exit; // they say that the page can't be shown, and so does the text that is still held back
            }
            header_register_callback(static fn () => null); // PHP keeps only the last one, which may be another plugin's
            $loading = false;
        }
    }

    /** Makes this look like a visit to Kanboard's start page. */
    private static function pretend(string $home): void
    {
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $_SERVER = array_filter($_SERVER, static fn (string $name): bool => preg_match('/\A(HTTP|CONTENT|REDIRECT|PHP_AUTH|AUTH|REMOTE_USER|REMOTE_IDENT|PATH|ORIG|argv|argc|UNENCODED|DOCUMENT_URI)(_|\z)/', $name) !== 1 || $name === 'PATH', ARRAY_FILTER_USE_KEY);
        $_SERVER = ['HTTP_HOST' => $home, 'SERVER_NAME' => $home, 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => rtrim(dirname($script), '/') . '/', 'QUERY_STRING' => '', 'PHP_SELF' => $script] + $_SERVER;
        $_GET = $_POST = $_COOKIE = $_FILES = $_REQUEST = [];
    }

    /** Kanboard's own picture of the request is made anew from what PHP says now. */
    private static function askAgain(Container $container): void
    {
        unset($container['request']);
        $container['request'] = static fn (Container $c): Request => new Request($c);
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $answer */
    public static function send(array $answer): never
    {
        self::head($answer);
        echo $answer['body'];
        exit;
    }

    private static function head(array $answer): void
    {
        header_remove();
        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    public function getPlugin() { return $this->delegate->getPlugin(); }
    public function getController() { return $this->delegate->getController(); }
    public function getAction() { return $this->delegate->getAction(); }
    public function getPath() { return $this->delegate->getPath(); }
    public function sanitize($value, $default = '') { return $this->delegate->sanitize($value, $default); }
}
