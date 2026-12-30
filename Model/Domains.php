<?php

namespace Kanboard\Plugin\Porch\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Porch\Net\Probe;

/**
 * People's own domains. A claim is only a row until its owner has put our word into DNS. From then on `held` names the
 * host, one row for each, and every request for it ends here: with the page, or with "nothing here" once the page is
 * gone. It never falls back to Kanboard by itself.
 */
final class Domains extends Base
{
    public const TABLE = 'porch_domains';
    public const MOST = 3;
    /** A claim is looked at by itself this long. */
    private const FRESH = 7 * 86400;
    /**
     * Where a held host shows that it leads here. A new question comes after it. Not below /.well-known, because the web
     * server in Kanboard's image refuses paths with a dot in front.
     */
    public const PROOF = '/porch/-/here/';

    /** @return array{id?: int, refused?: string} */
    public function add(array $page, string $typed, int $user, int $now): array
    {
        $host = self::plain($typed);
        $home = $this->porchSettings->home();
        if ($home === '') {
            return ['refused' => e('An administrator has to set the application URL in Kanboard\'s settings first.')];
        }
        if ($host === '' && trim($typed) !== '' && !function_exists('idn_to_ascii')) {
            return ['refused' => e('Enter the domain in its DNS form, which starts with xn--. This server can\'t translate it.')];
        }
        $this->learn();
        if ($this->owner($host) !== null) {
            return ['refused' => e('That domain already belongs to %s on this server.', $this->owner($host))];
        }
        if (!self::isName($host) || $host === $home || str_contains($typed, ':')) {
            return ['refused' => $host === $home ? e('This is Kanboard\'s own address.') : e('Enter a domain such as status.example.com, without https:// or a slash.')];
        }
        $mine = $this->ofPage((int) $page['id']);
        if (in_array($host, array_column($mine, 'host'), true)) {
            return ['refused' => e('This page already has that domain.')];
        }
        if (count($mine) >= self::MOST) {
            return ['refused' => e('A page can have %d domains.', self::MOST)];
        }

        return ['id' => (int) $this->db->table(self::TABLE)->persist([
            'project_id' => $page['project_id'], 'page_id' => $page['id'], 'host' => $host, 'token' => bin2hex(random_bytes(16)), 'created_by' => $user, 'created_at' => $now,
        ])];
    }

