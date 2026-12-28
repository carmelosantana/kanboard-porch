<?php

namespace Kanboard\Plugin\Porch\Test;

use InvalidArgumentException;

require_once __DIR__ . '/PorchTestCase.php';

final class DomainsTest extends PorchTestCase
{
    public function testADomainShowsThePageOnceItsOwnerProvesIt(): void
    {
        $id = $this->live($this->managed());
        $domain = $this->container['porchActions']->addDomain($id, ' Status.Sunroom.example. ')['domain'];
        $this->assertSame(['status.sunroom.example', 'waiting', '_porch.status.sunroom.example', 'TXT'], [$domain['host'], $domain['state'], $domain['proof']['name'], $domain['proof']['type']]);
        $this->assertMatchesRegularExpression('/\Aporch=[0-9a-f]{32}\z/', $domain['proof']['value']);
        $this->assertSame(['type' => 'CNAME', 'name' => 'status.sunroom.example', 'value' => 'kb.example'], $domain['point']);
        $this->assertNull($this->visit('https://status.sunroom.example/'), 'a claim alone changes nothing');

        $this->assertSame(['waiting', 'missing'], $this->state($domain['id']));
        $this->dns['_porch.status.sunroom.example'] = false;
        $this->assertSame(['waiting', 'silent'], $this->state($domain['id']));
        $this->dns['_porch.status.sunroom.example'] = ['v=spf1 -all', 'porch=' . str_repeat('0', 32)];
        $this->assertSame(['waiting', 'other'], $this->state($domain['id']));
        $this->dns['_porch.status.sunroom.example'][] = $domain['proof']['value'];
        $this->assertSame(['proven', 'proven'], $this->state($domain['id']));

        $this->assertSame('https://kb.example/porch/sunroom', $this->address($id), 'nobody has reached it there yet');
        $this->visit('http://status.sunroom.example/');
        $this->assertSame('https://kb.example/porch/sunroom', $this->address($id), 'and without a certificate it does not count');
        $this->asked = [];
        $this->container['porchPages']->forget($id);
        $this->assertSame('All good.', $this->visit('https://status.sunroom.example/')['body']);
        $this->assertSame(['works', 'https://status.sunroom.example/'], [$this->container['porchActions']->page($id)['page']['domains'][0]['state'], $this->address($id)]);
        $this->assertSame('All good.', $this->visit('https://kb.example/porch/sunroom')['body'], 'the first address stays');
        $this->assertSame([['sunroom', '/', ''], ['sunroom', '/', '/porch/sunroom']], $this->asked);
    }

    public function testOnAProvenDomainNothingOfKanboardIsEverShown(): void
    {
        $id = $this->live($this->managed());
        $domain = $this->proven($id, 'status.sunroom.example');
        foreach (['/?controller=AuthController&action=login', '/login', '/porch/sunroom', '/dashboard/1', '/index.php?controller=TaskViewController&action=show&task_id=1', '/index.php/login'] as $path) {
            $answer = $this->visit('https://STATUS.sunroom.example:443' . $path);
            $this->assertNotNull($answer, $path);
            $this->assertContains($answer['status'], [200, 404], $path);
            $this->assertStringNotContainsString('Kanboard', $answer['body']);
        }

        $this->container['porchActions']->removeDomain($domain);
        $this->assertSame(404, $this->visit('https://status.sunroom.example/')['status'], 'it does not fall back to a login');
        $this->container['porchActions']->remove($id);
        $this->assertSame(404, $this->visit('https://status.sunroom.example/')['status']);
    }

    public function testRemovingTheProjectLeavesNoWayIn(): void
    {
        $project = $this->managed();
        $this->proven($this->live($project), 'status.sunroom.example');
        $this->container['projectModel']->remove($project);
        $this->assertSame(404, $this->visit('https://status.sunroom.example/')['status']);
        $this->container['porchDomains']->release((int) $this->container['db']->table('porch_domains')->findOneColumn('id'));
        $this->assertNull($this->visit('https://status.sunroom.example/'), 'only an administrator gives the name back');
    }

    public function testTheNextOwnerOfADomainGetsIt(): void
    {
        $first = $this->live($this->managed('ana'), 'first');
        $old = $this->proven($first, 'status.sunroom.example');
        $second = $this->live($this->managed('ben'), 'second');
        $claim = $this->container['porchActions']->addDomain($second, 'status.sunroom.example')['domain'];
        $this->visit('https://status.sunroom.example/');
        $this->assertSame('first', end($this->asked)[0]);

        $this->dns['_porch.status.sunroom.example'] = [$claim['proof']['value']];
        $this->container['porchActions']->checkDomain($claim['id']);
        $this->visit('https://status.sunroom.example/');
        $this->assertSame('second', end($this->asked)[0]);
        $this->assertNull($this->container['porchDomains']->find($old), 'the old owner can no longer prove it');
    }

