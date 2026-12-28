<?php

namespace Kanboard\Plugin\Porch\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use Throwable;

/** Everything a person or an agent can ask for, with the check on who is asking. The page, the API and the MCP tools all come through here. */
final class Actions extends Base
{
    private const CHANGES = ['title' => 'string', 'intro' => 'string', 'slug' => 'string', 'home' => 'string', 'accent' => 'string', 'indexed' => 'bool', 'counts' => 'bool'];

    public function pages(mixed $project): array
    {
        $id = $this->porchAccess->need('read', $project);

        return ['pages' => array_map($this->view(...), $this->porchPages->ofProject($id)), 'kinds' => array_map(static fn (array $k): array => ['kind' => $k['kind'], 'title' => $k['title'], 'about' => $k['about'] ?? ''], array_values($this->porchKinds->all()))];
    }

    public function page(mixed $id): array
    {
        return ['page' => $this->view($this->porchAccess->page('read', $id))];
    }

    public function create(mixed $project, mixed $kind, mixed $title, mixed $slug = null): array
    {
        $project = $this->porchAccess->need('draft', $project);
        $made = $this->porchPages->add($project, self::string($kind, 'kind'), self::string($title, 'title'), $slug === null || $slug === '' ? null : self::string($slug, 'slug'), $this->porchAccess->userId(), $this->now());

        return $this->told($this->done($made), 'created');
    }

    /** @param mixed $changes any of title, intro, slug, home, accent, indexed and counts */
    public function update(mixed $id, mixed $changes): array
    {
        $this->porchAccess->page('draft', $id);
        $clean = $this->clean($changes);
        $page = $this->held($id, function (array $page) use ($clean): array {
            $wrong = $this->porchPages->refusals($clean, (int) $page['id']);
            if ($wrong !== []) {
                throw new InvalidArgumentException(implode(' ', $wrong));
            }
            $this->porchPages->update((int) $page['id'], $clean);

            return $page;
        });

        return $this->told((int) $page['id'], ($clean['slug'] ?? $page['slug']) !== $page['slug'] ? 'moved' : 'updated');
    }

    /** Runs $work with the page as it is now, if this may still be done to it. Somebody may have published it meanwhile. */
    private function held(mixed $id, callable $work): array
    {
        $this->db->startTransaction();
        try {
            $this->porchPages->hold(is_numeric($id) ? (int) $id : 0);
            $page = $work($this->porchAccess->page('draft', $id));
            $this->db->closeTransaction();

            return $page;
        } catch (Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }
    }

    /** The changes as they are saved. @return array<string, string|int> */
    public function clean(mixed $changes): array
    {
        $clean = is_array($changes) ? array_filter($changes, static fn (mixed $v): bool => $v !== null) : [];
        if ($clean === [] || array_diff_key($clean, self::CHANGES) !== []) {
            throw new InvalidArgumentException('Send any of ' . implode(', ', array_keys(self::CHANGES)) . '.');
        }
        foreach ($clean as $name => $value) {
            $clean[$name] = match (true) {
                self::CHANGES[$name] === 'bool' => (int) filter_var($value, FILTER_VALIDATE_BOOLEAN),
                $name === 'intro' => Pages::text(self::string($value, $name)),
                $name === 'title' => Pages::line(self::string($value, $name)),
                default => trim($name === 'accent' ? strtolower(self::string($value, $name)) : self::string($value, $name)),
            };
        }

        return $clean;
    }

    public function publish(mixed $id): array
    {
        $page = $this->porchAccess->page('show', $id);
        $wrong = match (true) {
            $page['stopped_at'] !== null => e('An administrator took this page down.'),
            $this->porchSettings->address() === '' => e('An administrator has to set the application URL in Kanboard\'s settings first.'),
            default => $this->porchKinds->refusal($page),
        };
        if ($wrong !== null) {
            throw new InvalidArgumentException($wrong);
        }
        if ($page['published_at'] === null) {
            $this->porchPages->update((int) $page['id'], ['published_at' => $this->now()]);
        }

        return $this->told((int) $page['id'], 'published');
    }

    public function unpublish(mixed $id): array
    {
        $page = $this->porchAccess->page('show', $id);
        $this->porchPages->update((int) $page['id'], ['published_at' => null]);

        return $this->told((int) $page['id'], 'unpublished');
    }

