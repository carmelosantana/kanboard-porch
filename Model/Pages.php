<?php

namespace Kanboard\Plugin\Porch\Model;

use Kanboard\Core\Base;
use PDO;
use PicoDb\Driver\Sqlite;

/** The pages themselves: whose they are, where they are, and what they are called. */
final class Pages extends Base
{
    public const TABLE = 'porch_pages';
    public const MOST = 10;
    public const TITLE = 80;
    public const INTRO = 400;
    /** Kanboard's own image can neither transliterate nor normalize. */
    private const PLAIN = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ý' => 'y', '&' => ' and '];

    /** @return array{id?: int, refused?: string} */
    public function add(int $project, string $kind, string $title, ?string $slug, int $user, int $now): array
    {
        $title = self::line($title);
        $wrong = $this->refusals(['title' => $title] + ($slug === null ? [] : ['slug' => $slug]));
        if ($wrong !== []) {
            return ['refused' => reset($wrong)];
        }
        if (!isset($this->porchKinds->all()[$kind])) {
            return ['refused' => e('There is no such kind of page.')];
        }

        return $this->db->transaction(function () use ($project, $kind, $title, $slug, $user, $now): array {
            // Holding the project keeps two at once from both being the tenth.
            $this->db->table('projects')->eq('id', $project)->update(['id' => $project]);
            if ($this->db->table(self::TABLE)->eq('project_id', $project)->count() >= self::MOST) {
                return ['refused' => e('A project can have %d public pages.', self::MOST)];
            }
            $id = (int) $this->db->table(self::TABLE)->persist([
                'project_id' => $project, 'kind' => $kind, 'slug' => $slug ?? $this->freeSlug($title), 'title' => $title, 'intro' => '', 'created_by' => $user, 'created_at' => $now,
            ]);

            return $id > 0 ? ['id' => $id] : ['refused' => e('That did not work. Try again.')];
        });
    }

    /** @param array<string, mixed> $values @return array<string, string> what is wrong, by field */
    public function refusals(array $values, int $id = 0): array
    {
        $all = [];
        foreach ($values as $name => $value) {
            $wrong = match ($name) {
                'title' => $value === '' || mb_strlen($value) > self::TITLE ? e('Give it a name of up to %d characters.', self::TITLE) : null,
                'intro' => mb_strlen($value) > self::INTRO ? e('Keep this under %d characters.', self::INTRO) : null,
                'slug' => match (true) {
                    preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $value) !== 1 => e('An address has small letters, digits and hyphens, such as sunroom-status.'),
                    $this->db->table(self::TABLE)->eq('slug', $value)->neq('id', $id)->exists() => e('Another page has this address.'),
                    default => null,
                },
                'home' => $value !== '' && !self::isWeb($value) ? e('Enter a web address such as https://example.com.') : null,
                'accent' => $value !== '' && preg_match('/\A#[0-9a-f]{6}\z/', $value) !== 1 ? e('Enter a colour such as #2f6f4f.') : null,
                default => null,
            };
            if ($wrong !== null) {
                $all[$name] = $wrong;
            }
        }

        return $all;
    }

    public function find(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    public function bySlug(string $slug): ?array
    {
        $page = $this->db->table(self::TABLE)->eq('slug', $slug)->findOne();

        return $page && $page['slug'] === $slug ? $page : null; // MySQL finds it in capitals too
    }

    /** @return list<array> */
    public function ofProject(int $project, ?string $kind = null): array
    {
        $query = $this->db->table(self::TABLE)->eq('project_id', $project)->asc('id');

        return ($kind === null ? $query : $query->eq('kind', $kind))->findAll();
    }

    public function update(int $id, array $values): void
    {
        $this->db->table(self::TABLE)->eq('id', $id)->update($values);
        $this->forget($id);
    }

    public function remove(int $id): void
    {
        $this->db->table(self::TABLE)->eq('id', $id)->remove();
        $this->forget($id);
    }

    /**
     * The page as it is now, held until the transaction ends. What somebody may change depends on whether it is published,
     * so look at it through here, and nobody publishes it in between. Only inside a transaction.
     */
    public function hold(int $id): ?array
    {
        $this->db->execute('UPDATE porch_pages SET kind = kind WHERE id = ?', [$id]); // on SQLite this holds everything
        $lock = $this->db->getDriver() instanceof Sqlite ? '' : ' FOR UPDATE';

        return $this->db->execute('SELECT * FROM porch_pages WHERE id = ?' . $lock, [$id])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Whether a visitor may open it: published, not taken down, and its project still open. */
    public function isLive(?array $page): bool
    {
        return $page !== null && $page['published_at'] !== null && $page['stopped_at'] === null
            && $this->db->table('projects')->eq('id', $page['project_id'])->eq('is_active', 1)->exists();
    }

    /** Drops what was kept of this page. A plugin calls it when the content changed. */
    public function forget(int $id): void
    {
        $this->db->table('porch_cache')->eq('page_id', $id)->remove();
    }

    /** Where a visitor finds the page, without a slash at the end unless it is the whole address. */
    public function address(array $page): string
    {
        $domain = $this->porchDomains->working((int) $page['id']);

        return $domain !== null ? $this->scheme() . '://' . $domain['host'] . '/' : $this->porchSettings->address() . '/porch/' . $page['slug'];
    }

    public function scheme(): string
    {
        return str_starts_with($this->porchSettings->address(), 'http://') ? 'http' : 'https';
    }

    /** One line without control characters. */
    public static function line(string $text): string
    {
        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $text));
    }

    public static function text(string $text): string
    {
        return trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r\n", "\n", $text)));
    }

    public static function isWeb(string $url): bool
    {
        return strlen($url) <= 500 && filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('~\Ahttps?://[^\s/@]+(?:/|\z|\?|#)~i', $url) === 1;
    }

    private function freeSlug(string $title): string
    {
        $slug = trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtr(mb_strtolower($title), self::PLAIN)), '-'), 0, 50), '-') ?: 'page';
        for ($try = $slug, $n = 2; $this->db->table(self::TABLE)->eq('slug', $try)->exists(); ++$n) {
            $try = $slug . '-' . $n;
        }

        return $try;
    }
}
