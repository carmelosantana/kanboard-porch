<?php

namespace Kanboard\Plugin\Porch\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whole requests through PHP's web server: a visitor's domain leads to Porch alone, whatever else is installed. */
final class FrontTest extends TestCase
{
    private string $work = '';
    private string $at = '';
    /** @var list<string> of the last answer */
    private array $headers = [];
    /** @var resource|null */
    private $server = null;
    /** @var list<string> for PHP */
    private array $with = [];
    private string $die = '';

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->work !== '') {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->work, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->work);
        }
    }

    public static function orders(): array
    {
        return ['before' => ['Early,Porch'], 'after' => ['Porch,Early'], 'both' => ['Early,Porch,Alone'], 'replaced' => ['Porch,Alone']];
    }

    #[DataProvider('orders')]
    public function testNoOtherPluginAnswersOnAVisitorsDomain(string $order): void
    {
        $this->start($order);
        $this->assertSame([200, 'EARLY'], $this->get('kb.example', '/?early=1'), 'on Kanboard\'s own address it does');
        foreach (['status.example', 'old.example', 'STATUS.example.', 'status.example:8080'] as $host) {
            foreach (['/?early=1', '/index.php?early=1', '/porch?early=1', '/login', '/?controller=AuthController&action=login'] as $path) {
                [$status, $body] = $this->get($host, $path);
                $this->assertSame(404, $status, "$order $host$path");
                $this->assertDoesNotMatchRegularExpression('/EARLY|KANBOARD/', $body, "$order $host$path");
            }
            $this->assertSame([404, 'There is no page here.'], $this->get($host, '/jsonrpc.php?early=1'));
        }
        $this->assertStringContainsString('Privacy · Sunroom', $this->get('status.example', '/privacy')[1], 'and the page is there');
        $this->assertStringContainsString('Privacy · Sunroom', $this->get('kb.example', '/porch/sunroom/privacy')[1]);
        $this->assertStringEndsWith('KANBOARD', $this->get('kb.example', '/dashboard')[1]);
    }

    public function testAPluginThatAnswersWhileItLoadsDoesNotSeeTheVisitor(): void
    {
        $this->start('Porch,Early,Eager');
        $this->assertStringContainsString('EARLY', $this->get('kb.example', '/?early=1')[1]);
        foreach (['status.example', 'old.example'] as $host) {
            foreach (['/?early=1', '/early', '/'] as $path) {
                [$status, $body] = $this->get($host, $path, "X-Early: 1\r\nCookie: early=1");
                $this->assertSame(404, $status, $host . $path);
                $this->assertDoesNotMatchRegularExpression('/EARLY|KANBOARD|\A /', $body, $host . $path);
            }
        }
        $this->assertStringContainsString('Privacy · Sunroom', $this->get('status.example', '/privacy')[1]);
    }

    public function testWhatAPluginSaysWhileItLoadsIsThrownAway(): void
    {
        $this->start('Porch,Early,Rude');
        $this->assertStringContainsString('EARLY', $this->get('kb.example', '/?early=1')[1]);
        $this->assertSame([503, 'This page can\'t be shown right now. Try again in a minute.'], $this->get('status.example', '/?early=1'));
        $this->assertStringNotContainsString('X-Early', implode("\n", $this->headers));
        $this->assertStringContainsString('Content-Security-Policy', implode("\n", $this->headers));
        $this->assertStringContainsString('Privacy · Sunroom', $this->get('status.example', '/privacy')[1]);
    }

    public function testHeadersThatAPluginPushesOutWhileItLoadsAreReplaced(): void
    {
        $this->start('Porch,Pushy');
        $this->assertSame(302, $this->get('kb.example', '/?early=go')[0]);
        foreach (['go', 'stay'] as $then) {
            $this->assertSame([503, 'This page can\'t be shown right now. Try again in a minute.'], $this->get('status.example', '/privacy?early=' . $then), $then);
            $this->assertDoesNotMatchRegularExpression('/Location|Set-Cookie/i', implode("\n", $this->headers));
            $this->assertStringContainsString('no-store', implode("\n", $this->headers));
        }
        $this->assertStringContainsString('Privacy · Sunroom', $this->get('status.example', '/privacy')[1]);
    }

    public function testNothingIsAddedOnceTheAnswerIsThere(): void
    {
        foreach (['Porch,Late', 'Late,Porch', 'Porch,Late,Early'] as $order) {
            $this->start($order);
            file_put_contents($this->work . '/late.txt', '');
            foreach (['status.example' => ['/privacy' => 200, '/login' => 404], 'old.example' => ['/' => 404]] as $host => $paths) {
                foreach ($paths as $path => $status) {
                    [$got, $body] = $this->get($host, $path . '?late=1', 'Cookie: late=1');
                    $this->assertSame($status, $got, "$order $host$path");
                    $this->assertDoesNotMatchRegularExpression('/LATE|KANBOARD/', $body, "$order $host$path");
                    $this->assertDoesNotMatchRegularExpression('/Location|Set-Cookie|X-Late/i', implode("\n", $this->headers), "$order $host$path");
                    $status === 200 && $this->assertStringEndsWith("</html>\n", $body);
                }
            }
            $said = (string) file_get_contents($this->work . '/late.txt');
            $this->assertStringContainsString('shutdown kb.example', $said);
            $this->assertDoesNotMatchRegularExpression('/status|old|late/', $said, 'and it does not learn who came');
            $this->tearDown();
        }
        $this->work = '';
        $this->server = null;
    }

    public function testNothingIsAddedWhenPhpHoldsTheAnswerBack(): void
    {
        foreach (['zlib.output_compression=1', 'output_buffering=65536', 'output_handler=ob_gzhandler'] as $setting) {
            foreach (['Porch,Late', 'Late,Porch'] as $order) {
                $this->with = ['-d', $setting];
                $this->start($order);
                [$status, $body] = $this->get('status.example', '/privacy', 'Accept-Encoding: gzip');
                $said = implode("\n", $this->headers) . $body;
                $this->assertSame(200, $status, $setting . $order);
                $this->assertStringContainsString('Privacy · Sunroom', $body, $setting . $order);
                $this->assertDoesNotMatchRegularExpression('/Location|Set-Cookie|X-Late|LATE|Content-Encoding/', $said, $setting . $order);
                $this->tearDown();
            }
        }
        $this->work = '';
        $this->server = null;
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: int, 4?: string}> */
    public static function endings(): array
    {
        $all = [];
        foreach (['Porch,Stuck,Late', 'Porch,Late,Stuck', 'Late,Porch,Stuck', 'Stuck,Porch,Late', 'Late,Stuck,Porch', 'Porch,Late,Broken', 'Late,Porch,Broken'] as $order) {
            $all[$order] = [$order, 'status.example', '/privacy?late=1', 503];
        }
        foreach (['memory', 'time', 'user', 'compile'] as $how) {
            foreach (['Porch,Late,Fatal', 'Late,Porch,Fatal'] as $order) {
                $all["$order $how"] = [$order, 'status.example', '/privacy?late=1', 503, $how];
            }
            foreach (['/', '/template'] as $path) {
                $all["Late,Porch,Crash $how $path"] = ['Late,Porch,Crash', 'status.example', $path . '?late=1', 503, $how];
            }
        }
        foreach (['Porch,Late,Rude', 'Late,Porch,Rude', 'Late,Porch,Pushy', 'Late,Porch,Eager'] as $order) {
            $all[$order . ' ends it'] = [$order, 'status.example', '/privacy?late=1&early=go', $order === 'Late,Porch,Eager' ? 200 : 503];
        }
        foreach ($all as $name => $one) { // the same page at Kanboard's own address
            $all["$name at home"] = [$one[0], 'kb.example', '/porch/sunroom' . $one[2]] + $one;
        }
        foreach (['Porch,Late', 'Late,Porch', 'Late,Stuck,Porch'] as $order) {
            $all[$order . ' jsonrpc'] = [$order, 'status.example', '/jsonrpc.php?late=1', $order === 'Late,Stuck,Porch' ? 503 : 404];
            $all[$order . ' unclear'] = [$order, "fa\u{DF}.example", '/?late=1', $order === 'Late,Stuck,Porch' ? 503 : 400];
        }

        return $all;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('endings')]
    public function testHoweverARequestEndsNobodyAddsToItOrLearnsWhoCame(string $order, string $host, string $path, int $status, string $die = ''): void
    {
        $this->with = ['-d', 'display_errors=1'];
        $this->die = $die;
        $this->start($order);
        file_put_contents($this->work . '/late.txt', '');
        [$got, $body] = $this->get($host, $path, 'Cookie: late=1');
        $this->assertSame($status, $got, $body);
        $this->assertDoesNotMatchRegularExpression('/Location|Set-Cookie|X-Late|X-Early/i', implode("\n", $this->headers));
        $this->assertStringContainsString('Content-Security-Policy', implode("\n", $this->headers));
        $status === 503 && $this->assertSame('This page can\'t be shown right now. Try again in a minute.', $body);
        $this->assertDoesNotMatchRegularExpression('/LATE|EARLY|STUCK|KANBOARD|Fatal error|SECRET/', $body);
        $said = (string) file_get_contents($this->work . '/late.txt');
        str_starts_with($order, 'Porch') || $this->assertStringContainsString('shutdown kb.example', $said); // else it may not be loaded yet
        $this->assertDoesNotMatchRegularExpression('/status|late|fa/', $said);
    }

    /** What a page says may be shown to the next visitor, at every address it has. */
    public function testAPageCanNotLearnWhoAsked(): void
    {
        foreach (['Porch,Nosy', 'Nosy,Porch'] as $order) {
            foreach (['status.example' => '/', 'kb.example' => '/porch/sunroom'] as $host => $path) {
                $this->start($order);
                [$status, $first] = $this->get($host, $path . '?late=SECRET', "Cookie: KB_SID=SECRET\r\nX-Forwarded-For: 203.0.113.9\r\nUser-Agent: SECRET\r\nAuthorization: Basic U0VDUkVU");
                $this->assertSame(200, $status, $first);
                $this->assertStringStartsWith('NOSY', $first);
                $this->assertDoesNotMatchRegularExpression('/SECRET|U0VDUkVU|203\.0\.113|"(REMOTE_ADDR|REMOTE_PORT)":"(?!0\.0\.0\.0")/', $first, "$order $host");
                $this->assertSame($first, $this->get($host, $path)[1]);
                $this->tearDown();
            }
        }
        $this->work = '';
        $this->server = null;
    }

    public function testKanboardsOwnPagesAreLeftAsTheyWere(): void
    {
        $this->start('Late,Porch,Early');
        foreach (['/porches', '/login', '/?porch=/porch/sunroom', '/jsonrpc.php/porch/sunroom'] as $path) {
            $this->assertStringStartsWith('KANBOARD', $this->get('kb.example', $path)[1], $path);
        }
        $this->assertSame([200, 'EARLY'], [200, substr($this->get('kb.example', '/login?early=1')[1], 0, 5)]);
    }

    public function testABufferThatNobodyCanRemoveEndsInARefusal(): void
    {
        $this->start('Porch,Stuck');
        $this->assertSame([503, 'This page can\'t be shown right now. Try again in a minute.'], $this->get('status.example', '/privacy'));
    }

    public function testNoSpellingOfAVisitorsDomainOpensKanboard(): void
    {
        $this->start('Porch');
        foreach (['Status.Example..', 'status.example.:80', 'STATUS.EXAMPLE:'] as $host) {
            $this->assertStringContainsString('Privacy · Sunroom', $this->get($host, '/privacy')[1], $host);
            $this->assertSame(404, $this->get($host, '/login')[0], $host);
        }
        // Browsers send the DNS form. In any other script it could mean more than one name.
        foreach (["status.example\u{3002}", "status\u{FF0E}example\u{FF61}:80", "\u{FF53}tatus.example", "fa\u{DF}.example", "\u{3C2}.example", "\xff.example", "status.example\u{FF1A}80", 'status.example:abc', 'a@status.example', 'status.example, kb.example', 'status.example/'] as $host) {
            foreach (['/login', '/jsonrpc.php', '/privacy'] as $path) {
                $this->assertSame([400, 'This address is not written in a way that this server understands.'], $this->get($host, $path), $host . $path);
            }
        }
        foreach (['kb.example:8080', '127.0.0.1', '[::1]:80', 'my_kanboard', 'localhost'] as $host) {
            $this->assertStringEndsWith('KANBOARD', $this->get($host, '/login')[1], $host);
        }
    }

    public function testAPluginThatDidNotLoadShowsNoPage(): void
    {
        foreach (['Porch,Half', 'Half,Porch'] as $order) {
            $this->start($order);
            foreach ([['status.example', '/'], ['kb.example', '/porch/sunroom']] as [$host, $path]) {
                $this->assertSame([404, 'There is no page here.'], $this->get($host, $path), $order . ' ' . $host);
            }
            $this->tearDown();
        }
        $this->work = '';
        $this->server = null;
    }

    public function testAHostGivenToAnotherPluginIsAnsweredByItAlone(): void
    {
        foreach (['Porch,Files,Early', 'Files,Porch,Early', 'Early,Porch,Files'] as $order) {
            $this->start($order);
            $this->assertStringEndsWith('KANBOARD', $this->get('kb.example', '/')[1]); // Porch hears of the host
            foreach (['files.example', 'docs.files.example'] as $host) {
                $this->assertSame([200, 'FILE /v1/a?early=1'], $this->get($host, '/v1/a?early=1'), "$order $host");
                $this->assertSame([404, 'There is no page here.'], $this->get($host . ':8443', '/login?early=1'), "$order: what it leaves is not Kanboard's");
            }
            $this->assertNotSame('FILE', substr($this->get('status.example', '/v1/a')[1], 0, 4));
            $this->tearDown();
        }
        $this->work = '';
        $this->server = null;
    }

    public function testNobodyHasToOpenKanboardBeforePorchKnowsWhoseHostItIs(): void
    {
        foreach (['Porch,Files,Early', 'Files,Porch,Early', 'Early,Porch,Files'] as $order) {
            foreach (['files.example', 'docs.files.example'] as $host) {
                $this->start($order);
                [$status, $body] = $this->get($host, '/privacy');
                $first = str_starts_with($order, 'Files') ? [200, 'FILE /privacy'] : [503, 'This page can\'t be shown right now. Try again in a minute.'];
                $this->assertSame($first, [$status, $body], "$order $host: the page is never shown there");
                $this->assertSame([200, 'FILE /v1/a'], $this->get($host, '/v1/a'), "$order $host");
                $this->stop();

                // The other plugin is removed, so the page gets its domain back.
                $this->serve('Porch,Early');
                $this->assertStringContainsString($host === 'files.example' ? 'Privacy · Sunroom' : 'There is no page here.', $this->get($host, '/privacy')[1]);
                $this->tearDown();
            }
        }
        $this->work = '';
        $this->server = null;
    }

    private function stop(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
    }

    public function testAnErrorElsewhereDoesNotOpenKanboardOnAVisitorsDomain(): void
    {
        $this->start('Porch,Broken');
        $this->assertSame([503, 'This page can\'t be shown right now. Try again in a minute.'], $this->get('status.example', '/login'));
        $this->assertSame('KANBOARD FAILED', $this->get('kb.example', '/login')[1]);
    }

    public function testAWarningIsNotPartOfThePage(): void
    {
        $this->with = ['-d', 'display_errors=1'];
        $this->start('Porch,Crash');
        [$status, $body] = $this->get('status.example', '/warn');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('before after', $body);
        $this->assertStringNotContainsString('Undefined', $body);
        $this->assertStringContainsString('Undefined variable $nothing', (string) file_get_contents($this->work . '/server.log'));
    }

    private function start(string $order): void
    {
        if (!extension_loaded('pdo_sqlite') || !function_exists('proc_open')) {
            $this->markTestSkipped('This needs SQLite and proc_open.');
        }
        $this->work = sys_get_temp_dir() . '/porch-front-' . bin2hex(random_bytes(6));
        mkdir($this->work);
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $this->at = (string) stream_socket_get_name($free, false);
        fclose($free);
        $this->serve(str_replace(',Broken', '', $order));
        $this->assertStringEndsWith('SEEDED', $this->get('kb.example', '/seed')[1], (string) file_get_contents($this->work . '/server.log'));
        if (str_contains($order, 'Broken')) {
            $this->stop();
            $this->serve($order);
        }
    }

    private function serve(string $order): void
    {
        $out = ['file', $this->work . '/server.log', 'a'];
        $this->server = proc_open([PHP_BINARY, ...$this->with, '-S', $this->at, __DIR__ . '/fixtures/front.php'], [['file', '/dev/null', 'r'], $out, $out], $pipes, getcwd(), ['WORK' => $this->work, 'ORDER' => $order, 'DIE' => $this->die] + getenv());
        for ($i = 0; $i < 100 && !@stream_socket_client('tcp://' . $this->at, timeout: 1); $i++) {
            usleep(50000);
        }
    }

    /** @return array{int, string} */
    private function get(string $host, string $path, string $more = ''): array
    {
        $body = (string) file_get_contents('http://' . $this->at . $path, context: stream_context_create(['http' => ['header' => 'Host: ' . $host . ($more === '' ? '' : "\r\n" . $more), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]));

        $this->headers = $http_response_header ?? [];
        if (preg_match('/^Content-Length: (\d+)/mi', implode("\n", $this->headers), $long) === 1) {
            $body = substr($body, 0, (int) $long[1]); // as a browser does
        }

        return [(int) explode(' ', $http_response_header[0] ?? '0 0')[1], $body];
    }
}
