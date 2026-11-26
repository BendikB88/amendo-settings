// 1.4.50: GET /amendo-settings/v1/b2b/kolleger/{user_id} — alle kontoer med
// samme billing_org_number som brukeren (id, navn, e-post, rolle, siste
// betalte ordre), høyst 200, ett oppslag rett på metaen. Kontoene og ordrene
// lages i mu/v1450-kolleger-test.php. Se includes/moduler/b2b-kolleger.php.
//
// ⚠ Moduler lastes når pluginen lastes: tilstanden settes i ett kall og
// sjekkes i det neste.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { B, REPO, get, sjekk, ferdig } from '../lib/felles.mjs';

const SECRET = 'kolleger-hemmelig-1450';
const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const opt = o => get('/amendo-test/v1/opt', o);
const oppsett = kontoer => get('/amendo-test/v1/v1450-kolleger-oppsett', { kontoer });
const rute = async (id, headers = { 'X-Amendo-Secret': SECRET }) => {
  const r = await fetch(B + '/amendo-settings/v1/b2b/kolleger/' + id, { headers });
  const tekst = await r.text();
  let json = null; try { json = JSON.parse(tekst); } catch {}
  return { status: r.status, json, tekst, h: r.headers };
};

await get('/amendo-test/v1/setup');
await opt({ amendo_kasse_secret: SECRET });
await klargjor({ moduler: ['b2b'] });

const A = '911222333';
const K = await oppsett([
  { nokkel: 'kari', epost: 'kari@kolleger.test', fornavn: 'Kari', etternavn: 'Nordmann', meta: { billing_org_number: A },
    ordrer: [
      { status: 'processing', dato: '2026-03-01T10:00:00+00:00' },
      { status: 'completed', dato: '2026-05-10T12:00:00+00:00' },
      // Nyere, men ikke betalt / ikke en ordre lenger: teller ikke.
      { status: 'pending', dato: '2026-11-01T10:00:00+00:00' },
      { status: 'cancelled', dato: '2026-11-02T10:00:00+00:00' },
      { status: 'failed', dato: '2026-11-03T10:00:00+00:00' },
      { status: 'completed', dato: '2026-11-04T10:00:00+00:00', slett: true },
    ] },
  // Org.nr med mellomrom, navnet bare i fakturaadressen.
  { nokkel: 'ola', epost: 'ola@kolleger.test', meta: { billing_org_number: '911 222 333', billing_first_name: 'Ola', billing_last_name: 'Hansen' },
    ordrer: [{ status: 'on-hold', dato: '2026-06-01T08:30:00+00:00' }] },
  // Bare visningsnavn, annen rolle, ingen ordrer.
  { nokkel: 'sub', epost: 'sub@kolleger.test', rolle: 'subscriber', meta: { billing_org_number: A } },
  // Ikke kolleger: annet org.nr, søknad som venter, avvist, ingen org.nr.
  { nokkel: 'annen', epost: 'annen@kolleger.test', fornavn: 'Annen', etternavn: 'Bedrift', meta: { billing_org_number: '999888777' },
    ordrer: [{ status: 'completed', dato: '2026-11-10T10:00:00+00:00' }] },
  { nokkel: 'soknad', epost: 'soknad@kolleger.test', meta: { _orgnr_soknad: A, _b2b_status: 'venter' } },
  { nokkel: 'avvist', epost: 'avvist@kolleger.test', meta: { _b2b_avvist_orgnr: A, _b2b_status: 'avvist' } },
  { nokkel: 'uten', epost: 'uten@kolleger.test', fornavn: 'Uten', etternavn: 'Orgnr' },
  { nokkel: 'kort', epost: 'kort@kolleger.test', meta: { billing_org_number: '91122' } },
]);
sjekk('testkontoene er laget', K.kari?.id && K.sub?.id && K.kort?.id, K);

// ── Tilgang ─────────────────────────────────────────────────────────────────
console.log('\nTilgang');
let r = await rute(K.kari.id, {});
sjekk('uten X-Amendo-Secret: avvist, ingen kolleger', r.status === 401 || r.status === 403, [r.status, r.tekst.slice(0, 200)]);
sjekk('… og ingen navn eller e-post i svaret', !/kolleger\.test|Nordmann/.test(r.tekst));
r = await rute(K.kari.id, { 'X-Amendo-Secret': 'feil' });
sjekk('feil secret: avvist', r.status === 401 || r.status === 403, r.status);
await opt({ amendo_kasse_secret: '' });
r = await rute(K.kari.id, { 'X-Amendo-Secret': '' });
sjekk('tom secret på serveren: avvist (fail-closed)', r.status !== 200 && !/kolleger\.test/.test(r.tekst), r.status);
await opt({ amendo_kasse_secret: SECRET });

