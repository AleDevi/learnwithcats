// Tests of the real PHP API, run with PHP's own web server and SQLite.
// They are skipped when PHP (with pdo_sqlite) is not installed.

import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { cpSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DAY, dueLitters } from '../js/world/life.js';

const repo = new URL('..', import.meta.url).pathname;

function phpModules() {
  try {
    return execFileSync('php', ['-m'], { encoding: 'utf8' });
  } catch {
    return '';
  }
}
const hasPhp = /pdo_sqlite/i.test(phpModules());
const skip = hasPhp ? false : 'PHP with pdo_sqlite is not installed';

let dir;
let server;
let base;

function php(code) {
  return execFileSync('php', ['-r', code], { cwd: dir, encoding: 'utf8' });
}

// Puts rows straight into the database, so tests can have cats born days ago.
function seed(rows) {
  const json = JSON.stringify(rows).replace(/'/g, "\\'");
  php(`
    $pdo = new PDO('sqlite:' . getcwd() . '/world.sqlite');
    $pdo->exec(file_get_contents('api/schema-sqlite.sql'));
    foreach (json_decode('${json}', true) as $r) {
      $r['data'] = json_encode($r['data']);
      $cols = implode(',', array_keys($r));
      $marks = implode(',', array_map(fn ($k) => ":$k", array_keys($r)));
      $pdo->prepare("INSERT INTO cats ($cols) VALUES ($marks)")->execute($r);
    }`);
}

function catRow(id, sex, born, extra = {}) {
  const genome = { sex, O: sex === 'female' ? ['O', 'o'] : ['o'], D: ['D', 'd'], A: ['A', 'a'], S: ['S', 's'], L: [2, 3] };
  return {
    id, name: `Cat ${id.slice(-4)}`, name_key: `cat ${id.slice(-4)}`, owner: 'o'.repeat(64), owner_name: 'Ale',
    src_lang: 'cat', born, lifespan: 9, species: null, mother: null, father: null, litter: null,
    data: { genome, looks: { ears: 'round', tail: 'long' }, adv: {} }, hidden: 0, created: born, ...extra,
  };
}

async function api(action, body, query = '') {
  const res = await fetch(`${base}/api/index.php?action=${action}${query}`, {
    method: body ? 'POST' : 'GET',
    headers: body ? { 'Content-Type': 'application/json' } : {},
    body: body ? JSON.stringify(body) : undefined,
  });
  const text = await res.text();
  try {
    return { status: res.status, ...JSON.parse(text) };
  } catch {
    throw new Error(`not JSON (${res.status}): ${text.slice(0, 300)}`);
  }
}

const player = (n, name = 'Tester') => ({ id: `player-${String(n).padStart(12, '0')}`, name });
const simpleCat = (name, sex = 'female') => ({
  name, srcLang: 'cat', looks: {}, adv: {},
  genome: { sex, O: sex === 'female' ? ['o', 'o'] : ['o'], D: ['D', 'D'], A: ['a', 'a'], S: ['s', 's'], L: [1, 2] },
});

before(async () => {
  if (skip) return;
  dir = mkdtempSync(join(tmpdir(), 'lwc-api-'));
  cpSync(join(repo, 'api'), join(dir, 'api'), { recursive: true });
  cpSync(join(repo, 'data'), join(dir, 'data'), { recursive: true });
  writeFileSync(
    join(dir, 'api', 'config.php'),
    `<?php return ['dsn' => 'sqlite:' . __DIR__ . '/../world.sqlite', 'salt' => 'test-salt-that-is-long-enough'];`,
  );
  seed([]);
  const port = 18000 + Math.floor(Math.random() * 2000);
  base = `http://127.0.0.1:${port}`;
  server = spawn('php', ['-d', 'display_errors=1', '-S', `127.0.0.1:${port}`, '-t', dir], { stdio: 'ignore' });
  for (let i = 0; i < 50; i++) {
    try {
      await fetch(`${base}/api/index.php?action=world`);
      return;
    } catch {
      await new Promise((r) => setTimeout(r, 100));
    }
  }
  throw new Error('PHP server did not start');
});

after(() => {
  server?.kill();
  if (dir) rmSync(dir, { recursive: true, force: true });
});

test('the server works out the same litters as every browser', { skip }, () => {
  // many couples, compared kitten by kitten with js/world/life.js
  const cases = [];
  for (let i = 0; i < 400 && cases.length < 60; i++) {
    const m = (0x1000000000000000n + BigInt(i) * 7919n).toString(16).slice(0, 16);
    const f = (0xa000000000000000n + BigInt(i) * 104729n).toString(16).slice(0, 16);
    const mother = catRow(m, 'female', 0);
    const father = catRow(f, 'male', 0);
    mother.data.genome.L = [1 + (i % 3), 3];
    father.data.looks = { eyes: 'happy', mouth: 'smile' };
    const now = 3 * DAY + DAY - 1;
    const toRec = (r) => ({ id: r.id, born: r.born, lifespan: r.lifespan, genome: r.data.genome, looks: r.data.looks, species: null });
    const [litter] = dueLitters([toRec(mother), toRec(father)], now);
    if (litter) cases.push({ litter, mother: toRec(mother), father: toRec(father), day: 3 });
  }
  assert.ok(cases.length >= 20, 'enough litters to compare');
  const input = JSON.stringify(cases).replace(/'/g, "\\'");
  const out = JSON.parse(
    php(`require 'api/life.php';
      $r = [];
      foreach (json_decode('${input}', true) as $c) $r[] = lwc_litter($c['litter']['key'], $c['mother'], $c['father'], $c['day']);
      echo json_encode($r);`),
  );
  cases.forEach((c, i) => {
    assert.equal(out[i].born, c.litter.born);
    assert.deepEqual(
      out[i].kittens.map((k) => ({ name: k.name, genome: k.genome, looks: Array.isArray(k.looks) ? {} : k.looks })),
      c.litter.kittens,
    );
  });
});

test('kittens get the names the rules give them, not the names a visitor sends', { skip }, async () => {
  const now = Math.floor(Date.now() / 1000);
  const born = now - 3 * DAY;
  const today = Math.floor(now / DAY);
  // find a couple that has a litter today, with a birth time already past
  let mother;
  let father;
  let litter;
  for (let i = 0; i < 3000 && !litter; i++) {
    mother = catRow(`b${String(i).padStart(15, '0')}`, 'female', born);
    father = catRow(`c${String(i).padStart(15, '0')}`, 'male', born);
    const toRec = (r) => ({ id: r.id, born: r.born, lifespan: r.lifespan, genome: r.data.genome, looks: r.data.looks, species: null });
    [litter] = dueLitters([toRec(mother), toRec(father)], now);
  }
  assert.ok(litter, 'found a couple');
  assert.equal(litter.key.split(':')[2], String(today));
  seed([mother, father]);

  const forged = { ...litter, kittens: [{ ...litter.kittens[0], name: 'Rude Name' }] };
  const res = await api('litter', forged);
  assert.equal(res.status, 200, JSON.stringify(res));
  assert.deepEqual(res.cats.map((c) => c.name), litter.kittens.map((k) => k.name));
  assert.ok(res.cats.every((c) => c.ownerName === 'Ale' && c.mother === mother.id));

  // a second browser sending the same litter adds nothing
  assert.deepEqual((await api('litter', litter)).cats, []);

  // an invented couple is refused
  const fake = { key: `${mother.id}:${'f'.repeat(16)}:${today}` };
  assert.equal((await api('litter', fake)).error, 'bad_litter');
});

test('kittens do not have kittens', { skip }, async () => {
  const now = Math.floor(Date.now() / 1000);
  const today = Math.floor(now / DAY);
  let found = null;
  for (let i = 0; i < 3000 && !found; i++) {
    const m = catRow(`d${String(i).padStart(15, '0')}`, 'female', now - 3600);
    const f = catRow(`e${String(i).padStart(15, '0')}`, 'male', now - 3600);
    const toRec = (r) => ({ id: r.id, born: now - 3 * DAY, lifespan: r.lifespan, genome: r.data.genome, looks: r.data.looks, species: null });
    const [l] = dueLitters([toRec(m), toRec(f)], now);
    if (l) found = { m, f, l };
  }
  seed([found.m, found.f]); // born an hour ago: still kittens
  assert.equal((await api('litter', found.l)).error, 'bad_litter');
  assert.equal(found.l.key.split(':')[2], String(today));
});

test('one internet address cannot fill the square, even with many player ids', { skip }, async () => {
  let added = 0;
  let last;
  for (let i = 0; i < 30; i++) {
    last = await api('add', { player: player(1000 + i), cats: [simpleCat(`Flood ${i}a`), simpleCat(`Flood ${i}b`), simpleCat(`Flood ${i}c`)] });
    if (last.error) break;
    added += last.cats.length;
  }
  assert.equal(last.error, 'slow_down');
  assert.equal(last.status, 429);
  assert.ok(added <= 60, `added ${added}`);
});

test('one internet address cannot hide a cat with many player ids', { skip }, async () => {
  const now = Math.floor(Date.now() / 1000);
  const target = catRow('f000000000000001', 'female', now - DAY);
  seed([target]);
  for (let i = 0; i < 5; i++) assert.equal((await api('report', { id: target.id, player: player(2000 + i) })).ok, true);
  const world = await api('world');
  assert.ok(world.cats.some((c) => c.id === target.id), 'still in the square');
  // reports for cats that don't exist are not stored
  assert.equal((await api('report', { id: '0123456789abcdef', player: player(1) })).ok, true);
  const stored = php(`$p = new PDO('sqlite:' . getcwd() . '/world.sqlite'); echo $p->query("SELECT COUNT(*) FROM reports WHERE cat = '0123456789abcdef'")->fetchColumn();`);
  assert.equal(stored, '0');
});

test('the name filter sees through accents and look-alike letters on the server', { skip }, () => {
  const names = ['Fück', 'Shït', 'ｆｕｃｋ', 'Puttàna', 'Luna', 'Mïmì', 'Briciola'];
  const out = JSON.parse(
    php(`setlocale(LC_ALL, 'C');
      require 'api/moderation.php';
      $r = [];
      foreach (json_decode('${JSON.stringify(names)}', true) as $n) $r[$n] = [lwc_is_blocked($n), lwc_normalize(lwc_strip_accents_by_table(mb_strtolower($n)))];
      echo json_encode($r, JSON_UNESCAPED_UNICODE);`),
  );
  for (const bad of ['Fück', 'Shït', 'ｆｕｃｋ', 'Puttàna']) assert.equal(out[bad][0], true, bad);
  for (const ok of ['Luna', 'Mïmì', 'Briciola']) assert.equal(out[ok][0], false, ok);
  // the same without the intl extension
  assert.equal(out['Fück'][1], 'fuck');
  assert.equal(out['ｆｕｃｋ'][1], 'fuck');
  assert.equal(out['Mïmì'][1], 'mimi');
});

test('names in other alphabets are refused, so look-alike letters cannot hide a bad word', { skip }, async () => {
  const armenian = await api('add', { player: player(3000, 'Ok'), cats: [simpleCat('fսck')] });
  assert.equal(armenian.error, 'bad_name');
  const accented = await api('add', { player: player(3001, 'Ok'), cats: [simpleCat('Fück')] });
  assert.equal(accented.error, 'blocked_name');
});

test('a name hidden by reports cannot come straight back', { skip }, async () => {
  const now = Math.floor(Date.now() / 1000);
  seed([catRow('f000000000000002', 'female', now - DAY, { name: 'Badname', name_key: 'badname', hidden: 1 })]);
  php(`$p = new PDO('sqlite:' . getcwd() . '/world.sqlite'); $p->exec('DELETE FROM hits');`);
  const again = await api('add', { player: player(3200, 'Ok'), cats: [simpleCat('BADNAME')] });
  assert.equal(again.error, 'blocked_name');
  // rare Latin letters are refused too
  assert.equal((await api('add', { player: player(3201, 'Ok'), cats: [simpleCat('f\u028Ack')] })).error, 'bad_name');
  assert.equal((await api('add', { player: player(3202, 'Ok'), cats: [simpleCat('Luna ')] })).error, 'bad_name');
});

test('the daily limit never lets an address past its cap', { skip }, async () => {
  seed([catRow('f000000000000003', 'male', Math.floor(Date.now() / 1000) - DAY)]);
  php(`$p = new PDO('sqlite:' . getcwd() . '/world.sqlite'); $p->exec('DELETE FROM hits');`);
  const results = await Promise.all(Array.from({ length: 40 }, () => api('report', { id: 'f000000000000003', player: player(3300) })));
  assert.equal(results.filter((r) => r.error === 'slow_down').length, 10);
  const n = php(`$p = new PDO('sqlite:' . getcwd() . '/world.sqlite'); echo $p->query("SELECT n FROM hits WHERE action = 'report'")->fetchColumn();`);
  assert.equal(n, '30');
});

test('the server refuses links, email addresses and phone numbers in names', { skip }, async () => {
  for (const name of ['bob at gmail dot com', 'www luca com', '3331234567']) {
    const asPlayer = await api('add', { player: player(3100, name), cats: [simpleCat('Okname')] });
    assert.equal(asPlayer.error, 'contact_name', name);
    const asCat = await api('add', { player: player(3101, 'Ok'), cats: [simpleCat(name)] });
    assert.equal(asCat.error, 'contact_name', name);
  }
  // "@", "." and "/" never get that far: they are not allowed in names at all
  assert.equal((await api('add', { player: player(3102, 'luca@x.it'), cats: [simpleCat('Okname')] })).error, 'bad_name');
  // ordinary names pass (checked directly: this address used up its daily adds in an earlier test)
  const ok = JSON.parse(php(`require 'api/moderation.php'; echo json_encode(array_map('lwc_is_contact', ['Comet', 'Dottie', 'Cat 2026', 'Mïmì']));`));
  assert.deepEqual(ok, [false, false, false, false]);
});

test('the player id travels in a header, so it stays out of access logs', { skip }, async () => {
  const id = player(4000).id;
  const owner = php(`$c = require 'api/config.php'; echo hash('sha256', $c['salt'] . ':${id}');`);
  seed([catRow('f000000000004000', 'female', Math.floor(Date.now() / 1000) - 3600, { owner })]);
  const get = async (headers) => (await (await fetch(`${base}/api/index.php?action=world`, { headers })).json()).cats.find((c) => c.id === 'f000000000004000');
  assert.equal((await get({ 'X-Player': id })).mine, true);
  assert.equal((await get({})).mine, false);
  assert.equal((await get({ 'X-Player': player(4001).id })).mine, false);
});

test('odd requests get a short JSON error, never a PHP error page', { skip }, async () => {
  assert.equal((await api('world', null, '&player[]=x')).cats !== undefined, true);
  const res = await fetch(`${base}/api/index.php?action[]=add`, { method: 'POST', body: '{"a":[[[[]]]]}' });
  assert.match(await res.text(), /^\{"error":/);
  assert.equal((await api('add', { player: { id: ['x'] }, cats: 'x' })).error, 'bad_player');
  assert.equal((await api('litter', { key: { a: 1 } })).error, 'bad_litter');
});

test('a player can take home only their own living cats, and bring them back', { skip }, async () => {
  php(`$p = new PDO('sqlite:' . getcwd() . '/world.sqlite'); $p->exec('DELETE FROM hits');`);
  const me = player(5000, 'Ale');
  const other = player(5001, 'Bob');
  const owner = php(`$c = require 'api/config.php'; echo hash('sha256', $c['salt'] . ':${me.id}');`);
  const now = Math.floor(Date.now() / 1000);
  seed([
    catRow('a000000000005000', 'female', now - DAY, { owner, name: 'Homecat', name_key: 'homecat' }),
    catRow('a000000000005001', 'male', now - 20 * DAY, { owner }), // dead
    catRow('a000000000005002', 'male', now - DAY, { owner, hidden: 1 }), // hidden by reports
  ]);
  const world = async (who) => (await (await fetch(`${base}/api/index.php?action=world`, { headers: who ? { 'X-Player': who.id } : {} })).json());

  // someone else's cat, a dead cat, a reported cat: no
  assert.equal((await api('home', { id: 'a000000000005000', player: other })).error, 'cannot_take_home');
  assert.equal((await api('home', { id: 'a000000000005001', player: me })).error, 'cannot_take_home');
  assert.equal((await api('home', { id: 'a000000000005002', player: me })).error, 'cannot_take_home');
  assert.equal((await api('home', { id: 'nothex', player: me })).error, 'bad_request');
  assert.equal((await api('home', { id: 'a000000000005000', player: { id: 'x' } })).error, 'bad_player');

  assert.equal((await api('home', { id: 'a000000000005000', player: me })).ok, true);
  // gone from the square for everyone, in the home list of its owner only
  assert.ok(!(await world(other)).cats.some((c) => c.id === 'a000000000005000'));
  assert.deepEqual((await world(other)).home, []);
  assert.deepEqual((await world()).home, []);
  const mine = await world(me);
  assert.ok(!mine.cats.some((c) => c.id === 'a000000000005000'));
  assert.deepEqual(mine.home.map((c) => c.id), ['a000000000005000']);
  assert.equal(mine.home[0].mine, true);
  // a cat at home can't be reported
  await api('report', { id: 'a000000000005000', player: other });
  const reports = php(`$p = new PDO('sqlite:' . getcwd() . '/world.sqlite'); echo $p->query("SELECT COUNT(*) FROM reports WHERE cat = 'a000000000005000'")->fetchColumn();`);
  assert.equal(reports, '0');

  // only its owner brings it back
  assert.equal((await api('back', { id: 'a000000000005000', player: other })).error, 'cannot_bring_back');
  // a reported cat can never come back this way
  assert.equal((await api('back', { id: 'a000000000005002', player: me })).error, 'cannot_bring_back');
  assert.equal((await api('back', { id: 'a000000000005000', player: me })).ok, true);
  assert.ok((await world(other)).cats.some((c) => c.id === 'a000000000005000'));
  assert.equal((await api('back', { id: 'a000000000005000', player: me })).error, 'cannot_bring_back');
});

test('taking cats home frees a place in the square, but not more new cats a day', { skip }, async () => {
  php(`$p = new PDO('sqlite:' . getcwd() . '/world.sqlite'); $p->exec('DELETE FROM hits');`);
  const me = player(5100, 'Ale');
  const first = await api('add', { player: me, cats: [simpleCat('Home One'), simpleCat('Home Two'), simpleCat('Home Three')] });
  assert.equal(first.cats.length, 3);
  assert.equal((await api('add', { player: me, cats: [simpleCat('Home Four')] })).error, 'too_many_living');
  assert.equal((await api('home', { id: first.cats[0].id, player: me })).ok, true);
  const fourth = await api('add', { player: me, cats: [simpleCat('Home Four')] });
  assert.equal(fourth.cats.length, 1);
  // the square is full again for this player: the cat at home must wait
  const back = await api('back', { id: first.cats[0].id, player: me });
  assert.equal(back.error, 'too_many_living');
  // a cat at home still counts among the day's new cats
  const created = php(`$p = new PDO('sqlite:' . getcwd() . '/world.sqlite'); echo $p->query("SELECT COUNT(*) FROM cats WHERE name_key LIKE 'home %'")->fetchColumn();`);
  assert.equal(created, '4');
  // while it was at home someone else took its name: it waits for the name to be free
  const owner = php(`$c = require 'api/config.php'; echo hash('sha256', $c['salt'] . ':${me.id}');`);
  const now = Math.floor(Date.now() / 1000);
  seed([
    catRow('a000000000005100', 'female', now - DAY, { owner, name: 'Twin', name_key: 'twin', hidden: 2 }),
    catRow('a000000000005101', 'female', now - DAY, { name: 'TWIN', name_key: 'twin' }),
    catRow('a000000000005102', 'female', now - DAY, { owner, name: 'Kit', name_key: 'kit', hidden: 2, mother: 'a000000000005101', father: 'b000000000005101' }),
  ]);
  assert.equal((await api('back', { id: 'a000000000005100', player: me })).error, 'name_taken');
  // kittens don't count among the 3, so a kitten can come back
  assert.equal((await api('back', { id: 'a000000000005102', player: me })).ok, true);
});
