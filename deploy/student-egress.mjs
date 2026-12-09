import { lookup } from 'node:dns/promises';
import { createServer } from 'node:http';
import { BlockList, connect } from 'node:net';

const blocked = new BlockList();
for (const [prefix, bits] of [
    ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
    ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
    ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 3],
]) blocked.addSubnet(prefix, bits);

const server = createServer((req, res) => res.writeHead(403).end());
server.on('connect', async (req, client, head) => {
    client.on('error', () => client.destroy());
    const match = /^((?:[a-z0-9][a-z0-9-]*\.)*mirea\.ru):443$/i.exec(req.url);
    const reject = (status) => client.end(`HTTP/1.1 ${status}\r\nConnection: close\r\n\r\n`);
    if (!match) return reject('403 Forbidden');
    try {
        const { address } = await lookup(match[1], { family: 4 });
        if (blocked.check(address) || client.destroyed) return reject('403 Forbidden');
        const upstream = connect(443, address);
        upstream.setTimeout(60_000, () => upstream.destroy());
        client.on('close', () => upstream.destroy());
        upstream.once('error', () => client.destroy());
        upstream.once('close', () => client.destroy());
        upstream.once('connect', () => {
            client.write('HTTP/1.1 200 Connection Established\r\n\r\n');
            if (head.length) upstream.write(head);
            client.pipe(upstream).pipe(client);
        });
    } catch { reject('502 Bad Gateway'); }
});
server.listen(3128, '0.0.0.0');
