<?php

namespace Kanboard\Plugin\Porch\Net;

use DirectoryIterator;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Template;
use Kanboard\Plugin\Porch\Model\Domains;
use Pimple\Container;
use Throwable;

/**
 * Where visitors come in: every request for a visitor's domain, and those for /porch on Kanboard's own address. They are
 * answered and ended while Porch is being loaded, before a session opens, so no router and no jsonrpc.php gets to see
 * them, whichever plugin comes first.
 */
final class Entrance
{
    private const SERVER = ['DOCUMENT_ROOT', 'GATEWAY_INTERFACE', 'HOME', 'HTTPS', 'PATH', 'REQUEST_SCHEME', 'REQUEST_TIME', 'REQUEST_TIME_FLOAT', 'SCRIPT_FILENAME', 'SCRIPT_NAME', 'SERVER_ADDR', 'SERVER_PORT', 'SERVER_PROTOCOL', 'SERVER_SOFTWARE', 'USER'];
    /** Set while a request is a visitor's, or may be. */
    private static ?Container $visited = null;

    /**
     * Ends the request if it is a visitor's. The plugins that are still missing are loaded here, because the page may be
     * theirs. An error never leads on to Kanboard.
     */
    public static function receive(Container $container): void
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
        $index = basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'index.php';
        try {
            if (!($index && Door::isPublic($_SERVER)) && $container['porchDomains']->holder($host) === null) {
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
            if ($index) {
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
                [$server, $query] = [$_SERVER, $_GET];
                self::loadOthers($container);
                $domains->learn(); // what was written down may be from before an administrator changed something
                if ($domains->owner($host) === null) {
                    self::send($container['porchDoor']->answer($server, $query, static fn (int $most): string => (string) file_get_contents('php://input', length: $most + 1)) ?? Door::nothing());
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
        self::guard($container);
        $loader = $container['pluginLoader'];
        foreach (new DirectoryIterator(PLUGINS_DIR) as $folder) {
            $name = $folder->getFilename();
            if ($folder->isDir() && !str_starts_with($name, '.') && $name !== 'Porch' && !isset($loader->getPlugins()[$name]) && !isset($loader->getIncompatiblePlugins()[$name])) {
                $loader->initializePlugin($name);
                self::guard($container);
            }
        }
        Outlet::clear() || self::send(Door::broken());
        self::guard($container);
        set_error_handler(Outlet::note(...));
        $before = $container['template'];
        if ($before::class === Template::class) {
            unset($container['template']);
            $container['template'] = new Pen($before, $container['helper']);
        }
    }

    /** Nobody else's code runs for a visitor unless a fatal error in it would end in a refusal. */
    private static function guard(Container $container): void
    {
        $locked = Outlet::hold();
        if ($locked !== []) {
            $container['logger']->error('Porch: public pages can\'t be shown, because this server does not let Porch set ' . implode(', ', $locked) . '. The README says what to change.');
            self::send(Door::broken());
        }
    }

    /** Makes this look like a visit to Kanboard's start page. Of what PHP said, only what is about the server stays. */
    private static function pretend(string $home): void
    {
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $kept = array_flip(self::SERVER);
        $_ENV = array_intersect_key($_ENV, $kept);
        $_SERVER = ['HTTP_HOST' => $home, 'SERVER_NAME' => $home, 'REMOTE_ADDR' => '0.0.0.0', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => rtrim(dirname($script), '/') . '/', 'QUERY_STRING' => '', 'PHP_SELF' => $script] + array_intersect_key($_SERVER, $kept);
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
}
