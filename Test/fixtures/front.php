<?php

/**
 * Kanboard's index.php and jsonrpc.php for PHP's own web server, with an empty data folder and plugins loaded in the
 * order the test wants. ORDER is a list such as Early,Porch and WORK is a folder that may be filled.
 */

[$work, $order] = [(string) getenv('WORK'), explode(',', (string) getenv('ORDER'))];
$_SERVER['SCRIPT_NAME'] = str_starts_with((string) $_SERVER['REQUEST_URI'], '/jsonrpc.php') ? '/jsonrpc.php' : '/index.php';
define('DATA_DIR', $work);
define('PLUGINS_DIR', $work . '/plugins-' . bin2hex(random_bytes(6)));
define('DB_DRIVER', 'sqlite');
define('DB_FILENAME', $work . '/front-db.sqlite');
define('LOG_DRIVER', 'file');
define('LOG_FILE', $work . '/front.log');
mkdir(PLUGINS_DIR);

require getcwd() . '/app/common.php'; // the folder is new for each request and empty, so none is loaded

$early = 'namespace Kanboard\Plugin\%1$s; class Plugin extends \Kanboard\Core\Plugin\Base {
    public function initialize() { $c = $this->container; $before = $c["router"]; unset($c["router"]);
        $this->hook->on("porch:kinds", fn (): array => [["kind" => "uptime", "plugin" => "%1$s", "title" => "Uptime", "about" => "", "answer" => fn (): ?array => null, "query" => []]]);
        $c["router"] = new class($c, $before) extends \Kanboard\Core\Http\Router {
            public function __construct($c, private $before) { parent::__construct($c); }
            public function dispatch() { if (isset($_GET["early"])) { echo "EARLY"; exit; } %2$s }
        }; }
    public function getPluginName() { return "%1$s"; }
    public function getCompatibleVersion() { return ">=1.2.0"; } }';
foreach (['Early' => '$this->before->dispatch();', 'Alone' => ''] as $name => $then) {
    if (in_array($name, $order, true)) {
        mkdir(PLUGINS_DIR . '/' . $name);
        file_put_contents(PLUGINS_DIR . "/$name/Plugin.php", '<?php ' . sprintf($early, $name, $then));
    }
}
// Eager answers while it loads. Rude does so too, reads the request behind PHP's variables and throws every buffer away. Half fails after it brought a page.
$whole = '<?php namespace Kanboard\Plugin\%1$s; class Plugin extends \Kanboard\Core\Plugin\Base {
    public function initialize() { %2$s } public function getPluginName() { return "%1$s"; } public function getCompatibleVersion() { return ">=1.2.0"; } }';
