<?php

namespace Kanboard\Plugin\Porch\Model;

use Kanboard\Core\Base;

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
    /** How often a visit is written down. */
    private const SEEN = 3600;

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

    /** The newest domain that somebody has already reached the page at. */
    public function working(int $page): ?array
    {
        return $this->db->table(self::TABLE)->eq('page_id', $page)->notNull('held')->notNull('seen_at')->desc('proven_at')->desc('id')->findOne() ?: null;
    }

    /** Looks for our word in DNS. @return string proven, missing, other (somebody else's word is there) or silent (nobody answered) */
    public function check(array $domain, int $now): string
    {
        $found = ($this->porchDns)('_porch.' . $domain['host'], 'TXT');
        $answer = match (true) {
            $found === false => 'silent',
            in_array('porch=' . $domain['token'], array_map(trim(...), $found), true) => 'proven',
            array_any($found, static fn (string $text): bool => str_starts_with(trim($text), 'porch=')) => 'other',
            default => 'missing',
        };
        if ($domain['held'] !== null || $answer === 'proven') {
            $this->look($domain);
        }
        if ($answer !== 'proven' || $domain['held'] !== null) { // once proven it stays, until its next owner proves it
            $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['asked_at' => $now, 'found' => $answer]);

            return $answer;
        }
        $done = $this->db->transaction(function () use ($domain, $now): bool {
            $this->db->table(self::TABLE)->eq('held', $domain['host'])->neq('id', $domain['id'])->remove();

            return $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['held' => $domain['host'], 'proven_at' => $now, 'asked_at' => $now, 'found' => 'proven']);
        });

        return $done ? 'proven' : 'other'; // somebody else's word was found in the same moment
    }

    /** Whether the name leads to the same address as our own. Once it did, or a visitor came through, that stays. */
    private function look(array $domain): void
    {
        if ((int) $domain['points'] === 1) {
            return;
        }
        $target = $this->porchSettings->target();
        $ours = filter_var($target, FILTER_VALIDATE_IP) !== false ? [$target] : ($this->porchDns)($target, 'A');
        $theirs = ($this->porchDns)($domain['host'], 'A');
        if (is_array($ours) && is_array($theirs) && array_intersect($ours, $theirs) !== []) {
            $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['points' => 1]);
        }
    }

    /** Takes the page off the domain. A proven one stays ours, so it shows nothing instead of Kanboard's login. */
    public function remove(array $domain): void
    {
        $row = $this->db->table(self::TABLE)->eq('id', $domain['id']);
        $domain['held'] === null ? $row->remove() : $row->update(['page_id' => null]);
    }

    /** For an administrator: the host goes back to what it was before. */
    public function release(int $id): void
    {
        $this->db->table(self::TABLE)->eq('id', $id)->remove();
    }

    /** Somebody reached the page here, so the domain points to us. If it was over HTTPS, its certificate works too. */
    public function seen(array $domain, bool $safe, int $now): void
    {
        if ((int) $domain['points'] === 0) {
            $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['points' => 1]);
        }
        if ($safe && $now - (int) $domain['seen_at'] >= self::SEEN) {
            $this->db->table(self::TABLE)->eq('id', $domain['id'])->update(['seen_at' => $now]);
        }
    }

    /** Looks at the claims of the last week, so nobody has to come back and press a button. */
    public function round(int $deadline): array
    {
        $now = ($this->porchClock)();
        $ready = 0;
        foreach ($this->db->table(self::TABLE)->eq('points', 0)->notNull('page_id')->gt('created_at', $now - self::FRESH)->asc('asked_at')->limit(50)->findAll() as $domain) {
            if (($this->porchClock)() >= $deadline) {
                break;
            }
            if ($this->check($domain, $now) === 'proven' && $domain['held'] === null) {
                ++$ready;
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
            if ($this->porchPages->isLive($this->porchPages->find((int) $domain['page_id']))) {
                $hosts[] = $domain['held'];
            }
        }

        return $hosts;
    }

    /** The host as we keep it: small letters, no port, no dot at the end, and other scripts in their DNS form. */
    public static function plain(string $host): string
    {
        $host = rtrim((string) preg_replace('/:\d*\z/', '', mb_strtolower(trim($host))), '.');
        if ($host !== '' && preg_match('/[^\x20-\x7e]/', $host) === 1) {
            $host = function_exists('idn_to_ascii') ? (string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : '';
        }

        return $host;
    }

    public static function isName(string $host): bool
    {
        return strlen($host) <= 246 // `_porch.` has to fit in front
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?=[a-z0-9-]*[a-z])[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])\z/', $host) === 1;
    }
}
