import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';

const keys = ['a'.repeat(64), 'b'.repeat(64)];
const date = '2026-12-15';
const calls = [];
const server = createServer((req, res) => {
  const branchId = req.url.startsWith('/chi-nhanh/2/') ? 2 : 1;
  calls.push(req.url);
  if (req.headers['x-revenue-key'] !== keys[branchId - 1]) {
    res.writeHead(401).end();
    return;
  }
  res.end(JSON.stringify({ version: 1, source: 'mohomestay', branchId,
    from: date, to: date, totals: {}, days: [] }));
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
async function report(store, key = keys[1]) {
  const code = `require 'public/api/_lib/revenue_hub.php';
    try { echo revenue_mo('${date}', '${date}', $argv[1])['branchId']; }
    catch (LogicException $e) { echo $e->getMessage(); }`;
  const { stdout } = await promisify(execFile)('php', ['-r', code, store], {
    env: { ...process.env, APP_ENV: 'local', REVENUE_MO_KEY: keys[0],
      REVENUE_MO_BRANCH2_KEY: key, REVENUE_MO_URL: 'http://127.0.0.1:' + server.address().port }
  });
  return stdout;
}
try {
  assert.match(await report('branch-2', ''), /chưa được cấu hình/);
  assert.equal(calls.length, 0);
  assert.equal(await report('all'), '1');
  assert.equal(await report('branch-2'), '2');
  const path = `/api/integration/revenue?from=${date}&to=${date}`;
  assert.deepEqual(calls, [path, '/chi-nhanh/2' + path]);
  assert.match(await report('branch-2', keys[0]), /từ chối kết nối/);
  console.log('Mo branch integration PASS');
} finally {
  server.close();
}
