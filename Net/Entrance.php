<?php

namespace Kanboard\Plugin\Porch\Net;

use DirectoryIterator;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Router;
use Kanboard\Core\Template;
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
    /** Set while a request is for a visitor's domain, or may be. */
    private static ?Container $visited = null;

    public function __construct(Container $container, private readonly Router $delegate)
    {
        parent::__construct($container);
    }

    public function dispatch(): void
    {
        self::receive($this->container);
        $this->delegate->dispatch();
    }

    /**
     * Ends the request if it is for a public page. A second call in one request does nothing.
     *
     * @param ?array{array, array} $visitor what PHP said in $_SERVER and $_GET, when it no longer does
     */
    public static function receive(Container $container, ?array $visitor = null): void
    {
        if (self::$asked || PHP_SAPI === 'cli') {
            return;
        }
        self::$asked = true;
        $visitor === null && ini_set('display_errors', '0');
        [$server, $query] = $visitor ?? [$_SERVER, $_GET];
        $answer = $container['porchDoor']->answer($server, $query, static fn (int $most): string => (string) file_get_contents('php://input', length: $most + 1));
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
        $typed = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $host = Domains::plain($typed);
        $shown = ini_set('display_errors', '0');
        self::$visited = $container;
        if ($typed !== '' && (preg_match('/[^\x21-\x7e]/', $typed) === 1 || !Domains::isHost($host))) {
            self::send(Door::unclear()); // it could mean a visitor's domain, and browsers send the DNS form
        }
        try {
            if ($container['porchDomains']->holder($host) === null) {
                self::$visited = null;
                ini_set('display_errors', (string) $shown);

                return;
            }
        } catch (Throwable $e) {
            if ($container['porchSettings']->home() === '') {
                self::$visited = null;
                ini_set('display_errors', (string) $shown);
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
                $end = static function (): void {
                    self::finish(Door::broken());
                };
                // Somebody else may end the request before Porch has answered. With exit, PHP removes this object before it calls
                // anyone who asked to be called at the end. After a fatal error, it only calls them, in the order they asked.
                $last = new class ($end) {
                    public function __construct(private readonly \Closure $end) {}
                    public function __destruct() { ($this->end)(); }
                };
                register_shutdown_function($end);
                $visitor = [$_SERVER, $_GET];
                self::loadOthers($container);
                $domains->learn(); // what was written down may be from before an administrator changed something
                if ($domains->owner($host) === null) {
                    self::receive($container, $visitor);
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
     * is thrown away. PHP does not hear of the visitor again after this. Porch hands on what a page needs to know.
     */
    private static function loadOthers(Container $container): void
    {
        self::pretend($container['porchSettings']->home());
        self::askAgain($container);
        Outlet::hold();
        $loader = $container['pluginLoader'];
        foreach (new DirectoryIterator(PLUGINS_DIR) as $folder) {
            $name = $folder->getFilename();
            if ($folder->isDir() && !str_starts_with($name, '.') && $name !== 'Porch' && !isset($loader->getPlugins()[$name]) && !isset($loader->getIncompatiblePlugins()[$name])) {
                $loader->initializePlugin($name);
                Outlet::hold();
            }
        }
        Outlet::clear() || self::send(Door::broken());
        set_error_handler(Outlet::note(...));
        $before = $container['template'];
        if ($before::class === Template::class) {
            unset($container['template']);
            $container['template'] = new Pen($before, $container['helper']);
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
        self::finish($answer);
        exit;
    }

    /** The one way in which Porch answers. Those who asked to be called at the end don't hear of the visitor. */
    private static function finish(array $answer): void
    {
        if (self::$visited !== null) {
            try {
                $home = self::$visited['porchSettings']->home();
            } catch (Throwable) {
                $home = '';
            }
            self::pretend($home);
            self::askAgain(self::$visited);
        }
        Outlet::send($answer);
    }

    public function getPlugin() { return $this->delegate->getPlugin(); }
    public function getController() { return $this->delegate->getController(); }
    public function getAction() { return $this->delegate->getAction(); }
    public function getPath() { return $this->delegate->getPath(); }
    public function sanitize($value, $default = '') { return $this->delegate->sanitize($value, $default); }
}
