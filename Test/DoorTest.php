<?php

namespace Kanboard\Plugin\Porch\Test;

require_once __DIR__ . '/PorchTestCase.php';

final class DoorTest extends PorchTestCase
{
    public function testEverythingElseGoesOnToKanboard(): void
    {
        foreach (['https://kb.example/', 'https://kb.example/dashboard', 'https://kb.example/porches', 'https://kb.example/?controller=PorchController&plugin=Porch', 'https://unknown.example/'] as $url) {
            $this->assertNull($this->visit($url), $url);
        }
    }

    public function testAPageIsFoundWithAndWithoutRewriting(): void
    {
        $this->live($this->managed());
        $this->answers['/history'] = ['type' => 'text/plain', 'body' => 'Before.'];
        foreach (['/porch/sunroom' => 'All good.', '/porch/sunroom/' => 'All good.', '/index.php/porch/sunroom/history' => 'Before.', '/porch/sunroom/history?x=1' => 'Before.'] as $path => $body) {
            $this->assertSame([200, $body], [$this->visit('https://kb.example' . $path)['status'], $this->visit('https://kb.example' . $path)['body']], $path);
        }
        $this->assertSame('All good.', $this->visit('https://kb.example/kanboard/porch/sunroom', server: ['SCRIPT_NAME' => '/kanboard/index.php'])['body']);
        $this->assertSame('/kanboard/porch/sunroom', end($this->asked)[2]);
        foreach (['/porch/sunroom/nothing', '/porch/other', '/porch', '/porch/', '/porch/sunroom/../../x', '/porch/sunroom/%2e%2e', '/porch/SUNROOM'] as $path) {
            $this->assertSame(404, $this->visit('https://kb.example' . $path)['status'], $path);
        }
    }

    public function testAWrongLinkOnALivePageLeadsBackToIt(): void
    {
        $this->live($this->managed());
        $answer = $this->visit('https://kb.example/porch/sunroom/n/gone');
        $this->assertSame([404, 'no-store', 'noindex'], [$answer['status'], $answer['headers']['Cache-Control'], $answer['headers']['X-Robots-Tag']]);
        $this->assertStringContainsString('<a href="/porch/sunroom/">Go to Sunroom status</a>', $answer['body']);
        $this->assertSame('There is no page here.', $this->visit('https://kb.example/porch/other/n/gone')['body'], 'a page that is not live is not named');
    }

    public function testEveryAnswerIsLockedDown(): void
    {
        $id = $this->live($this->managed());
        $headers = $this->visit('https://kb.example/porch/sunroom')['headers'];
        $this->assertSame("default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'", $headers['Content-Security-Policy']);
        $this->assertSame(['nosniff', 'same-origin', 'public, max-age=30, stale-while-revalidate=60, stale-if-error=86400'], [$headers['X-Content-Type-Options'], $headers['Referrer-Policy'], $headers['Cache-Control']]);
        $this->assertArrayNotHasKey('X-Robots-Tag', $headers);
        $this->container['porchActions']->update($id, ['indexed' => false]);
        $this->assertSame('noindex', $this->visit('https://kb.example/porch/sunroom')['headers']['X-Robots-Tag']);

        $this->answers['/r/secret'] = ['type' => 'text/plain', 'body' => 'Yours.', 'private' => true];
        $headers = $this->visit('https://kb.example/porch/sunroom/r/secret')['headers'];
        $this->assertSame(['no-store', 'noindex'], [$headers['Cache-Control'], $headers['X-Robots-Tag']]);
        $this->assertSame('no-store', $this->visit('https://kb.example/porch/nothing')['headers']['Cache-Control'], 'a page published in a minute must not stay missing');
    }

    public function testABusyMinuteAsksTheKindOnce(): void
    {
        $id = $this->live($this->managed());
        $first = $this->visit('https://kb.example/porch/sunroom');
        $this->answers['/']['body'] = 'Checkout is down.';
        $this->assertSame('All good.', $this->visit('https://kb.example/porch/sunroom')['body']);
        $this->assertCount(1, $this->asked);
        $this->assertSame([304, ''], array_values(array_intersect_key($this->visit('https://kb.example/porch/sunroom', server: ['HTTP_IF_NONE_MATCH' => $first['headers']['ETag']]), ['status' => 1, 'body' => 1])));

        $this->now += 15;
        $this->assertSame('Checkout is down.', $this->visit('https://kb.example/porch/sunroom')['body']);
        $this->answers['/']['body'] = 'We are on it.';
        $this->container['porchPages']->forget($id);
        $this->assertSame('We are on it.', $this->visit('https://kb.example/porch/sunroom')['body'], 'what people write is there right away');
    }

