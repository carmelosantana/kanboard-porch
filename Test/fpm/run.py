import gzip, http.client, re, subprocess, sys
from concurrent.futures import ThreadPoolExecutor

BOX = sys.argv[1]
REFUSAL = "This page can't be shown right now. Try again in a minute."


def sh(*a):
    return subprocess.run(['docker', 'exec', BOX, *a], capture_output=True, text=True).stdout


IP = subprocess.run(['docker', 'inspect', BOX, '--format', '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}'], capture_output=True, text=True).stdout.strip()


def get(order, work, host, path, ini='', die='', pool=9099):
    c = http.client.HTTPConnection(IP, 8099, timeout=30)
    c.putrequest('GET', path, skip_host=True, skip_accept_encoding=True)
    head = {'Host': host, 'Accept-Encoding': 'gzip', 'Cookie': 'late=1', 'X-Order': order, 'X-Die': die, 'X-Work': work, 'X-Pool': str(pool), 'X-Ini': ini or 'zlib.output_compression=0'}
    for k, v in head.items():
        c.putheader(k, v)
    c.endheaders()
    r = c.getresponse()
    body, got = r.read(), dict(r.getheaders())
    return r.status, got, (gzip.decompress(body) if got.get('Content-Encoding') == 'gzip' else body).decode(errors='replace')


cases = [(o, '/privacy?late=1', 503) for o in ['Porch,Stuck,Late', 'Porch,Late,Stuck', 'Late,Porch,Stuck', 'Stuck,Porch,Late', 'Late,Stuck,Porch', 'Porch,Late,Broken', 'Late,Porch,Broken']]
cases += [(o, '/privacy?late=1&early=go', 503) for o in ['Porch,Late,Rude', 'Late,Porch,Rude', 'Late,Porch,Pushy']]
for o in ['Porch,Late', 'Late,Porch']:
    cases += [(o, '/privacy?late=1', 200), (o, '/login?late=1', 404)]
for how in ['memory', 'time', 'user', 'compile']:
    cases += [(o, '/privacy?late=1', 503, how) for o in ['Porch,Late,Fatal', 'Late,Porch,Fatal']] + [('Late,Porch,Crash', p + '?late=1', 503, how) for p in ['/', '/template']]
every = [(o, h, front + p, *rest) for o, p, *rest in cases for h, front in [('status.example', ''), ('kb.example', '/porch/sunroom')]]
every += [(o, 'status.example', '/jsonrpc.php?late=1', 404) for o in ['Porch,Late', 'Late,Porch']]
jobs = [(c, ini, 9099) for ini in ['', 'zlib.output_compression=1', 'output_buffering=65536', 'display_errors=1'] for c in every]
for pool in range(9101, 9108):  # a server that locks a setting: a refusal, whatever comes
    jobs += [(('Late,Porch,Crash', h, p + '?late=1', 503, 'user'), '', pool) for h, p in [('status.example', '/'), ('status.example', '/template'), ('kb.example', '/porch/sunroom/template')]]
    # PHP changes error_reporting even where it is locked, so there the page can be shown.
    jobs += [(('Late,Porch', 'status.example', '/privacy?late=1', 200 if pool == 9105 else 503), '', pool)]


def seed(job):
    n, ((order, *_), _, pool) = job
    said = get(order.replace(',Broken', ''), f'w{n}', 'kb.example', '/seed', pool=pool)[2]
    return '' if 'SEEDED' in said else f'BAD seed {order} {said[:80]}'


def ask(job):
    n, ((order, host, path, want, *die), ini, pool) = job
    status, head, body = get(order, f'w{n}', host, path, ini, *die, pool=pool)
    head = ' '.join(f'{k}: {v}' for k, v in head.items())
    bad = []
    if status != want: bad.append(f'status {status}')
    if re.search('Location|Set-Cookie|X-Late|X-Early', head, re.I): bad.append(head)
    if 'Content-Security-Policy' not in head: bad.append('no policy')
    if re.search('Fatal|SECRET|LATE|EARLY|STUCK|KANBOARD', body) or (want == 503 and body != REFUSAL): bad.append('body ' + body[:120])
    return f"BAD {pool} {ini or 'plain'} {order} {host}{path} {''.join(die)} {bad}" if bad else ''


todo = list(enumerate(jobs))
sh('su', '-s', '/bin/sh', 'nginx', '-c', f'cd /tmp/w; for i in $(seq 0 {len(jobs)}); do mkdir w$i; done')
with ThreadPoolExecutor(4) as pool:
    bad = [r for r in pool.map(seed, todo) if r]
    sh('sh', '-c', 'rm -f /tmp/w/*/late.txt')
    bad += [r for r in pool.map(ask, todo) if r]
heard = [line for line in sh('sh', '-c', 'cat /tmp/w/*/late.txt').splitlines() if re.search('status|late=|,| late', line)]
bad += [f'BAD somebody heard of the visitor: {line}' for line in heard]
print('\n'.join(b[:300] for b in bad[:12]))
print(len(jobs), 'cases,', len(bad), 'bad')
sys.exit(bool(bad))