    public function remove(mixed $id): array
    {
        $page = $this->held($id, function (array $page): array {
            foreach ($this->porchDomains->ofPage((int) $page['id']) as $domain) {
                $this->porchDomains->remove($domain);
            }
            $this->porchPages->remove((int) $page['id']);

            return $page;
        });
        $this->porchVisits->stop($page);
        $this->porchKinds->tell($page, 'removed');

        return ['removed' => (int) $page['id']];
    }

    public function addDomain(mixed $id, mixed $host): array
    {
        $page = $this->porchAccess->page('show', $id);

        return $this->domain($this->done($this->porchDomains->add($page, self::string($host, 'host'), $this->porchAccess->userId(), $this->now())));
    }

    /** Looks into DNS right now. */
    public function checkDomain(mixed $id): array
    {
        [$domain, $page] = $this->porchAccess->domain('show', $id);
        $seen = $this->porchDomains->check($domain, $this->now());
        if ($seen['found'] === 'gone') {
            $this->porchAccess->domain('show', $id); // refuses it like any other that isn't there
        }
        if ($seen['moved']) {
            $this->told((int) $page['id'], 'moved');
        }

        return $this->domain((int) $domain['id']);
    }

    /** @param mixed $of the page the caller believes it is on, where they said so */
    public function removeDomain(mixed $id, mixed $of = null): array
    {
        [$domain, $page] = $this->porchAccess->domain('show', $id);
        if ($of !== null && (int) $of !== (int) $page['id']) {
            throw new InvalidArgumentException(e('That domain is not on this page.'));
        }
        $this->porchDomains->remove($domain);

        return ['removed' => (int) $domain['id']] + $this->told((int) $page['id'], 'moved');
    }

    /** After a change: visits follow the page, its plugin hears of it, and nothing old is shown. */
    private function told(int $id, string $what): array
    {
        $page = $this->porchPages->find($id);
        if ($page['published_at'] === null) {
            $this->porchVisits->stop($page);
        } else {
            $this->porchVisits->follow($page);
        }
        $this->porchPages->forget($id);
        $page = $this->porchPages->find($id);
        $this->porchKinds->tell($page, $what);

        return ['page' => $this->view($page)];
    }

    private function domain(int $id): array
    {
        return ['domain' => $this->domainView($this->porchDomains->find($id))];
    }

    private function view(array $p): array
    {
        return [
            'id' => (int) $p['id'], 'project_id' => (int) $p['project_id'], 'kind' => $p['kind'], 'title' => $p['title'], 'intro' => $p['intro'], 'slug' => $p['slug'], 'home' => $p['home'], 'accent' => $p['accent'],
            'state' => $p['stopped_at'] !== null ? 'stopped' : ($p['published_at'] === null ? 'draft' : 'live'), 'published_at' => self::time($p['published_at']), 'address' => $this->porchPages->address($p),
            'indexed' => (bool) $p['indexed'], 'counts' => (bool) $p['counts'], 'visits' => $this->porchVisits->state($p), 'domains' => array_map($this->domainView(...), $this->porchDomains->ofPage((int) $p['id'])),
        ];
    }

    /** The two DNS records are what a person has to enter, so they come with every answer. */
    private function domainView(array $d): array
    {
        $target = $this->porchSettings->target();

        return [
            'id' => (int) $d['id'], 'host' => $d['host'], 'state' => $d['held'] === null ? 'waiting' : ($d['seen_at'] === null ? 'proven' : 'works'), 'found' => $d['found'], 'points' => (bool) $d['points'],
            'asked_at' => self::time($d['asked_at']), 'works_since' => self::time($d['seen_at']),
            'proof' => ['type' => 'TXT', 'name' => '_porch.' . $d['host'], 'value' => 'porch=' . $d['token']],
            'point' => ['type' => match (true) {
                filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false => 'A',
                filter_var($target, FILTER_VALIDATE_IP) !== false => 'AAAA',
                default => 'CNAME',
            }, 'name' => $d['host'], 'value' => $target],
        ];
    }

    /** @param array{id?: int, refused?: string} $made */
    private function done(array $made): int
    {
        return $made['id'] ?? throw new InvalidArgumentException($made['refused'] ?? '');
    }

    private static function string(mixed $value, string $name): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || strlen($value) > 5000) {
            throw new InvalidArgumentException($name . ' is a text.');
        }

        return $value;
    }

    private static function time(mixed $at): ?string
    {
        return $at === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $at);
    }

    private function now(): int
    {
        return ($this->porchClock)();
    }
}