    public function testWhatOneVisitorAsksForIsNotShownToTheNext(): void
    {
        $this->live($this->managed());
        $this->answers['/'] = static fn (array $page, array $request): array => ['type' => 'text/plain', 'cache' => 15, 'body' => json_encode([$request['query'], $request['ip'], $request['type'], isset($request['accept'])])];
        $plain = '[[],"","",false]';
        $this->assertSame('[{"about":"mine"},"","",false]', $this->visit('https://kb.example/porch/sunroom?about=mine')['body']);
        $this->assertSame($plain, $this->visit('https://kb.example/porch/sunroom')['body']);
        $this->assertSame('[{"about":"mine"},"","",false]', $this->visit('https://kb.example/porch/sunroom?about=mine')['body']);
        $this->assertSame($plain, $this->visit('https://kb.example/porch/sunroom?utm_source=x')['body'], 'the kind hears only what it asked for');
        $this->answers['/history'] = $this->answers['/'];
        $this->assertSame($plain, $this->visit('https://kb.example/porch/sunroom/history?about=mine')['body'], 'and only where it asked for it');
        $this->answers['/'] = ['type' => 'text/plain', 'cache' => 15, 'body' => 'New.'];
        $this->assertSame($plain, $this->visit('https://kb.example/porch/sunroom?utm_source=y')['body'], 'so a link from a newsletter costs nothing');
    }

    public function testWhatWasKeptGoesWithThePluginThatMadeIt(): void
    {
        $this->live($this->managed());
        $first = $this->visit('https://kb.example/porch/sunroom');
        $this->assertSame('All good.', $first['body']);
        $etag = $first['headers']['ETag'];
        $loader = new class {
            public array $plugins = [];

            public function getPlugins(): array
            {
                return $this->plugins;
            }
        };
        $this->container['pluginLoader'] = $loader;
        foreach ([0, 16, 3601] as $age) {
            $this->now = self::NOW + $age;
            $gone = $this->visit('https://kb.example/porch/sunroom', server: ['HTTP_IF_NONE_MATCH' => $etag]);
            $this->assertSame([404, 'no-store'], [$gone['status'], $gone['headers']['Cache-Control']], "after $age seconds, and a proxy that keeps pages through errors has to hear that it is gone");
        }
        $this->assertSame(200, $this->visit('https://kb.example/porch/sunroom/privacy')['status'], 'this one is Porch\'s own');
        $loader->plugins = ['Lookout' => true];
        $this->assertSame('All good.', $this->visit('https://kb.example/porch/sunroom')['body']);
    }

    public function testPathsThatLookAlikeAreKeptApart(): void
    {
        $this->live($this->managed());
        foreach (['/n/a', '/n/A'] as $path) {
            $this->answers[$path] = ['type' => 'text/plain', 'cache' => 15, 'body' => $path];
        }
        foreach (['/n/a', '/n/A', '/n/a', '/n/A'] as $path) {
            $this->assertSame($path, $this->visit('https://kb.example/porch/sunroom' . $path)['body']);
        }
        $this->answers['/'] = ['type' => 'text/plain', 'cache' => 15, 'body' => 'Deep.'];
        $dir = '/' . str_repeat('d', 200);
        $this->visit('https://kb.example' . $dir . '/porch/sunroom', server: ['SCRIPT_NAME' => $dir . '/index.php']);
        $this->answers['/history'] = ['type' => 'text/plain', 'cache' => 15, 'body' => 'Before.'];
        $this->assertSame('Before.', $this->visit('https://kb.example' . $dir . '/porch/sunroom/history', server: ['SCRIPT_NAME' => $dir . '/index.php'])['body']);
    }

