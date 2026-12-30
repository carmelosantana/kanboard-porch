<?php

namespace Kanboard\Plugin\Porch\Net;

use Kanboard\Core\Base;
use Kanboard\Plugin\Porch\Model\Domains;
use Throwable;

/**
 * Answers visitors. It decides from the request alone, before a session opens, so a visitor gets no cookie and never
 * meets Kanboard's pages. Everything it can say about a page comes from the page's kind.
 */
final class Door extends Base
{
    private const POLICY = "default-src 'none'; style-src 'self'%s; script-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
    /** What a proxy may keep. An old page is better than none while this server is down. */
    private const KEEP = 'public, max-age=30, stale-while-revalidate=60, stale-if-error=86400';
    /** A page that can't be made is shown as it was, if that was within the hour. */
    private const OLD = 3600;
    private const BODY = 20000;
    /** So many answers are kept of one page. */
    private const MOST = 300;

    /**
     * @param array<string, mixed> $server as PHP gives it
     * @param callable(int): string $read the body, up to this many bytes and one more
     * @return ?array{status: int, headers: array<string, string>, body: string} null: not ours, Kanboard goes on
     */
    public function answer(array $server, array $query, callable $read): ?array
    {
        $host = Domains::plain((string) ($server['HTTP_HOST'] ?? ''));
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($server['SCRIPT_NAME'] ?? '/index.php'))), '/');
        $path = self::path((string) ($server['REQUEST_URI'] ?? '/'), $dir);
        $domain = $this->porchDomains->holder($host);
        if ($domain === null && !self::isPublic($server)) {
            return null;
        }
        $method = (string) ($server['REQUEST_METHOD'] ?? 'GET');
        $answer = $this->respond($domain, $dir, $path, $method, $server, $query, $read);
        if ($method === 'HEAD') {
            $answer['body'] = '';
        }

        return $answer;
    }

    /** Whether it asks for something below /porch, which is public at every address. */
    public static function isPublic(array $server): bool
    {
        $path = self::path((string) ($server['REQUEST_URI'] ?? '/'), rtrim(str_replace('\\', '/', dirname((string) ($server['SCRIPT_NAME'] ?? '/index.php'))), '/'));

        return $path === '/porch' || str_starts_with($path, '/porch/');
    }

    /** The path below Kanboard's folder, also as /index.php/… for servers that do not rewrite. */
    public static function path(string $uri, string $dir): string
    {
        $path = strtok($uri, '?#') ?: '/';
        foreach ([$dir, '/index.php'] as $front) {
            if ($front !== '' && ($path === $front || str_starts_with($path, $front . '/'))) {
                $path = substr($path, strlen($front)) ?: '/';
            }
        }

        return $path;
    }

    private function respond(?array $domain, string $dir, string $path, string $method, array $server, array $query, callable $read): array
    {
        $this->porchDomains->learn(); // all plugins are there by now, and what follows names domains
        if ($domain !== null) {
            if ($this->porchDomains->owner((string) $domain['held']) !== null) {
                return self::nothing(); // its plugin had its chance to answer
            }
            if (preg_match('~\A' . Domains::PROOF . '([0-9a-f]{32})\z~', $path, $asked) === 1) {
                return self::plain(200, $this->porchDomains->proof((string) $domain['held'], $asked[1]));
            }
            [$page, $base] = [$domain['page_id'] === null ? null : $this->porchPages->find((int) $domain['page_id']), $dir];
        } else {
            [, , $slug, $rest] = explode('/', $path, 4) + ['', '', '', ''];
            if ($slug === '-') {
                return $this->proxy($rest, $query);
            }
            [$page, $base, $path] = [$this->porchPages->bySlug($slug), $dir . '/porch/' . $slug, '/' . $rest];
        }
        if (!$this->porchSettings->isOpen() || !$this->porchPages->isLive($page)) {
            return self::nothing();
        }
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            return self::plain(405, 'This does not work here.', ['Allow' => 'GET, HEAD, POST']);
        }
        if ($method === 'POST') {
            return $this->isOwnForm($server) ? $this->post($page, $base, $path, $server, $read) : self::plain(403, 'Send this from the page itself.');
        }

        return $this->get($page, $base, $path, $server, $query);
    }

    private function get(array $page, string $base, string $path, array $server, array $query): array
    {
        if (!$this->porchKinds->isThere($page) && !in_array($path, ['/accent', '/privacy'], true)) {
            return self::nothing(); // nor what was kept of it, here or by a proxy: those show it through a 503, but not through a 404
        }
        $now = ($this->porchClock)();
        $query = $this->porchKinds->query($page, $path, $query);
        $keep = $query === [] && strlen($path) <= 100; // an answer to somebody's own question is not kept
        $place = hash('sha256', $base . "\n" . $path); // MySQL would take capitals for the same place
        $cache = $this->db->table('porch_cache')->eq('page_id', $page['id'])->eq('place', $place);
        $kept = $keep ? ($cache->findOne() ?: null) : null;
        $old = $kept === null ? null : json_decode((string) $kept['answer'], true);
        if ($old !== null && $now - (int) $kept['made_at'] < $old['cache']) {
            return self::fresh($old, $server);
        }
        try {
            $given = $this->own($page, $base, $path) ?? $this->porchKinds->answer($page, $this->request($page, $base, $path, 'GET', $server, $query, static fn (): string => ''));
            $given ??= ['status' => 404, 'private' => true, 'page' => ['title' => 'Not here · ' . $page['title'], 'body' => $this->template->render('Porch:public/missing', ['page' => $page, 'base' => $base])]];
            $answer = $this->finish($page, $base, $path, $given);
        } catch (Throwable $e) {
            $this->logger->error('Porch: a page could not be made (' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')');

            return $old !== null && $now - (int) $kept['made_at'] < self::OLD ? self::fresh($old, $server) : self::broken();
        }
        if ($answer['cache'] > 0 && $answer['status'] === 200 && $keep && ($kept !== null || $this->db->table('porch_cache')->eq('page_id', $page['id'])->count() < self::MOST)) {
            $row = ['made_at' => $now, 'answer' => json_encode($answer, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)];
            try {
                $kept === null ? $this->db->table('porch_cache')->insert($row + ['page_id' => $page['id'], 'place' => $place]) : $this->db->table('porch_cache')->eq('page_id', $page['id'])->eq('place', $place)->update($row);
            } catch (Throwable) { // somebody else kept it in the same moment
            }
        }

        return self::fresh($answer, $server);
    }

    private function post(array $page, string $base, string $path, array $server, callable $read): array
    {
        if ($path === '/hit') {
            $this->porchVisits->hit($page, $read(2000), $server);

            return ['status' => 204, 'headers' => ['Cache-Control' => 'no-store'], 'body' => ''];
        }
        try {
            $given = $this->porchKinds->answer($page, $this->request($page, $base, $path, 'POST', $server, [], static fn (): string => $read(self::BODY)));

            return $given === null ? self::nothing() : self::fresh($this->finish($page, $base, $path, ['private' => true] + $given), []);
        } catch (Throwable $e) {
            $this->logger->error('Porch: a form failed (' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')');

            return self::broken();
        }
    }

    /** What a kind gets to know. An answer to a GET may be shown to the next visitor, so it hears nothing about this one. */
    private function request(array $page, string $base, string $path, string $method, array $server, array $query, callable $body): array
    {
        return [
            'method' => $method, 'path' => $path, 'query' => $query, 'base' => $base, 'address' => $this->porchPages->address($page), 'body' => $body,
            'type' => $method === 'POST' ? (string) ($server['CONTENT_TYPE'] ?? '') : '', 'ip' => $method === 'POST' ? $this->porchVisits->ip($server) : '',
        ];
    }

    /** Pages every kind has. */
    private function own(array $page, string $base, string $path): ?array
    {
        return match ($path) {
            '/accent' => ['type' => 'text/css; charset=utf-8', 'body' => $page['accent'] === '' ? '' : ':root{--accent:' . $page['accent'] . '}', 'cache' => 300],
            '/privacy' => ['page' => ['title' => 'Privacy · ' . $page['title'], 'body' => $this->template->render('Porch:public/privacy', ['page' => $page, 'base' => $base, 'counts' => $this->porchVisits->state($page) === 'on'])], 'cache' => 300],
            default => null,
        };
    }

    /**
     * From what the kind gave to what goes out. It gives `body` with `type`, or `page` for the shared frame.
     *
     * @return array{status: int, headers: array<string, string>, body: string, cache: int}
     */
    private function finish(array $page, string $base, string $path, array $given): array
    {
        $body = isset($given['page']) ? $this->template->render('Porch:public/frame', $given['page'] + [
            'about' => '', 'css' => [], 'js' => [], 'feed' => null, 'foot' => '', 'count' => null, 'name' => $page['title'], 'base' => $base, 'dir' => preg_replace('~/porch/[^/]*\z~', '', $base),
            'accent' => $page['accent'], 'home' => $page['home'], 'counts' => $this->porchVisits->state($page) === 'on',
            'canonical' => rtrim($this->porchPages->address($page), '/') . ($path === '/' && !str_contains($this->porchPages->address($page), '/porch/') ? '/' : rtrim($path, '/')),
        ]) : (string) ($given['body'] ?? '');
        $private = (bool) ($given['private'] ?? false);
        $styles = implode('', array_map(static fn (string $css): string => " 'sha256-" . base64_encode(hash('sha256', $css, true)) . "'", $given['styles'] ?? []));

        return [
            'status' => (int) ($given['status'] ?? 200),
            'headers' => ['Content-Type' => isset($given['page']) ? 'text/html; charset=utf-8' : (string) ($given['type'] ?? 'text/plain; charset=utf-8'), 'Cache-Control' => $private ? 'no-store' : self::KEEP, 'ETag' => '"' . substr(hash('sha256', $body), 0, 24) . '"']
                + ($private || (int) $page['indexed'] === 0 ? ['X-Robots-Tag' => 'noindex'] : []) + ($given['headers'] ?? []) + self::always($styles),
            'body' => $body,
            'cache' => $private ? 0 : (int) ($given['cache'] ?? 0),
        ];
    }

    /** Leaves out what the visitor's browser already has. */
    private static function fresh(array $answer, array $server): array
    {
        unset($answer['cache']);
        if ($answer['status'] === 200 && ($answer['headers']['Cache-Control'] ?? '') !== 'no-store' && trim((string) ($server['HTTP_IF_NONE_MATCH'] ?? '')) === $answer['headers']['ETag']) {
            return ['status' => 304, 'body' => ''] + $answer;
        }

        return $answer;
    }

    /** Tells a proxy which domains need a certificate. The key is in the address, because Caddy and Traefik can't log in. */
    private function proxy(string $rest, array $query): array
    {
        [$what, $key] = explode('/', $rest, 2) + ['', ''];
        if (!hash_equals($this->porchSettings->key(), $key)) {
            return self::nothing();
        }
        if ($what === 'ask') {
            return is_string($query['domain'] ?? null) && in_array(Domains::plain($query['domain']), $this->porchDomains->shown(), true) ? self::plain(200, 'yes') : self::nothing();
        }
        if ($what !== 'traefik') {
            return self::nothing();
        }
        ['service' => $service, 'resolver' => $resolver, 'entry' => $entry] = $this->porchSettings->traefik();
        $routers = [];
        foreach ($service === '' ? [] : $this->porchDomains->shown(true) as $host) {
            $routers['porch-' . str_replace('.', '-', $host) . '-' . substr(md5($host), 0, 4)] = ['rule' => "Host(`$host`)", 'entryPoints' => [$entry], 'service' => $service, 'tls' => ['certResolver' => $resolver]];
        }

        return self::plain(200, (string) json_encode($routers === [] ? new \stdClass() : ['http' => ['routers' => $routers]], JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
    }

    /**
     * A form or a beacon from the page itself. Browsers say so themselves on HTTPS; otherwise scheme, name and port have
     * to be the same.
     */
    private function isOwnForm(array $server): bool
    {
        $site = (string) ($server['HTTP_SEC_FETCH_SITE'] ?? '');
        if ($site !== '') {
            return $site === 'same-origin';
        }
        $origin = self::origin((string) ($server['HTTP_ORIGIN'] ?? ''));
        // Another site can't add the forwarded header to a visitor's request, so it needs no trust here.
        $scheme = ($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !in_array($server['HTTPS'] ?? '', ['', 'off'], true) ? 'https' : $this->porchPages->scheme();

        return $origin !== null && ($origin === self::origin($scheme . '://' . ($server['HTTP_HOST'] ?? ''))
            || $origin === self::origin((string) preg_replace('~\A(\w+://[^/]*).*~s', '$1', $this->porchSettings->address())));
    }

    /** Scheme, name and port of an address that has nothing else, or null. */
    private static function origin(string $url): ?string
    {
        if (preg_match('~\A(https?)://([a-z0-9.-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?\z~i', $url, $part) !== 1) {
            return null;
        }
        $scheme = strtolower($part[1]);

        return $scheme . '://' . strtolower(rtrim($part[2], '.')) . ':' . (int) ($part[3] ?? ($scheme === 'https' ? 443 : 80));
    }

    public static function nothing(): array
    {
        return self::plain(404, 'There is no page here.');
    }

    public static function unclear(): array
    {
        return self::plain(400, 'This address is not written in a way that this server understands.');
    }

    public static function broken(): array
    {
        return self::plain(503, 'This page can\'t be shown right now. Try again in a minute.', ['Retry-After' => '30']);
    }

    private static function plain(int $status, string $text, array $headers = []): array
    {
        return ['status' => $status, 'headers' => $headers + ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'] + self::always(), 'body' => $text];
    }

    private static function always(string $styles = ''): array
    {
        return ['Content-Security-Policy' => sprintf(self::POLICY, $styles), 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'same-origin', 'X-Frame-Options' => 'DENY'];
    }
}