$die = '$die = static function (string $how): void { if ($how === "memory") { ini_set("memory_limit", "32M"); str_repeat("x", 1 << 28); } if ($how === "time") { set_time_limit(1); while (true); } if ($how === "compile") { eval("function twice() {} function twice() {}"); } trigger_error("fatal", E_USER_ERROR); };';
$does = [
    'Eager' => 'echo " "; $r = new \Kanboard\Core\Http\Request($this->container); if (isset($_GET["early"]) || $this->request->getStringParam("early") || $r->getStringParam("early") || str_contains($_SERVER["REQUEST_URI"], "early") || isset($_SERVER["HTTP_X_EARLY"]) || $_COOKIE || $_SERVER["HTTP_HOST"] !== "kb.example") { http_response_code(200); echo "EARLY"; exit; }',
    'Rude' => 'if (filter_input(INPUT_GET, "early") !== null) { while (@ob_end_clean()); header("X-Early: 1"); http_response_code(200); echo "EARLY"; @ob_flush(); exit; }',
    'Pushy' => 'if (filter_input(INPUT_GET, "early") !== null) { setcookie("early", "1"); header("Location: http://kb.example/login"); http_response_code(302); echo "EARLY"; flush(); if (filter_input(INPUT_GET, "early") === "go") { exit; } }',
    'Late' => 'if ($_SERVER["REQUEST_URI"] === "/seed") { return; } $late = function (string $how): void { $r = $this->container["request"]; file_put_contents(DATA_DIR . "/late.txt", $how . " " . $_SERVER["HTTP_HOST"] . " " . implode(",", array_keys($_GET + $_COOKIE)) . " " . $r->getStringParam("late") . "\n", FILE_APPEND); header_register_callback(function () { header("X-Late: 1"); }); header("Location: http://kb.example/login"); http_response_code(302); setcookie("late", "1"); flush(); echo "LATE"; while (@ob_end_flush()); while (@ob_end_clean()); @ob_flush(); flush(); };
        register_shutdown_function($late, "shutdown"); $this->container["late"] = new class($late) { public function __construct(private $late) {} public function __destruct() { ($this->late)("destruct"); } };',
    'Fatal' => 'if ($_SERVER["REQUEST_URI"] !== "/seed") { ' . $die . ' $die((string) getenv("DIE")); }',
    // Its page dies while it is made. In a template PHP's words end up in the template's own buffer.
    'Crash' => $die . ' $this->hook->on("porch:kinds", fn (): array => [["kind" => "uptime", "plugin" => "Crash", "title" => "Crash", "about" => "", "answer" => function (array $page, array $request) use ($die): array { if ($request["path"] === "/template") { $this->template->render("Crash:die", ["die" => $die]); } if ($request["path"] === "/warn") { return ["page" => ["title" => "Warned", "body" => $this->template->render("Crash:warn")]]; } $die(getenv("DIE")); return []; }, "query" => []]]);',
    // Its page shows all that it can find out about whoever asked.
    'Nosy' => '$this->hook->on("porch:kinds", fn (): array => [["kind" => "uptime", "plugin" => "Nosy", "title" => "Nosy", "about" => "", "answer" => fn (array $page, array $request): array => ["type" => "text/plain", "cache" => 30, "body" => "NOSY " . json_encode([$_SERVER, $_ENV, $_GET, $_POST, $_COOKIE, $_REQUEST, array_diff_key($request, ["body" => 1]), $this->container["request"]->getStringParam("late"), $this->container["request"]->getIpAddress(), $this->container["request"]->getUri(), $this->container["request"]->getUserAgent()])], "query" => []]]);',
    'Stuck' => '$_SERVER["REQUEST_URI"] === "/seed" || ob_start(fn (string $said): string => $said . "STUCK", 0, 0);',
    'Files' => '$this->hook->on("porch:hosts", fn (): array => [["host" => "files.example", "plugin" => "Files"]]); if (str_ends_with($_SERVER["HTTP_HOST"], "files.example")) { echo "FILE " . $_SERVER["REQUEST_URI"]; exit; }',
    'Half' => '$this->hook->on("porch:kinds", fn (): array => [["kind" => "uptime", "plugin" => "Half", "title" => "Half", "about" => "", "answer" => fn (): array => ["type" => "text/plain", "body" => "HALF"], "query" => []]]); throw new \RuntimeException("half");',
];
foreach ($does as $name => $do) {
    if (in_array($name, $order, true)) {
        mkdir(PLUGINS_DIR . '/' . $name);
        file_put_contents(PLUGINS_DIR . "/$name/Plugin.php", sprintf($whole, $name, $do));
        if ($name === 'Crash') {
            mkdir(PLUGINS_DIR . '/Crash/Template');
            file_put_contents(PLUGINS_DIR . '/Crash/Template/die.php', 'SECRET <?php $die((string) getenv("DIE")) ?>');
            file_put_contents(PLUGINS_DIR . '/Crash/Template/warn.php', 'before <?= $nothing ?>after');
        }
    }
}
if (in_array('Broken', $order, true)) {
    mkdir(PLUGINS_DIR . '/Broken');
    file_put_contents(PLUGINS_DIR . '/Broken/Plugin.php', '<?php namespace Kanboard\Plugin\Broken; class Plugin extends \Kanboard\Core\Plugin\Base {
        public function initialize() { throw new \TypeError("broken"); } public function getCompatibleVersion() { return ">=1.2.0"; } }');
}
symlink(dirname(__DIR__, 2), PLUGINS_DIR . '/Porch');

try {
    foreach ($order as $name) {
        $container['pluginLoader']->initializePlugin($name);
    }
} catch (Error $e) {
    exit('KANBOARD FAILED');
}
if ($_SERVER['REQUEST_URI'] === '/seed') {
    $container['configModel']->save(['application_url' => 'http://kb.example/']);
    $project = $container['projectModel']->create(['name' => 'Sunroom']);
    $page = (int) $container['db']->table('porch_pages')->persist(['project_id' => $project, 'kind' => 'uptime', 'slug' => 'sunroom', 'title' => 'Sunroom', 'intro' => '', 'published_at' => 1, 'created_by' => 1, 'created_at' => 1]);
    foreach (['status.example' => $page, 'old.example' => null, 'files.example' => $page, 'docs.files.example' => null] as $host => $of) {
        $container['db']->table('porch_domains')->insert(['project_id' => $project, 'page_id' => $of, 'host' => $host, 'held' => $host, 'token' => 'x', 'created_at' => 1]);
    }
    exit($page > 0 ? 'SEEDED' : 'NO PAGE');
}
if ($_SERVER['SCRIPT_NAME'] === '/index.php') {
    $container['router']->dispatch();
    $container['dispatcher']->dispatch(new Symfony\Contracts\EventDispatcher\Event, 'app.bootstrap');
}
echo 'KANBOARD';