    public function testAPageKeepsSoManyAnswersAndNoMore(): void
    {
        $id = $this->live($this->managed());
        $rows = fn (): int => $this->container['db']->table('porch_cache')->eq('page_id', $id)->count();
        for ($i = 0; $i < 310; ++$i) {
            $this->answers['/n/' . $i] = ['type' => 'text/plain', 'cache' => 15, 'body' => (string) $i];
            $this->assertSame((string) $i, $this->visit('https://kb.example/porch/sunroom/n/' . $i)['body']);
        }
        $this->assertSame(300, $rows());
    }

    public function testAnotherPortOrSchemeIsNotThePageItself(): void
    {
        $id = $this->live($this->managed());
        $this->answers['/report'] = ['type' => 'text/plain', 'body' => 'Thanks.'];
        $send = fn (string $url, array $server): int => $this->visit($url, 'POST', 'what=late', $server)['status'];
        $kb = 'https://kb.example/porch/sunroom/report';
        foreach (['http://kb.example', 'https://kb.example:8443', 'https://kb.example:80', 'null', 'https://', 'kb.example', 'https://kb.example@evil.example'] as $origin) {
            $this->assertSame(403, $send($kb, ['HTTP_ORIGIN' => $origin]), $origin);
        }
        $this->assertSame(403, $send($kb, ['HTTP_ORIGIN' => 'https://kb.example', 'HTTP_SEC_FETCH_SITE' => 'same-site']), 'the browser knows better');
        $this->assertSame(200, $send($kb, ['HTTP_ORIGIN' => 'https://KB.example:443']));
        $this->assertSame(200, $send('http://kb.example/porch/sunroom/report', ['HTTP_ORIGIN' => 'https://kb.example']), 'a proxy took the TLS off');
        $this->assertSame(200, $send('http://kb.example/porch/sunroom/report', ['HTTP_ORIGIN' => 'https://kb.example', 'HTTP_X_FORWARDED_PROTO' => 'https']));
        $this->assertSame(200, $send('https://kb.example:8443/porch/sunroom/report', ['HTTP_ORIGIN' => 'https://kb.example:8443']));
        $this->proven($id, 'status.sunroom.example');
        $this->assertSame(200, $send('https://status.sunroom.example/report', ['HTTP_ORIGIN' => 'https://status.sunroom.example']));
        $this->assertSame(403, $send('https://status.sunroom.example/report', ['HTTP_ORIGIN' => 'https://status.sunroom.example:8443']));
        $this->container['configModel']->save(['application_url' => 'https://kb.example:8443/']);
        $this->assertSame(200, $send($kb, ['HTTP_ORIGIN' => 'https://kb.example:8443']), 'a proxy that leaves the port out');
        $this->container['configModel']->save(['application_url' => 'http://kb.example/']);
        $this->assertSame(200, $send('http://kb.example/porch/sunroom/report', ['HTTP_ORIGIN' => 'http://kb.example']));
    }

    public function testWhenRenderingFailsTheLastPageIsShownAndNothingLeaks(): void
    {
        $this->live($this->managed());
        $this->answers['/history'] = fn () => throw new \RuntimeException('SQLSTATE secret');
        $broken = $this->visit('https://kb.example/porch/sunroom/history');
        $this->assertSame([503, '30'], [$broken['status'], $broken['headers']['Retry-After']]);
        $this->assertStringNotContainsString('secret', $broken['body']);

        $this->visit('https://kb.example/porch/sunroom');
        $this->answers['/'] = fn () => throw new \RuntimeException('SQLSTATE secret');
        $this->now += 600;
        $this->assertSame([200, 'All good.'], [$this->visit('https://kb.example/porch/sunroom')['status'], $this->visit('https://kb.example/porch/sunroom')['body']]);
        $this->now += 3600;
        $this->assertSame(503, $this->visit('https://kb.example/porch/sunroom')['status'], 'an hour old is too old to be called the state');
    }

