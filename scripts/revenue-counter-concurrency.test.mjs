import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { spawn, spawnSync } from 'node:child_process';

const directory = mkdtempSync(join(tmpdir(), 'tn-counter-race-'));
const quote = value => "'" + value.replaceAll('\\', '/').replaceAll("'", "\\'") + "'";
const database = join(directory, 'test.sqlite');
const start = join(directory, 'start');
const common = `require ${quote(resolve('public/api/_lib/revenue_access.php'))}; $p=new PDO('sqlite:'.${quote(database)},null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); $p->exec('PRAGMA busy_timeout=5000');`;
const seed = join(directory, 'seed.php');
writeFileSync(seed, `<?php ${common} revenue_access_generate($p,'Initial-Master');`);
const worker = join(directory, 'worker.php');
writeFileSync(worker, `<?php ${common}
while(!file_exists(${quote(start)})) { usleep(10000); clearstatcache(); }
try {
 if($argv[1]==='master') revenue_access_generate($p,'Concurrent-Code');
 else revenue_access_generate_counter($p,'tnservice','cafe','Concurrent-Code');
 echo 'saved';
} catch(InvalidArgumentException $e) { echo 'duplicate'; }
`);
const run = role => new Promise((resolveRun, reject) => {
  const child = spawn('php', [worker, role], { windowsHide: true });
  let output = '', error = '';
  child.stdout.on('data', chunk => { output += chunk; });
  child.stderr.on('data', chunk => { error += chunk; });
  child.on('error', reject);
  child.on('exit', code => code === 0 ? resolveRun(output) : reject(new Error(error || output)));
});
try {
  const init = spawnSync('php', [seed], { encoding: 'utf8', windowsHide: true });
  assert.equal(init.status, 0, init.stderr);
  const first = run('master'), second = run('counter');
  writeFileSync(start, 'go');
  assert.deepEqual((await Promise.all([first, second])).sort(), ['duplicate', 'saved'], 'A code can belong to exactly one scope under concurrent creation');
  console.log('Revenue counter concurrent generation: PASS');
} finally {
  assert.ok(resolve(directory).startsWith(resolve(tmpdir()) + (process.platform === 'win32' ? '\\' : '/')));
  rmSync(directory, { recursive: true, force: true });
}