    public function find(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    /** @return list<array> */
    public function ofPage(int $page): array
    {
        return $this->db->table(self::TABLE)->eq('page_id', $page)->asc('id')->findAll();
    }

    /** Who answers for this host: a row, or null for Kanboard itself. */
    public function holder(string $host): ?array
    {
        return $host === '' || $host === $this->porchSettings->home() ? null : ($this->db->table(self::TABLE)->eq('held', $host)->findOne() ?: null);
    }

    /**
     * Another plugin may have a host of its own, such as Stowage's for files, chosen by an administrator. That choice
     * comes before a manager's claim. It is written down, because a request may arrive before that plugin is loaded.
     */
    public function learn(): void
    {
        $hosts = [];
        foreach ($this->hook->getListeners('porch:hosts') as $listener) {
            foreach (is_callable($listener) ? (array) $listener() : [] as $said) {
                $host = self::plain((string) ($said['host'] ?? ''));
                if ($host !== '' && preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/', (string) ($said['plugin'] ?? '')) === 1) {
                    $hosts[$host] = $said['plugin'];
                }
            }
        }
        $this->porchSettings->lend($hosts);
    }

    /** The plugin that has this host or one above it, or null. */
    public function owner(string $host): ?string
    {
        foreach ($this->porchSettings->lent() as $theirs => $plugin) {
            if ($host === (string) $theirs || str_ends_with($host, '.' . $theirs)) {
                return $plugin;
            }
        }

        return null;
    }

    /** For a plugin whose administrator wants a host: the proven domains that are this host or below it. @return list<string> */
    public function within(string $host): array
    {
        $host = self::plain($host);

        return array_values(array_filter($this->db->table(self::TABLE)->notNull('held')->findAllByColumn('held'), static fn (string $held): bool => $held === $host || str_ends_with($held, '.' . $host)));
    }

    /** The newest domain that the page can be opened at. */
    public function working(int $page): ?array
    {
        return array_find($this->db->table(self::TABLE)->eq('page_id', $page)->notNull('held')->notNull('seen_at')->desc('proven_at')->desc('id')->findAll(), fn (array $domain): bool => $this->owner($domain['held']) === null);
    }

    /**
     * Looks for our word in DNS, and once the domain is proven, whether it leads here.
     *
     * @return array{found: string, moved: bool} found: taken (another plugin has that host), proven, missing, other (somebody else's word is there), silent
     *         (nobody answered) or gone (the claim was removed meanwhile); moved: whether the page has a new address
     */
    public function check(array $domain, int $now): array
    {
        $this->learn();
        if ($this->owner($domain['host']) !== null) {
            $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['asked_at' => $now, 'found' => 'taken']);

            return ['found' => 'taken', 'moved' => false];
        }
        $found = ($this->porchDns)('_porch.' . $domain['host'], 'TXT');
        $answer = match (true) {
            $found === false => 'silent',
            in_array('porch=' . $domain['token'], array_map(trim(...), $found), true) => 'proven',
            array_any($found, static fn (string $text): bool => str_starts_with(trim($text), 'porch=')) => 'other',
            default => 'missing',
        };
        $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['asked_at' => $now, 'found' => $answer]);
        if ($domain['held'] === null && $answer === 'proven' && !$this->take($domain, $now)) {
            return ['found' => $this->find((int) $domain['id']) === null ? 'gone' : 'other', 'moved' => false];
        }
        $row = $this->find((int) $domain['id']);
        if ($row === null || $row['held'] === null || $row['page_id'] === null) { // once proven it stays, until its next owner proves it
            return ['found' => $row === null ? 'gone' : $answer, 'moved' => false];
        }
        $works = $row['seen_at'] === null && $this->reach($row, $now);

