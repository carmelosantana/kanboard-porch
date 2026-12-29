<?php

namespace Kanboard\Plugin\Porch\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Porch\Net\Probe;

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

        $this->assertSame('https://kb.example/porch/sunroom', $this->address($id), 'it can\'t be reached there yet');
        $this->reach[] = 'https://status.sunroom.example';
        $this->assertSame(['works', 'proven'], $this->state($domain['id']));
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

    public function testAHostThatAnAdministratorGaveToAnotherPluginIsNotForPages(): void
    {
        $id = $this->live($this->managed());
        $early = $this->working($id, 'docs.files.example');
        $claimed = $this->container['porchActions']->addDomain($id, 'files.example')['domain'];
        $this->dns['_porch.files.example'] = [$claimed['proof']['value']];
        $this->assertSame('https://docs.files.example/', $this->address($id));
        $this->assertSame([['docs.files.example'], ['docs.files.example'], []], array_map($this->container['porchDomains']->within(...), ['files.example', 'Docs.Files.example.', 'les.example']));

        $theirs = [['host' => 'Files.example', 'plugin' => 'Stowage']];
        $this->container['hook']->on('porch:hosts', function () use (&$theirs): array { return $theirs; });
        foreach (['files.example', 'a.files.example', 'FILES.example.'] as $host) {
            try {
                $this->container['porchActions']->addDomain($id, $host);
                $this->fail('took ' . $host);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Stowage', $e->getMessage());
            }
        }
        $this->assertSame(['waiting', 'taken'], $this->state($claimed['id']), 'a claim from before is not granted');
        $this->assertNull($this->container['porchDomains']->holder('files.example'));
        $this->assertSame(404, $this->visit('https://docs.files.example/')['status'], 'nor is a page shown');
        $this->assertSame('https://kb.example/porch/sunroom', $this->address($id));
        $this->assertSame([], $this->container['porchDomains']->shown());
        $this->assertNotNull($this->container['porchActions']->addDomain($id, 'otherfiles.example')['domain']);

        $theirs = [];
        $this->container['porchDomains']->learn();
        $this->assertSame('All good.', $this->visit('https://docs.files.example/')['body'], 'it comes back when the host is free again');
        $this->assertSame($early, (int) $this->container['porchDomains']->holder('docs.files.example')['id']);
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

    /** Between the look into DNS and the answer anything can happen to the claim. */
    public function testAClaimRemovedWhileItIsCheckedTakesTheDomainFromNobody(): void
    {
        $first = $this->live($this->managed('ana'), 'first');
        $this->proven($first, 'status.sunroom.example');
        $second = $this->live($this->managed('ben'), 'second');
        $claim = $this->container['porchActions']->addDomain($second, 'status.sunroom.example')['domain'];
        $domains = $this->container['porchDomains'];
        $row = $domains->find($claim['id']);
        $this->container['porchDns'] = $this->container->protect(function (string $name, string $type) use ($domains, $row, $claim): array {
            $domains->remove($row);

            return $type === 'TXT' ? [$claim['proof']['value']] : ['198.51.100.7'];
        });
        try {
            $this->container['porchActions']->checkDomain($claim['id']);
            $this->fail('the claim is gone');
        } catch (AccessDeniedException) {
        }
        $this->assertSame($first, (int) $domains->holder('status.sunroom.example')['page_id']);
        $this->assertSame(404, $this->visit('https://status.sunroom.example/login')['status']);
    }

    public function testAClaimProvenWhileItIsRemovedKeepsTheHostFromKanboard(): void
    {
        $id = $this->live($this->managed());
        $claim = $this->container['porchActions']->addDomain($id, 'status.sunroom.example')['domain'];
        $before = $this->container['porchDomains']->find($claim['id']);
        $this->dns['_porch.status.sunroom.example'] = [$claim['proof']['value']];
        $this->container['porchActions']->checkDomain($claim['id']);
        $this->container['porchDomains']->remove($before);
        $this->assertSame(404, $this->visit('https://status.sunroom.example/login')['status']);
    }

    public function testAVisitorCannotMakeADomainLookReady(): void
    {
        $this->container['configModel']->save(['porch_traefik_service' => 'kanboard@docker']);
        $id = $this->live($this->managed());
        $this->hosts['status.sunroom.example'] = ['192.0.2.1'];
        $this->proven($id, 'status.sunroom.example');
        $this->visit('https://status.sunroom.example/');
        $this->visit('http://status.sunroom.example/', server: ['HTTP_X_FORWARDED_PROTO' => 'https']);
        $domain = $this->container['porchActions']->page($id)['page']['domains'][0];
        $this->assertSame(['proven', false, 'https://kb.example/porch/sunroom'], [$domain['state'], $domain['points'], $this->address($id)]);
        $this->assertSame('{}', $this->visit('https://kb.example/porch/-/traefik/' . $this->container['porchSettings']->key())['body']);
    }

    public function testSomebodyElsesAnswerDoesNotCount(): void
    {
        $id = $this->live($this->managed());
        $this->container['porchProbe'] = $this->container->protect(static fn (): string => 'Welcome to nginx');
        $this->proven($id, 'status.sunroom.example');
        $this->assertSame('proven', $this->container['porchActions']->page($id)['page']['domains'][0]['state']);
        $asked = str_repeat('a1', 16);
        $proof = $this->visit('https://status.sunroom.example/porch/-/here/' . $asked)['body'];
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $proof);
        $this->proven($id, 'other.sunroom.example');
        $this->assertNotSame($proof, $this->visit('https://other.sunroom.example/porch/-/here/' . $asked)['body']);
        $this->assertStringNotContainsString($this->container['porchSettings']->key(), $proof);
        foreach (['', '/', '/' . $asked . '0', '/' . strtoupper($asked), '/' . $asked . '/x', '/' . $asked . "%0A"] as $not) {
            $this->assertSame(404, $this->visit('https://status.sunroom.example/porch/-/here' . $not)['status'], $not);
        }
    }

    public function testAnAnswerThatWasSavedBeforeDoesNotCount(): void
    {
        $id = $this->live($this->managed());
        $saved = [];
        $this->container['porchProbe'] = $this->container->protect(function (string $url) use (&$saved): string {
            $new = $this->visit($url)['body'];
            $saved[$url] = $new;

            return count($saved) === 1 ? 'nothing yet' : reset($saved);
        });
        $domain = $this->proven($id, 'status.sunroom.example');
        $this->container['porchActions']->checkDomain($domain);
        $this->assertCount(2, $saved, 'every question is a new one');
        $this->assertSame('proven', $this->container['porchActions']->page($id)['page']['domains'][0]['state']);
    }

    /** Whoever owns the domain decides where it leads, so asking there must not reach into the network. */
    public function testPorchAsksOnlyPublicAddressesOrItsOwn(): void
    {
        $id = $this->live($this->managed());
        foreach (['10.0.0.5', '127.0.0.1', '169.254.169.254', '::1', 'fd00::1', '::ffff:10.0.0.5', '64:ff9b::a00:5', '2002:a00:5::1'] as $i => $inside) {
            $page = $this->live((int) $this->container['porchPages']->find($id)['project_id'], 'page-' . $i);
            $this->hosts["d$i.sunroom.example"] = ['93.184.215.14', $inside];
            $this->proven($page, "d$i.sunroom.example");
            $this->assertSame([], $this->probed, $inside);
        }
        foreach (['224.0.0.1', 'ff02::1', '0.0.0.0', '192.168.1.1', '100.64.0.1', 'fe80::1', 'nonsense', ''] as $inside) {
            $this->assertFalse(Probe::isPublic($inside), $inside);
        }
        $this->assertTrue(Probe::isPublic('93.184.215.14') && Probe::isPublic('2606:4700::1111'));
        $this->hosts['kb.example'] = ['10.0.0.5'];
        $this->hosts['lan.sunroom.example'] = ['10.0.0.5'];
        $this->working($id, 'lan.sunroom.example');
        $this->assertCount(1, $this->probed);
        $this->assertMatchesRegularExpression('~\Ahttps://lan\.sunroom\.example/porch/-/here/[0-9a-f]{32}\z~', $this->probed[0][0]);
        $this->assertSame(['10.0.0.5'], $this->probed[0][1], 'an administrator said that this is us');
        $this->assertSame('works', $this->container['porchActions']->page($id)['page']['domains'][0]['state']);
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

        $this->hosts['cdn.sunroom.example'] = ['93.184.215.14'];
        $this->proven($id, 'cdn.sunroom.example');
        $this->assertCount(1, $list());
        $this->reach[] = 'http://cdn.sunroom.example';
        $this->container['porchDomains']->round($this->now + 10);
        $this->assertCount(2, $list(), 'behind a CDN the address differs, but asking there leads here');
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
