# Porch

Public pages for your Kanboard projects, on your own domain. A visitor needs no login, gets no cookie and never meets
Kanboard. Porch looks after the address, the domain, the certificate, the visits and the switch. **What is on a page comes
from another plugin**: [Lookout](https://github.com/carmelosantana/kanboard-lookout) has one for uptime.

Buildless. PHP 8.4 or newer, Kanboard 1.2.55 or newer, SQLite, MariaDB or Postgres.

| Works with | For |
|---|---|
| Harbor (needed) | the managers' pages |
| Lookout | uptime pages |
| Footfall | counting visits, without anyone setting it up |
| Foreman | noticing by itself when a domain is ready |
| McpServer | agents |

## For project managers

Project menu → **Public pages** → *Make a draft*. Nobody outside can open a draft. *Publish* shows it at
`https://your-kanboard/porch/<address>`.

**Your own domain.** Enter it on the page, then enter two records where the domain is managed:

| Type | Name | Value | Says |
|---|---|---|---|
| `TXT` | `_porch.status.example.com` | `porch=…` | the domain is yours |
| `CNAME` | `status.example.com` | your Kanboard's host | where it leads |

A domain without a prefix (`example.com`) can't have a `CNAME`. Ask the administrator to enter an IP address, then the
page asks for an `A` record. A page can have three domains, so you can move from one to another without a gap.

Once both records are there, Porch asks the domain from outside, over HTTPS, whether it leads to this server. If it does,
the domain becomes the page's address. A visit can't stand in for that, because anyone can name any host in a request.

Adding a domain changes nothing until the `TXT` record is there. After that the host belongs to the page: it never shows
Kanboard, and once the page is removed it shows nothing, until an administrator gives it back. If the domain changes hands,
its next owner proves it with their own record.

## For administrators

Settings → **Public pages**: close all pages at once, take one down, keep publishing for people, say where domains point.

**Certificates.** Your proxy has to send every custom domain to Kanboard and get a certificate for it. Set that up once.

*Caddy* asks Porch before it gets one:

```caddyfile
{
    on_demand_tls {
        ask https://kanboard.example/porch/-/ask/<key>
    }
}
https:// {
    tls {
        on_demand
    }
    reverse_proxy kanboard:80
}
```

*Traefik* reads the list of domains. Enter the service, resolver and entry point in the settings, then add this to
Traefik's static configuration and restart it:

```yaml
providers:
  http:
    endpoint: "https://kanboard.example/porch/-/traefik/<key>"
    pollInterval: "60s"
```

Traefik hears of a domain only once it points here, because Let's Encrypt locks a server out after a few failures.

Both addresses with their key are in the settings. *Dokploy* uses Traefik: do the same in its Traefik settings, or add each
domain to the application by hand.

**Asking a domain.** Porch opens `/porch/-/here/<question>` on a proven domain, on ports 443 and 80, at public
addresses or the ones "Where domains point" leads to. The question is new each time and only this server knows the
answer. The right one means that requests for the domain get here, directly or passed on by whoever runs it. So this
server has to reach its own public address. If it can't, the page still opens on the domain, but keeps its first address
in links and feeds.

**A visitor meets Porch alone.** Porch answers and ends every request for a proven domain, and for `/porch/…` on Kanboard's
own address, while Kanboard is still loading plugins. So on such a domain another plugin's own addresses and `jsonrpc.php`
don't exist, whichever plugin comes first, and a page can't find out who asked for it. Plugins
that load after Porch see a visit to Kanboard's start page instead of the visitor, and what they say while they load is
thrown away. What stays out of its reach is a plugin that handles requests inside its own `initialize()`: if it loads
*before* Porch, it can answer in Porch's place, and if it loads after, it can still act on a request that it reads behind
PHP's variables. Porch throws away what it says then, and what it adds when the request ends, unless it sets out to get
around that. A plugin that has addresses of its own should answer from the router instead, as Kanboard does.

This holds when a request ends early too, also through a fatal error: the visitor gets "This page can't be shown right now".
Two rare cases are left. A plugin that sets headers inside `initialize()` and then runs out of memory there sends them. And
when a fatal error happens inside an output buffer that a plugin opened itself, a plugin that loaded before Porch can add
headers as the request ends.

For this Porch turns on PHP's `display_errors` while it makes a page, and puts its own text in place of the error. If the
server forbids that, for example with `php_admin_flag[display_errors] = off` in a PHP-FPM pool, no public page is shown, and
Settings → **Public pages** says so. Use `php_flag[display_errors] = off` instead. Kanboard's own image needs no change.

Porch sends its pages past PHP's own output buffers, so `zlib.output_compression` does nothing for them. Let the web server or
the proxy compress them.

**A host of another plugin.** Some plugins have a host of their own that an administrator sets, such as Stowage's for
files. They tell Porch through the hook `porch:hosts`. Porch refuses that name and every name below it as a page's domain,
and if a page had it before, the administrator's choice wins. Porch writes down whose host it is and looks again at each
visit. The first visit after a change can get "try again in a minute" once.

**Set the application URL** in Kanboard's settings. That host always stays Kanboard's, whatever anyone claims.

**When this server is down**, a proxy or CDN in front of it may show the last copy for a day (`stale-if-error`), if it
supports that. Cloudflare doesn't do it for a server that is gone. A kind of page can also offer a copy for another host.
Lookout does, with an example for Cloudflare.
If only the plugin behind a page is gone, Porch says 404, so a proxy stops showing its copy within a minute and a half.

Kanboard's own `robots.txt` asks search engines to stay away, and it is served on every domain. To be found, let your proxy
answer `/robots.txt` on the page's domain.

## API and MCP

Everything a manager can do in the page works through JSON-RPC and MCP with the same rights. An administrator can limit
agents to drafts.

| JSON-RPC | MCP tool and action |
|---|---|
| `getPorchPages`, `getPorchPage` | `porch_read`: list, get |
| `createPorchPage`, `updatePorchPage` | `porch_pages`: create, update |
| `publishPorchPage`, `unpublishPorchPage` | `porch_publish`: publish, unpublish |
| `addPorchDomain`, `checkPorchDomain` | `porch_domains`: add, check |
| `removePorchPage`, `removePorchDomain` | `porch_removal`: remove, remove_domain |

`porch_publish` and `porch_removal` want the page's id a second time as a confirmation.

## For plugins: a kind of page

Register it in `initialize()`. Without Porch nobody calls the hook, so nothing else is needed.

```php
$this->hook->on('porch:kinds', fn (): array => [[
    'kind' => 'uptime',              // kept in the database, so never change it
    'plugin' => 'Lookout',           // the plugin's folder. If it did not load, its pages say "not right now"
    'title' => t('Uptime'),
    'about' => t('What works and what does not.'),
    'answer' => fn (array $page, array $request): ?array => …,
    'ready' => fn (array $page): ?string => …,      // optional: why it can't be published yet
    'query' => ['/report' => ['about']], // optional: what a visitor may add to an address, by path
    'setup' => fn (array $page): string => …,       // optional: where its content is chosen
    'changed' => fn (array $page, string $what) => …, // optional: created, updated, published, unpublished, moved, removed
]]);
```

A plugin with a host of its own says so, and answers for it inside `initialize()`. Before it saves such a host, it asks
`$this->container['porchDomains']->within($host)` for domains that pages have there already, and calls `learn()` afterwards:

```php
$this->hook->on('porch:hosts', fn (): array => [['host' => 's3.example.com', 'plugin' => 'Stowage']]); // and all names below it
```

`answer` gets the row of the page and what a visitor asked for: `method` (`GET` or `POST`), `path` (`/`, `/history`),
`query` (only the names listed for that path), `base` (put it in front of every link), `address` (the whole public address),
and for a `POST` also `body()`, `type` and `ip`. There is **no session and no user**: don't use anything that asks who is signed in. It returns `null` for "not
found", or:

| Key | |
|---|---|
| `page` | for the shared frame: `title`, `body` (HTML), and optional `about`, `css`, `js` (paths of files), `feed`, `foot`, `count` (the path to count; leave it out where the address is a secret) |
| `body`, `type` | instead of `page`: anything else, such as JSON or a feed |
| `status`, `headers` | optional |
| `cache` | seconds the answer may be shown to others. An answer to a listed `query` is never kept here. Call `$this->porchPages->forget($id)` when people change something |
| `private` | `true` for one visitor's own answer: never kept, never listed |
| `styles` | inline styles the answer contains, so the policy lets exactly those through |

The policy allows only files from the same host, so inline scripts, inline styles and outside requests do nothing. A `POST`
arrives only from the page itself. `/hit`, `/privacy` and `/accent` belong to Porch.

## Tests

`testing/run-plugin-tests.sh Porch` in the plugin harness.
