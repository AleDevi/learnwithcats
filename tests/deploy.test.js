// The upload script must stop before connecting when the folder is unsafe.
// (The full upload was tested by hand against a local SFTP server.)

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';

const script = new URL('../scripts/deploy-sftp.sh', import.meta.url).pathname;

function run(dest) {
  // 127.0.0.1:9 has nothing listening: if the script ever tried to connect, it would fail differently
  const env = { PATH: process.env.PATH, HOST: '127.0.0.1', PORT: '9', USER: 'u', PASS: 'p', DEST: dest };
  return spawnSync('bash', [script], { env, encoding: 'utf8' });
}

test('the upload refuses an empty, root or unusual folder before connecting', () => {
  const bad = ['', '/', '//', '.', '/mythingsai', '/learnwithcats/..', '/a/../learnwithcats', "/learnwithcats'; rm -r /x; '",
    '/learnwithcats ; rm x', '/learnwithcats\nrm x', '~/learnwithcats', '/learnwithcats-old', '/learnwithcats/api'];
  for (const dest of bad) {
    const r = run(dest);
    assert.equal(r.status, 1, JSON.stringify(dest));
    assert.match(r.stderr, /^deploy-sftp: /, JSON.stringify(dest));
  }
});
