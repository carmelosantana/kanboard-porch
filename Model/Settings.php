<?php

namespace Kanboard\Plugin\Porch\Model;

use Kanboard\Core\Base;

/** What an administrator chose for the whole server. Read past Kanboard's cache, because one request may save and read. */
final class Settings extends Base
{
    /** `address` is the Kanboard itself, such as https://kb.example/kanboard, without a slash at the end. */
    public function address(): string
    {
        return rtrim($this->read('application_url'), '/');
    }

    /** The host that always stays Kanboard's own, or an empty string. */
    public function home(): string
    {
        return Domains::plain((string) parse_url($this->address(), PHP_URL_HOST));
    }

    /** Whether public pages are shown at all. */
    public function isOpen(): bool
    {
        return $this->read('porch_closed') !== '1';
    }

    /** `all`: an agent may do what its role allows. `draft`: it may prepare pages that nobody can open yet. */
    public function agents(): string
    {
        return $this->read('porch_agents') === 'draft' ? 'draft' : 'all';
    }

    /** Where a domain has to point: a name or an address. */
    public function target(): string
    {
        return $this->read('porch_target') ?: $this->home();
    }

    /** Hosts that an administrator gave to another plugin, with all names below them. @return array<string, string> host => plugin */
    public function lent(): array
    {
        return array_filter((array) json_decode($this->read('porch_lent'), true), is_string(...));
    }

    /** @param array<string, string> $hosts */
    public function lend(array $hosts): void
    {
        ksort($hosts);
        if ($hosts !== $this->lent()) {
            $this->configModel->save(['porch_lent' => json_encode($hosts, JSON_THROW_ON_ERROR)]);
        }
    }

    /** What a proxy sends to learn the domains. Made on first use. */
    public function key(): string
    {
        $key = $this->read('porch_key');
        if ($key === '') {
            $key = bin2hex(random_bytes(20));
            $this->configModel->save(['porch_key' => $key]);
        }

        return $key;
    }

    /** @return array{service: string, resolver: string, entry: string} */
    public function traefik(): array
    {
        return [
            'service' => $this->read('porch_traefik_service'),
            'resolver' => $this->read('porch_traefik_resolver') ?: 'letsencrypt',
            'entry' => $this->read('porch_traefik_entry') ?: 'websecure',
        ];
    }

    /** Saves the administrator's form, or says by field what is wrong and saves nothing. @return array<string, string> */
    public function save(array $typed): array
    {
        $wrong = $clean = [];
        $target = Domains::plain((string) ($typed['target'] ?? ''));
        if ($target !== '' && !Domains::isName($target) && filter_var($target, FILTER_VALIDATE_IP) === false) {
            $wrong['target'] = e('Enter a name such as pages.example.com, or an IP address.');
        }
        $clean['porch_target'] = $target;
        foreach (['service' => 'kanboard@docker', 'resolver' => 'letsencrypt', 'entry' => 'websecure'] as $name => $example) {
            $value = trim((string) ($typed[$name] ?? ''));
            if ($value !== '' && preg_match('/\A[A-Za-z0-9_.@-]{1,100}\z/', $value) !== 1) {
                $wrong[$name] = e('Enter a name such as %s.', $example);
            }
            $clean['porch_traefik_' . $name] = $value;
        }
        if ($wrong === []) {
            $this->configModel->save($clean + ['porch_closed' => ($typed['open'] ?? '') === '1' ? 0 : 1, 'porch_agents' => ($typed['agents'] ?? '') === '1' ? 'all' : 'draft']);
        }

        return $wrong;
    }

    private function read(string $option): string
    {
        return (string) $this->db->table('settings')->eq('option', $option)->findOneColumn('value');
    }
}