        return ['found' => $answer, 'moved' => $works || $domain['held'] === null];
    }

    /**
     * Hands the host to this claim. DNS took its time, so the claim is read again, and only once its row is locked by
     * writing to it. The holder before goes last, in the same step: the host is never without one.
     */
    private function take(array $domain, int $now): bool
    {
        return $this->db->transaction(function () use ($domain, $now): bool {
            $mine = fn () => $this->db->table(self::TABLE)->eq('id', $domain['id']);
            $mine()->update(['proven_at' => $now]);
            $row = $mine()->findOne();
            if (!$row || $row['page_id'] === null || $row['held'] !== null) {
                return (bool) $row && $row['held'] !== null;
            }
            $this->db->table(self::TABLE)->eq('held', $row['host'])->neq('id', $row['id'])->remove();

            return $mine()->update(['held' => $row['host']]);
        });
    }

    /**
     * Looks where the domain leads, by asking it for something only this server knows. What a visitor sends proves
     * nothing, because anyone can write any host into a request. Once it was found, that stays.
     *
     * @return bool whether the page can be opened there now
     */
    private function reach(array $domain, int $now): bool
    {
        $target = $this->porchSettings->target();
        $ours = filter_var($target, FILTER_VALIDATE_IP) !== false ? [$target] : (($this->porchDns)($target, 'A') ?: []);
        $theirs = ($this->porchDns)($domain['host'], 'A') ?: [];
        $scheme = $this->porchPages->scheme();
        $works = $this->isUs($scheme, $domain['host'], $theirs, $ours);
        // Behind a CDN the addresses differ, and there may be no certificate before the proxy has heard of the domain.
        $points = $works || (int) $domain['points'] === 1 || array_intersect($ours, $theirs) !== [] || $scheme === 'https' && $this->isUs('http', $domain['host'], $theirs, $ours);
        if ($points) {
            $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['points' => 1] + ($works ? ['seen_at' => $now] : []));
        }

        return $works;
    }

    private function isUs(string $scheme, string $host, array $theirs, array $ours): bool
    {
        $asked = bin2hex(random_bytes(16));

        return $theirs !== [] && array_all($theirs, static fn (string $ip): bool => in_array($ip, $ours, true) || Probe::isPublic($ip))
            && hash_equals($this->proof($host, $asked), trim((string) ($this->porchProbe)($scheme . '://' . $host . self::PROOF . $asked, $theirs)));
    }

    /** What this server alone can answer to that question on that host. */
    public function proof(string $host, string $asked): string
    {
        return hash_hmac('sha256', 'porch-proof ' . $host . ' ' . $asked, $this->porchSettings->key());
    }

    /** Takes the page off the domain. A proven one stays ours, so it shows nothing instead of Kanboard's login. */
    public function remove(array $domain): void
    {
        // The row may have been proven since it was read, so the database decides which of the two it is.
        $this->db->table(self::TABLE)->eq('id', $domain['id'])->isNull('held')->remove();
        $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['page_id' => null]);
    }

    /** For an administrator: the host goes back to what it was before. */
    public function release(int $id): void
    {
        $this->db->table(self::TABLE)->eq('id', $id)->remove();
    }

    /** Looks at what was claimed or proven in the last week and does not work yet, so nobody has to come back and press a button. */
    public function round(int $deadline): array
    {
        $now = ($this->porchClock)();
        $ready = 0;
        foreach ($this->db->table(self::TABLE)->isNull('seen_at')->notNull('page_id')->beginOr()->gt('created_at', $now - self::FRESH)->gt('proven_at', $now - self::FRESH)->closeOr()->asc('asked_at')->limit(50)->findAll() as $domain) {
            if (($this->porchClock)() >= $deadline) {
                break;
            }
            if ($this->check($domain, $now)['moved']) {
                $ready += (int) ($domain['held'] === null);
                $page = $this->porchPages->find((int) $domain['page_id']);
                if ($page !== null) {
                    $this->porchPages->forget((int) $page['id']);
                    $this->porchVisits->follow($page);
                    $this->porchKinds->tell($page, 'moved');
                }
            }
        }

        return ['status' => 'done', 'summary' => $ready === 1 ? e('1 domain is ready.') : ($ready > 1 ? e('%d domains are ready.', $ready) : '')];
    }

    /**
     * Every host that shows a page right now. Traefik gets a certificate for each name it hears, and too many failures
     * lock everybody out for an hour, so it only hears of those that point here.
     *
     * @return list<string>
     */
    public function shown(bool $pointing = false): array
    {
        $hosts = [];
        foreach ($this->db->table(self::TABLE)->gte('points', (int) $pointing)->notNull('held')->notNull('page_id')->asc('id')->findAll() as $domain) {
            if ($this->owner($domain['held']) === null && $this->porchPages->isLive($this->porchPages->find((int) $domain['page_id']))) {
                $hosts[] = $domain['held'];
            }
        }

        return $hosts;
    }

    /** The host as we keep it: small letters, no port, no dot at the end, and other scripts in their DNS form. */
    public static function plain(string $host): string
    {
        $host = (string) preg_replace('/:\d*\z/', '', mb_strtolower(trim($host)));
        if ($host !== '' && preg_match('/[^\x20-\x7e]/', $host) === 1) {
            $host = function_exists('idn_to_ascii') ? (string) idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : '';
        }

        return rtrim($host, '.'); // last, because other scripts have dots of their own
    }

    /** Whether a request can come for this, as plain() gives it: a name or an address, and nothing around it. */
    public static function isHost(string $host): bool
    {
        return preg_match('/\A(?:[a-z0-9_-]+(?:\.[a-z0-9_-]+)*|\[[0-9a-f:.]+\])\z/', $host) === 1;
    }

    public static function isName(string $host): bool
    {
        return strlen($host) <= 246 // `_porch.` has to fit in front
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?=[a-z0-9-]*[a-z])[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])\z/', $host) === 1;
    }
}