    public function testFormsGoToTheKindOnlyFromThePageItself(): void
    {
        $this->live($this->managed());
        $this->answers['/report'] = fn (array $page, array $request): array => ['type' => 'text/plain', 'status' => 202, 'body' => $request['method'] . ' ' . $request['body']()];
        $from = static fn (string $origin): array => ['HTTP_ORIGIN' => $origin];
        $this->assertSame([202, 'POST what=late'], array_values(array_intersect_key($this->visit('https://kb.example/porch/sunroom/report', 'POST', 'what=late', $from('https://kb.example')), ['status' => 1, 'body' => 1])));
        $this->assertSame('no-store', $this->visit('https://kb.example/porch/sunroom/report', 'POST', 'what=late', $from('https://kb.example'))['headers']['Cache-Control']);
        $this->assertSame(403, $this->visit('https://kb.example/porch/sunroom/report', 'POST', 'what=late', $from('https://evil.example'))['status']);
        $this->assertSame(403, $this->visit('https://kb.example/porch/sunroom/report', 'POST', 'what=late')['status']);
        $this->assertSame(202, $this->visit('https://kb.example/porch/sunroom/report', 'POST', 'what=late', ['HTTP_SEC_FETCH_SITE' => 'same-origin'])['status']);
        $this->assertSame(405, $this->visit('https://kb.example/porch/sunroom', 'DELETE')['status']);
        $this->assertSame('', $this->visit('https://kb.example/porch/sunroom', 'HEAD')['body']);
    }

    public function testAKindCanHandOverPartsAndGetTheSharedFrame(): void
    {
        $id = $this->live($this->managed(), 'sunroom', ['accent' => '#2f6f4f', 'home' => 'https://sunroom.example/']);
        $this->answers['/'] = ['page' => ['title' => 'All <good>', 'about' => 'Is it "up"?', 'body' => '<h1>All good</h1>', 'css' => ['plugins/Lookout/Assets/css/public.css'], 'js' => [], 'feed' => '/feed.atom', 'foot' => 'Watched by Lookout']];
        $html = $this->visit('https://kb.example/porch/sunroom');
        $this->assertSame('text/html; charset=utf-8', $html['headers']['Content-Type']);
        foreach (['<html lang="en">', '<title>All &lt;good&gt;</title>', 'content="Is it &quot;up&quot;?"', '<h1>All good</h1>', 'href="/plugins/Lookout/Assets/css/public.css?', 'href="/porch/sunroom/accent"', 'type="application/atom+xml" href="/porch/sunroom/feed.atom"', '<link rel="canonical" href="https://kb.example/porch/sunroom">', 'href="/porch/sunroom/privacy"', 'Watched by Lookout'] as $part) {
            $this->assertStringContainsString($part, $html['body']);
        }
        $this->assertDoesNotMatchRegularExpression('/<style|<script>|\son\w+=|style=/', $html['body'], 'the policy would block these');
        $this->assertSame(['text/css; charset=utf-8', ':root{--accent:#2f6f4f}'], [$this->visit('https://kb.example/porch/sunroom/accent')['headers']['Content-Type'], $this->visit('https://kb.example/porch/sunroom/accent')['body']]);
        $this->working($id, 'status.sunroom.example');
        $html = $this->visit('https://status.sunroom.example/')['body'];
        $this->assertStringContainsString('href="/accent"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://status.sunroom.example/">', $html);
    }

    public function testACopyCarriesItsOwnStyles(): void
    {
        $this->live($this->managed());
        $this->answers['/copy'] = ['type' => 'text/html; charset=utf-8', 'body' => '<style>b{}</style>', 'styles' => ['b{}']];
        $this->assertStringContainsString("style-src 'self' 'sha256-" . base64_encode(hash('sha256', 'b{}', true)) . "'", $this->visit('https://kb.example/porch/sunroom/copy')['headers']['Content-Security-Policy']);
    }

    public function testAnAdministratorCanCloseThemAll(): void
    {
        $id = $this->live($this->managed());
        $this->proven($id, 'status.sunroom.example');
        $this->container['configModel']->save(['porch_closed' => 1]);
        $this->assertSame([404, 404], [$this->visit('https://kb.example/porch/sunroom')['status'], $this->visit('https://status.sunroom.example/')['status']]);
        $this->container['configModel']->save(['porch_closed' => 0]);
        $this->container['porchPages']->update($id, ['stopped_at' => $this->now]);
        $this->assertSame(404, $this->visit('https://kb.example/porch/sunroom')['status']);
        $this->expectExceptionMessage('An administrator took this page down.');
        $this->container['porchActions']->publish($id);
    }

    public function testAClosedProjectShowsNothing(): void
    {
        $project = $this->managed();
        $this->live($project);
        $this->container['projectModel']->disable($project);
        $this->assertSame(404, $this->visit('https://kb.example/porch/sunroom')['status']);
    }
}