    public function testNamesThatAreRefused(): void
    {
        $id = $this->live($this->managed());
        foreach (['kb.example', 'KB.example.', 'localhost', '10.0.0.1', '[::1]', 'sunroom', 'https://status.sunroom.example/', 'a..b.example', '-a.example', 'a b.example', 'status.sunroom.example:8080', '*.sunroom.example', '', str_repeat('a', 64) . '.example', 'x.' . str_repeat('abcdefgh.', 30) . 'example'] as $host) {
            try {
                $this->container['porchActions']->addDomain($id, $host);
                $this->fail($host);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        if (function_exists('idn_to_ascii')) { // Kanboard's own image has no intl
            $this->assertSame('xn--sonnenlcht-geb.example', $this->container['porchActions']->addDomain($id, 'sonnenlücht.example')['domain']['host']);
        } else {
            $this->assertStringContainsString('xn--', $this->container['porchDomains']->add($this->container['porchPages']->find($id), 'sonnenlücht.example', 0, $this->now)['refused']);
        }
        $this->container['configModel']->save(['application_url' => '']);
        $this->expectExceptionMessage('application URL');
        $this->container['porchActions']->addDomain($id, 'other.example');
    }

    public function testAClaimIsProvenByItselfInTheFirstDays(): void
    {
        $id = $this->live($this->managed());
        $domain = $this->container['porchActions']->addDomain($id, 'status.sunroom.example')['domain'];
        $this->dns['_porch.status.sunroom.example'] = [$domain['proof']['value']];
        $this->assertSame(['status' => 'done', 'summary' => '1 domain is ready.'], $this->container['hook']->getListeners('foreman:jobs')[0]()[0]['run']($this->now + 10, 'cli'));
        $this->assertSame('proven', $this->container['porchActions']->page($id)['page']['domains'][0]['state']);

        $late = $this->container['porchActions']->addDomain($id, 'late.sunroom.example')['domain'];
        $this->dns['_porch.late.sunroom.example'] = [$late['proof']['value']];
        $this->now += 8 * 86400;
        $this->container['porchDomains']->round($this->now + 10);
        $this->assertSame('waiting', $this->container['porchActions']->page($id)['page']['domains'][1]['state'], 'after a week somebody has to ask');
    }

    public function testTheProxyLearnsWhichNamesToGetACertificateFor(): void
    {
        $id = $this->live($this->managed());
        $this->proven($id, 'status.sunroom.example');
        $key = $this->container['porchSettings']->key();
        $this->assertSame(200, $this->visit("https://kb.example/porch/-/ask/$key?domain=status.sunroom.example")['status']);
        $this->assertSame(200, $this->visit("http://10.0.0.5:8080/porch/-/ask/$key?domain=status.sunroom.example")['status'], 'the proxy asks by an inside address');
        foreach (["$key?domain=other.example", "$key", "wrong?domain=status.sunroom.example", '?domain=status.sunroom.example'] as $wrong) {
            $this->assertSame(404, $this->visit("https://kb.example/porch/-/ask/$wrong")['status'], $wrong);
        }

        $this->container['configModel']->save(['porch_traefik_service' => 'kanboard@docker', 'porch_traefik_resolver' => 'letsencrypt', 'porch_traefik_entry' => 'websecure']);
        $told = json_decode($this->visit("https://kb.example/porch/-/traefik/$key")['body'], true);
        $this->assertSame(['rule' => 'Host(`status.sunroom.example`)', 'entryPoints' => ['websecure'], 'service' => 'kanboard@docker', 'tls' => ['certResolver' => 'letsencrypt']], array_values($told['http']['routers'])[0]);
        $this->assertSame(404, $this->visit('https://kb.example/porch/-/traefik/wrong')['status']);
    }

    /** Let's Encrypt allows five failures an hour, and Traefik asks for every name it is told. */
    public function testTraefikHearsOfADomainOnlyOnceItPointsHere(): void
    {
        $this->container['configModel']->save(['porch_traefik_service' => 'kanboard@docker']);
        $list = fn (): array => array_column(json_decode($this->visit('https://kb.example/porch/-/traefik/' . $this->container['porchSettings']->key())['body'], true)['http']['routers'] ?? [], 'rule');
        $id = $this->live($this->managed());
        $this->hosts['status.sunroom.example'] = ['192.0.2.1'];
        $domain = $this->proven($id, 'status.sunroom.example');
        $this->assertSame([], $list());
        $this->assertFalse($this->container['porchActions']->page($id)['page']['domains'][0]['points']);
        $this->hosts['status.sunroom.example'] = false;
        $this->container['porchActions']->checkDomain($domain);
        $this->assertSame([], $list());

        $this->hosts['status.sunroom.example'] = ['198.51.100.7'];
        $this->container['porchDomains']->round($this->now + 10);
        $this->assertSame(['Host(`status.sunroom.example`)'], $list());

        $this->hosts['cdn.sunroom.example'] = ['192.0.2.1'];
        $this->proven($id, 'cdn.sunroom.example');
        $this->visit('http://cdn.sunroom.example/');
        $this->assertCount(2, $list(), 'behind a CDN the address differs, but a visitor got through');
    }

    public function testAnEmptyTraefikListIsStillValid(): void
    {
        $this->container['configModel']->save(['porch_traefik_service' => 'kanboard@docker']);
        $this->assertSame('{}', $this->visit('https://kb.example/porch/-/traefik/' . $this->container['porchSettings']->key())['body'], 'Traefik refuses an empty list of routers');
    }

    private function state(int $id): array
    {
        $domain = $this->container['porchActions']->checkDomain($id)['domain'];

        return [$domain['state'], $domain['found']];
    }

    private function address(int $id): string
    {
        return $this->container['porchActions']->page($id)['page']['address'];
    }
}
