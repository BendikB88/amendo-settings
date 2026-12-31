#!/usr/bin/env node
// Kjører suitene i tests/playground/suiter ÉN OM GANGEN, hver med sin egen
// WordPress Playground-server som stoppes før neste starter, og skriver en
// samlet tabell til slutt. Se CLAUDE.md.
//
//   node kjor.mjs                       alle suitene, i fast rekkefølge
//   node kjor.mjs kategorirad admin     bare disse (filnavn uten .mjs)
//
// Logger: logg/<suite>.txt (suitens utdata) og logg/<suite>.server.txt.
import { spawn, spawnSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { createWriteStream, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { connect } from 'node:net';
import { freemem, totalmem } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HER = dirname(fileURLToPath(import.meta.url));
const REPO = resolve(HER, '../..');
const PORT = Number(process.env.PG_PORT || 9411);
const LOGG = join(HER, 'logg');
// Plugins som ikke kan ligge i repoet (lisens), f.eks. WCPA Pro til suiten
// tilvalg: én mappe per plugin i eksterne/ (ignorert av git), montert under
// wp-content/plugins. De er inaktive til en suite aktiverer dem.
const EKSTERNE = join(HER, 'eksterne');
// Gratis plugins som en suite trenger, lastet ned til eksterne/ første gang
// (også på GitHub Actions) og sjekket mot SHA-256. Låst til versjonen
// butikken har: YayMail 4.4.8 (suiten henteblokk-yaymail).
// ⚠ Hentet fra en FAST KOPI i det PRIVATE repoet BendikB88/amendo-testvedlegg
// (utgivelsen `testvedlegg`), ikke fra wordpress.org: wordpress.org pakker zipen
// på nytt når readme endres (to ganger i desember 2026), og da ble suiten rød
// uten at koden var endret. amendo-settings er offentlig, og da er vedleggene
// til utgivelsene det også (Bendik 23.12.2026) — derfor et eget privat repo,
// lest med lesetokenet AMENDO_TESTVEDLEGG_TOKEN (hemmelighet i Actions; lokalt:
// `gh auth token`). Uten token eller vedlegg blir bare suiten som trenger det, rød.
// Ny versjon: sammenlign fil for fil med den forrige, få den godkjent, last den
// opp (`gh release upload testvedlegg <zip> -R BendikB88/amendo-testvedlegg`) og
// bytt navn og sum her.
const VEDLEGG_REPO = 'BendikB88/amendo-testvedlegg';
const GRATIS = {
  yaymail: { vedlegg: 'yaymail.4.4.8.zip', sha256: 'a3709dc1011a4644948558d04966e35d7f176e1a5a0bf0cccbfa4bd5f6dd51e7', fil: 'yaymail/yaymail.php' },
};
async function hentVedlegg(navn) {
  const token = process.env.AMENDO_TESTVEDLEGG_TOKEN || '';
  if (!token) return { ok: false, status: 'uten AMENDO_TESTVEDLEGG_TOKEN' };
  const h = { Authorization: `Bearer ${token}`, 'User-Agent': 'amendo-settings-tester', 'X-GitHub-Api-Version': '2022-11-28' };
  const rel = await fetch(`https://api.github.com/repos/${VEDLEGG_REPO}/releases/tags/testvedlegg`, { headers: { ...h, Accept: 'application/vnd.github+json' } });
  if (!rel.ok) return { ok: false, status: rel.status };
  const a = ((await rel.json()).assets || []).find(x => x.name === navn);
  if (!a) return { ok: false, status: 'vedlegget finnes ikke' };
  return fetch(a.url, { headers: { ...h, Accept: 'application/octet-stream' } });
}
if (process.argv[2] !== '--liste') {
  for (const [navn, g] of Object.entries(GRATIS)) {
    if (existsSync(join(EKSTERNE, g.fil))) continue;
    mkdirSync(EKSTERNE, { recursive: true });
    const r = await hentVedlegg(g.vedlegg);
    if (!r.ok) { console.error(`Kunne ikke laste ned ${navn} (${r.status}) — suiten som trenger den, blir rød.`); continue; }
    const data = Buffer.from(await r.arrayBuffer());
    const sum = createHash('sha256').update(data).digest('hex');
    if (sum !== g.sha256) { console.error(`${navn}: feil SHA-256 (${sum}) — ikke pakket ut.`); continue; }
    const zip = join(EKSTERNE, `${navn}.zip`);
    writeFileSync(zip, data);
    const ut = process.platform === 'win32'
      ? spawnSync(join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'tar.exe'), ['-xf', zip, '-C', EKSTERNE], { stdio: 'inherit' })
      : spawnSync('unzip', ['-q', '-o', zip, '-d', EKSTERNE], { stdio: 'inherit' });
    rmSync(zip, { force: true });
    if (ut.status !== 0) console.error(`${navn}: kunne ikke pakke ut.`);
  }
}
const eksterne =existsSync(EKSTERNE) ? readdirSync(EKSTERNE, { withFileTypes: true }).filter(d => d.isDirectory()).map(d => d.name) : [];
mkdirSync(LOGG, { recursive: true });

// Raskeste og mest grunnleggende først; hovedsuitens deler før de nyere.
const REKKEFOLGE = [
  'frakt-beregning', 'frakt-validering', 'frakt-holio', 'kupong', 'rate-limit', 'sporing-og-secret', 'admin',
  'admin-js', 'revalidering', 'bilder-og-sider', 'forside', 'kategorirad', 'cargonizer', 'betaling', 'kortbetaling', 'belopssikring', 'moduler', 'tellix', 'tellix-kunder', 'henting', 'henting-stengt', 'henting-ukedagsregler', 'lagring', 'kategorivelger', 'kundegrupper', 'helsebygget', 'leveringsregler', 'mal', 'wolt-gavekort', 'instagram', 'faktura', 'flytting', 'soknad', 'bedriftskunder', 'passordlenker', 'helsesjekk', 'velkomst-woo', 'faktura-kasse', 'orgnr-kasse', 'wolt-status', 'bedriftspakker', 'bp-oppfolging', 'bp-egen', 'meta-oppslag', 'sesong-kontakt', 'innhold', 'meny-kategorier', 'kundesjekk', 'tellix-tidsgrense', 'kolleger', 'b2b-lagre', 'henteblokk', 'hovedside', 'enkel-meny', 'henteblokk-yaymail', 'nettside', 'design', 'leveringstider', 'nettside-mal', 'lager-storrelser', 'lager-reservasjon', 'egne-blokker', 'hodelos', 'oversikt', 'oversikt-hpos', 'hovedside-hpos', 'test-secret', 'klargjor', 'tilvalg',
];
// Suiter som må ha flere PHP-arbeidere (se startServer).
const SAMTIDIGE = { 'lager-reservasjon': '3' };
const finnes = readdirSync(join(HER, 'suiter')).filter(f => f.endsWith('.mjs')).map(f => f.slice(0, -4));
const ukjente = finnes.filter(s => !REKKEFOLGE.includes(s));
const alle = [...REKKEFOLGE.filter(s => finnes.includes(s)), ...ukjente.sort()];
// `node kjor.mjs --liste`: suitene som JSON i rekkefølgen over (til GitHub Actions).
if (process.argv[2] === '--liste') { console.log(JSON.stringify(alle)); process.exit(0); }
const valgt = process.argv.slice(2);
const feilNavn = valgt.filter(s => !finnes.includes(s));
if (feilNavn.length) { console.error('Ukjent suite:', feilNavn.join(', '), '\nFinnes:', alle.join(', ')); process.exit(2); }
const suiter = valgt.length ? alle.filter(s => valgt.includes(s)) : alle;

const req = createRequire(import.meta.url);
const cliPakke = req.resolve('@wp-playground/cli/package.json');
const cliBin = (() => { const b = JSON.parse(readFileSync(cliPakke, 'utf8')).bin; return join(dirname(cliPakke), typeof b === 'string' ? b : Object.values(b)[0]); })();

const gb = n => (n / 1024 ** 3).toFixed(1);
const portLedig = () => new Promise(res => {
  const s = connect(PORT, '127.0.0.1');
  s.once('connect', () => { s.destroy(); res(false); });
  s.once('error', () => res(true));
});
const vent = ms => new Promise(r => setTimeout(r, ms));

function drep(barn) {
  if (!barn || barn.exitCode !== null) return;
  if (process.platform === 'win32') spawnSync('taskkill', ['/pid', String(barn.pid), '/T', '/F'], { stdio: 'ignore' });
  else try { process.kill(-barn.pid, 'SIGTERM'); } catch { barn.kill('SIGTERM'); }
}

async function startServer(suite) {
  for (let i = 0; i < 30 && !(await portLedig()); i++) await vent(1000);
  if (!(await portLedig())) throw new Error(`port ${PORT} er opptatt`);
  const logg = createWriteStream(join(LOGG, `${suite}.server.txt`));
  // PG_WORKERS=2 når maskinen har lite ledig minne (Playground bruker seks som standard).
  // ⚠ Suiter som tester SAMTIDIGHET trenger flere arbeidere uansett: med én tar
  // serveren ett kall om gangen, og testen ville vist ingenting (1.4.59).
  const antall = SAMTIDIGE[suite] ?? (/^\d+$/.test(process.env.PG_WORKERS || '') ? process.env.PG_WORKERS : null);
  const arbeidere = antall ? [`--workers=${antall}`] : [];
  const server = spawn(process.execPath, [cliBin, 'server', `--port=${PORT}`, ...arbeidere,
    '--mount-dir', REPO, '/wordpress/wp-content/plugins/amendo-settings',
    '--mount-dir', join(HER, 'mu'), '/wordpress/wp-content/mu-plugins',
    ...eksterne.flatMap(d => ['--mount-dir', join(EKSTERNE, d), `/wordpress/wp-content/plugins/${d}`]),
    `--blueprint=${join(HER, 'blueprint.json')}`,
  ], { cwd: HER, detached: process.platform !== 'win32' });
  server.stdout.pipe(logg); server.stderr.pipe(logg);
  await new Promise((res, rej) => {
    const tid = setTimeout(() => rej(new Error('serveren ble ikke klar innen 10 min')), 600_000);
    const se = d => { if (/^Ready!/m.test(String(d))) { clearTimeout(tid); res(); } };
    server.stdout.on('data', se); server.stderr.on('data', se);
    server.once('exit', k => { clearTimeout(tid); rej(new Error(`serveren stoppet (kode ${k}) — se logg/${suite}.server.txt`)); });
  });
  return server;
}

function kjorSuite(suite) {
  return new Promise(res => {
    const logg = createWriteStream(join(LOGG, `${suite}.txt`));
    const p = spawn(process.execPath, [join(HER, 'suiter', `${suite}.mjs`)], { cwd: HER, env: { ...process.env, PG_URL: `http://127.0.0.1:${PORT}` } });
    let ut = '';
    const ta = d => { ut += d; logg.write(d); process.stdout.write(d); };
    p.stdout.on('data', ta); p.stderr.on('data', ta);
    p.once('exit', kode => { logg.end(); res({ kode, ut }); });
  });
}

const resultater = [];
let server = null;
const rydd = () => { drep(server); server = null; };
process.on('SIGINT', () => { rydd(); process.exit(130); });

for (const suite of suiter) {
  const start = Date.now();
  console.log(`\n=== ${suite}   (ledig minne ${gb(freemem())} av ${gb(totalmem())} GB)`);
  let rad = { suite, ok: 0, feil: 0, status: 'krasjet', merknad: '' };
  try {
    server = await startServer(suite);
    const { kode, ut } = await kjorSuite(suite);
    const m = [...ut.matchAll(/(\d+) ok, (\d+) feil/g)].at(-1);
    if (m) {
      rad.ok = Number(m[1]); rad.feil = Number(m[2]);
      rad.status = rad.feil === 0 && kode === 0 ? 'grønn' : 'rød';
    } else {
      rad.merknad = `ingen «N ok, M feil» (kode ${kode}) — se logg/${suite}.txt`;
    }
  } catch (e) {
    rad.merknad = e.message;
  } finally {
    rydd();
    for (let i = 0; i < 30 && !(await portLedig()); i++) await vent(1000);
  }
  rad.tid = Math.round((Date.now() - start) / 1000) + ' s';
  resultater.push(rad);
}

const kol = ['suite', 'ok', 'feil', 'status', 'tid', 'merknad'];
const bredde = kol.map(k => Math.max(k.length, ...resultater.map(r => String(r[k] ?? '').length)));
const linje = r => kol.map((k, i) => String(r[k] ?? '').padEnd(bredde[i])).join('  ').trimEnd();
console.log('\n' + linje(Object.fromEntries(kol.map(k => [k, k]))));
console.log(bredde.map(b => '-'.repeat(b)).join('  '));
resultater.forEach(r => console.log(linje(r)));
const sum = resultater.reduce((s, r) => ({ ok: s.ok + r.ok, feil: s.feil + r.feil }), { ok: 0, feil: 0 });
const alleGronne = resultater.every(r => r.status === 'grønn');
console.log(`\nTotalt: ${sum.ok} ok, ${sum.feil} feil — ${alleGronne ? 'ALT GRØNT' : 'IKKE GRØNT'}`);
process.exit(alleGronne ? 0 : 1);
