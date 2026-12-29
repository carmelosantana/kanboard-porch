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
        $this->server = proc_open([PHP_BINARY, '-S', $this->at, __DIR__ . '/fixtures/front.php'], [['file', '/dev/null', 'r'], $out, $out], $pipes, getcwd(), ['WORK' => $this->work, 'ORDER' => $order] + getenv());
        for ($i = 0; $i < 100 && !@stream_socket_client('tcp://' . $this->at, timeout: 1); $i++) {
            usleep(50000);
        }
    }

    /** @return array{int, string} */
    private function get(string $host, string $path, string $more = ''): array
    {
        $body = (string) file_get_contents('http://' . $this->at . $path, context: stream_context_create(['http' => ['header' => 'Host: ' . $host . ($more === '' ? '' : "\r\n" . $more), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]));

        $this->headers = $http_response_header ?? [];

        return [(int) explode(' ', $http_response_header[0] ?? '0 0')[1], $body];
    }
}