// ── Svaret ──────────────────────────────────────────────────────────────────
console.log('\nKollegene');
r = await rute(K.kari.id);
const L = r.json?.kolleger || [];
sjekk('200 med orgnr, kolleger og avkortet', r.status === 200 && r.json?.orgnr === A && Array.isArray(r.json?.kolleger) && r.json?.avkortet === false, r.json);
sjekk('de tre med org.nr-et, brukeren selv med, sortert på ID', JSON.stringify(L.map(k => k.id)) === JSON.stringify([K.kari.id, K.ola.id, K.sub.id]), L.map(k => k.id));
sjekk('feltene er id, navn, epost, rolle, siste_ordre', L.every(k => JSON.stringify(Object.keys(k)) === JSON.stringify(['id', 'navn', 'epost', 'rolle', 'siste_ordre'])), L[0]);
const kari = L.find(k => k.id === K.kari.id), ola = L.find(k => k.id === K.ola.id), sub = L.find(k => k.id === K.sub.id);
sjekk('navn fra fornavn + etternavn', kari?.navn === 'Kari Nordmann' && kari?.epost === 'kari@kolleger.test', kari);
sjekk('navn fra fakturaadressen når profilen ikke har navn', ola?.navn === 'Ola Hansen', ola);
sjekk('ellers visningsnavnet', sub?.navn === K.sub.visningsnavn && sub.navn !== '', [sub, K.sub]);
sjekk('rolle: customer og subscriber', kari?.rolle === 'customer' && sub?.rolle === 'subscriber', [kari?.rolle, sub?.rolle]);
sjekk('siste_ordre = nyeste betalte (completed 10.05), ikke pending/cancelled/failed/papirkurv', /^2026-05-10T12:00:00/.test(kari?.siste_ordre || ''), kari?.siste_ordre);
sjekk('on-hold teller (01.06)', /^2026-06-01T08:30:00/.test(ola?.siste_ordre || ''), ola?.siste_ordre);
sjekk('uten ordrer: siste_ordre null', sub?.siste_ordre === null, sub);
sjekk('siste_ordre er ISO 8601 med tidssone', /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/.test(kari?.siste_ordre || ''), kari?.siste_ordre);
sjekk('ingen fra et annet org.nr, søknad som venter eller avvist', !/annen@|soknad@|avvist@|uten@|kort@/.test(r.tekst));
r = await rute(K.ola.id);
sjekk('samme liste fra kontoen med mellomrom i org.nr-et', r.json?.orgnr === A && JSON.stringify(r.json.kolleger.map(k => k.id)) === JSON.stringify([K.kari.id, K.ola.id, K.sub.id]), r.json);
r = await rute(K.annen.id);
sjekk('annet org.nr: bare den kontoen, med sin ordre', r.json?.orgnr === '999888777' && r.json.kolleger.length === 1 && r.json.kolleger[0].id === K.annen.id && /^2026-11-10/.test(r.json.kolleger[0].siste_ordre), r.json);
r = await rute(K.annen.id);
sjekk('ingen mellomlagring (no-store)', /no-store/.test(r.h.get('cache-control') || ''), r.h.get('cache-control'));

console.log('\nTom liste');
for (const [n, navn] of [['uten', 'uten org.nr'], ['soknad', 'bare søknad som venter'], ['avvist', 'avvist'], ['kort', 'ugyldig org.nr (5 siffer)']]) {
  r = await rute(K[n].id);
  sjekk(`${navn}: 200, orgnr null, kolleger []`, r.status === 200 && r.json?.orgnr === null && Array.isArray(r.json?.kolleger) && r.json.kolleger.length === 0 && r.json.avkortet === false, r.json);
}
r = await rute(99999999);
sjekk('ukjent bruker: 200 med tom liste', r.status === 200 && r.json?.kolleger?.length === 0 && r.json?.orgnr === null, r.json);

// ── Maks 200, og ett oppslag uansett antall ────────────────────────────────
console.log('\nMaks 200');
const M = '922333444';
const mange = await get('/amendo-test/v1/v1450-kolleger-mange', { orgnr: M, antall: 205 });
r = await rute(mange.forste);
sjekk('205 kontoer: 200 i svaret, avkortet true', r.status === 200 && r.json?.kolleger?.length === 200 && r.json?.avkortet === true, [r.json?.kolleger?.length, r.json?.avkortet]);
sjekk('de 200 med lavest ID, i rekkefølge', r.json?.kolleger?.[0]?.id === mange.forste && r.json.kolleger.every((k, i, a) => i === 0 || k.id > a[i - 1].id), r.json?.kolleger?.slice(0, 2));
const faa = await get('/amendo-test/v1/v1450-kolleger-tell', { id: K.kari.id });
const mye = await get('/amendo-test/v1/v1450-kolleger-tell', { id: mange.forste });
sjekk('like mange databasespørringer for 3 og 200 kolleger (ingen spørring per konto)', faa.antall === 3 && mye.antall === 200 && mye.sporringer <= faa.sporringer + 2, [faa, mye]);

// ── Kildekoden ──────────────────────────────────────────────────────────────
console.log('\nKildekoden');
const kode = readFileSync(resolve(REPO, 'includes/moduler/b2b-kolleger.php'), 'utf8').replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
sjekk('ett oppslag på billing_org_number i usermeta (meta_key og meta_value)', /meta_key = 'billing_org_number' AND meta_value IN/.test(kode));
sjekk('ingen skanning: ikke get_users/WP_User_Query/wc_get_orders/get_posts', !/get_users\s*\(|WP_User_Query|wc_get_orders|get_posts\s*\(/.test(kode));
sjekk('ingen logging', !/error_log|wc_get_logger|amendo_tellix_logg/.test(kode));
sjekk('ingen butikknavn', !/garcon|garçon|aanerud|emmk|helsebygget/i.test(kode));

// ── B2B av ──────────────────────────────────────────────────────────────────
console.log('\nB2B av');
await klargjor({ moduler: [] });
r = await rute(K.kari.id);
sjekk('B2B av: ruten finnes ikke (404)', r.status === 404 && !/kolleger\.test/.test(r.tekst), r.status);
await klargjor({ moduler: ['b2b'] });
r = await rute(K.kari.id);
sjekk('B2B på igjen: ruten svarer', r.status === 200 && r.json?.kolleger?.length === 3, r.status);

ferdig();
