// 1.4.58 (bestilt av retail-malen, godkjent av Bendik 22.12.2026):
// GET /amendo-settings/v1/lager/storrelser — produkt-ID → størrelsene på
// lager, for alle publiserte variable produkter, mellomlagret og bygget på
// nytt av én jobb 1 minutt etter at lageret endres.
// Se includes/lager-storrelser.php.
//
// Produktene, mellomlageret og endringene i mu/v1458-test.php, siden fra
// mu/v1414-test.php, options fra mu/v1454-test.php.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { B, REPO, get, sjekk, ferdig } from '../lib/felles.mjs';

const J = JSON.stringify;
const ADRESSE = B + '/amendo-settings/v1/lager/storrelser';
const hent = async (headers = {}) => {
  const r = await fetch(ADRESSE, { headers });
  const tekst = await r.text();
  let j = null; try { j = JSON.parse(tekst); } catch {}
  return { status: r.status, h: r.headers, j, tekst };
};
const bygg = (body = {}) => get('/amendo-test/v1/v1458-bygg', body);
const endre = body => get('/amendo-test/v1/v1458-endre', body);
const side = async () => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
const sett = options => get('/amendo-test/v1/v1454-sett', { options });
const MONSTER = '/^(pa_)?(str|st(ø|o|oe)rrelser?|sizes?)($|[\\s-])/u';

// ── Mønsteret ───────────────────────────────────────────────────────────────
console.log('Hva er størrelse (samme mønster som retail-malen)');
// Direkte i PHP: sakene står i mu/v1458-test.php, ingenting sendes med
// forespørselen (i 51035477349 og 51039072468 kom kroppen aldri fram).
const fast = await get('/amendo-test/v1/v1458-monster-fast');
sjekk('PHP: alle 28 sakene kjørt', Array.isArray(fast) && fast.length === 28, fast);
for (const k of Array.isArray(fast) ? fast : []) {
  sjekk(`PHP ${J(k.slug || k.navn)}${k.slug && k.navn ? ' / ' + J(k.navn) : ''} → ${k.forventet ? 'størrelse' : 'ikke størrelse'}`, k.svar === k.forventet, k);
}
// Det samme mønsteret i JavaScript, lest ordrett fra PHP-kildekoden — slik
// retail-malen kjører det (dekodet, trimmet, små bokstaver nb).
const kildeM = readFileSync(resolve(REPO, 'includes/lager-storrelser.php'), 'utf8').match(/const AMENDO_STORRELSE_MONSTER = '\/(.+)\/u';/);
const re = kildeM ? new RegExp(kildeM[1], 'u') : null;
const norm = t => t.replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').replace(/\s+/gu, ' ').trim().toLocaleLowerCase('nb');
sjekk('JS: mønsteret lest fra kildekoden', re !== null);
for (const [navn, forventet] of [['Størrelse', true], ['pa_storrelse', true], ['Størrelser 1', true], ['Str STUDIO/GOZZIP', true], ['Stropp', false]]) {
  sjekk(`JS «${navn}» → ${forventet ? 'størrelse' : 'ikke størrelse'}`, re !== null && re.test(norm(navn)) === forventet);
}
// Diagnose av ruta med JSON-kropp (ingen sjekk): hva PHP faktisk fikk.
const diag = await get('/amendo-test/v1/v1458-monster', { tekster: [{ slug: 'pa_storrelse', navn: 'Størrelse' }] });
console.log('  (diagnose /v1458-monster med kropp:', J(diag) + ')');

// ── Svaret ──────────────────────────────────────────────────────────────────
console.log('\nSvaret');
const d = await get('/amendo-test/v1/v1458-data');
sjekk('testdata laget', d.enkel?.id > 0 && d.to?.id > 0, d);
await bygg({ nullstill: true });
let b = await bygg();
sjekk('ingenting lagret før første kall', b.lagret === null);
let h = await hent();
sjekk('første kall uten mellomlager: 200, bygget i kallet', h.status === 200 && h.j !== null, [h.status, h.tekst.slice(0, 200)]);
sjekk('feltene i rekkefølge: versjon, generert, attributter, produkter, flere_storrelser', J(Object.keys(h.j)) === J(['versjon', 'generert', 'attributter', 'produkter', 'flere_storrelser']), Object.keys(h.j));
sjekk('versjon: 12 heksadesimale tegn', /^[0-9a-f]{12}$/.test(h.j.versjon), h.j.versjon);
sjekk('generert: ISO 8601 med tidssone', /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/.test(h.j.generert), h.j.generert);
b = await bygg();
sjekk('lagret uten autoload', b.lagret?.versjon === h.j.versjon && ['no', 'off'].includes(b.autoload), [b.lagret?.versjon, b.autoload]);
const tid1 = b.lagret.tid;

const P = h.j.produkter;
const forventet = {
  enkel: ['XS', 'M'],
  alle: ['S', 'M', 'L'],
  utsolgt: [],
  studio: ['2(42/44)'],
  storrelser1: ['38'],
  entitet: ['S & M'],
  lokal: ['M', 'L'],
  lokal_str: ['42'],
  to: ['M', '1(38/40)'],
  ikke_variasjon: ['S', 'M'],
};
const forklaring = {
  enkel: 'på lager + restordre; utsolgt, privat variant og variant uten pris teller ikke; termenes rekkefølge, ikke produktets',
  alle: 'variant med «Alle» størrelser = alle produktets størrelser',
  utsolgt: 'ingen på lager = []',
  studio: '«Str STUDIO/GOZZIP» er størrelse; visningsnavnet',
  storrelser1: '«Størrelser 1» er størrelse',
  entitet: 'HTML-dekodet («S &amp; M» → «S & M»)',
  lokal: 'lokalt attributt «Size», variant med «l» treffer «L», i produktets rekkefølge',
  lokal_str: 'lokalt «STR EU»',
  to: 'to størrelsesattributter: slått sammen i attributtenes rekkefølge (som retail-malen)',
  ikke_variasjon: 'størrelse som ikke brukes til varianter: alle verdiene når en variant er på lager',
};
for (const [k, v] of Object.entries(forventet)) {
  sjekk(`${k}: ${J(v)} — ${forklaring[k]}`, J(P[String(d[k].id)]) === J(v), P[String(d[k].id)]);
}
for (const [k, hvorfor] of [['stropp', '«Stropp» er ikke størrelse'], ['farge', 'bare farge'], ['kladd', 'kladd'], ['enkeltprodukt', 'ikke variabelt']]) {
  sjekk(`${k} er ikke med (${hvorfor})`, !(String(d[k].id) in P), P[String(d[k].id)]);
}
sjekk('flere_storrelser: produktet med to størrelsesattributter, med navnene', J(h.j.flere_storrelser[String(d.to.id)]) === J(['Størrelse', 'Str STUDIO/GOZZIP']), h.j.flere_storrelser);
sjekk('flere_storrelser: ingen av de andre', Object.keys(forventet).filter(k => k !== 'to').every(k => !(String(d[k].id) in h.j.flere_storrelser)));
const A = Object.fromEntries(h.j.attributter.map(a => [a.slug, a]));
sjekk('attributter: slug, navn og antall produkter', J(A.pa_storrelse) === J({ slug: 'pa_storrelse', navn: 'Størrelse', produkter: 6 }) && A['pa_str-studio-gozzip']?.produkter === 2 && A['pa_str-studio-gozzip']?.navn === 'Str STUDIO/GOZZIP' && A['pa_storrelser-1']?.navn === 'Størrelser 1' && A.size?.navn === 'Size' && A['str-eu']?.navn === 'STR EU', h.j.attributter);
sjekk('ingen kundedata eller andre produktfelter i svaret', !/pris|price|navn":"Test|sku|stock_quantity|email|epost/i.test(J(P)) && !/Test 1458/.test(h.tekst));

// ── Hodene og 304 ───────────────────────────────────────────────────────────
console.log('\nETag og 304');
const etag = `"${h.j.versjon}"`;
sjekk('ETag = "versjon"', h.h.get('etag') === etag, h.h.get('etag'));
sjekk('ingen mellomlagring i nettleser/CDN (no-cache som resten av navnerommet)', /no-cache/.test(h.h.get('cache-control') || ''), h.h.get('cache-control'));
let n = await hent({ 'If-None-Match': etag });
sjekk('If-None-Match med versjonen: 304 uten innhold', n.status === 304 && n.tekst === '', [n.status, n.tekst.slice(0, 80)]);
n = await hent({ 'If-None-Match': 'W/' + etag });
sjekk('svak ETag (W/): 304', n.status === 304, n.status);
n = await hent({ 'If-None-Match': '"annen", ' + etag });
sjekk('liste med versjonen: 304', n.status === 304, n.status);
n = await hent({ 'If-None-Match': '"000000000000"' });
sjekk('annen versjon: 200 med hele svaret', n.status === 200 && n.j?.versjon === h.j.versjon, n.status);
b = await bygg();
sjekk('kallene bygger ikke på nytt (samme tid, ingen jobb)', b.lagret.tid === tid1 && b.om === null, [b.lagret.tid, tid1, b.om]);

await sett({ amendo_kasse_test_secret: 't'.repeat(64) });
n = await hent({ 'X-Amendo-Secret': 't'.repeat(64), 'X-Amendo-Kasse-Secret': 't'.repeat(64) });
sjekk('åpen GET: også med test-secreten i headerne (Vercel Preview)', n.status === 200 && n.j?.versjon === h.j.versjon, n.status);
await sett({ amendo_kasse_test_secret: null });
const settings = await (await fetch(B + '/amendo-settings/v1/settings')).text();
const regler = await (await fetch(B + '/amendo-settings/v1/leveringsregler')).text();
sjekk('ikke i /settings eller /leveringsregler', !/flere_storrelser|lager\/storrelser/.test(settings + regler));

// ── Endringer: én jobb om 1 minutt, forrige svar mens den venter ───────────
console.log('\nEndringer');
const [xs] = d.enkel.varianter;
let e = await endre({ type: 'lager', id: xs, verdi: 'outofstock' });
sjekk('lagerstatus endret (WooCommerce): jobb planlagt om ≤ 60 s', e.om !== null && e.om > 0 && e.om <= 60 && e.hendelser === 1, e);
h = await hent();
sjekk('mens jobben venter: forrige svar (XS står)', h.status === 200 && h.j.versjon === JSON.parse(etag) && J(h.j.produkter[String(d.enkel.id)]) === J(['XS', 'M']), h.j.produkter[String(d.enkel.id)]);
b = await bygg({ kjor: true });
h = await hent();
sjekk('etter jobben: XS borte, ny versjon', J(h.j.produkter[String(d.enkel.id)]) === J(['M']) && h.j.versjon !== JSON.parse(etag), [h.j.produkter[String(d.enkel.id)], h.j.versjon]);
const v2 = h.j.versjon;
b = await bygg({ kjor: true });
sjekk('nytt bygg uten endring: samme versjon (ETag står)', b.lagret.versjon === v2, [b.lagret.versjon, v2]);

e = await endre({ type: 'lager_to', ider: [d.enkel.varianter[1], d.alle.varianter[0]], verdi: ['instock', 'outofstock'] });
sjekk('to endringer i samme kall: én jobb', e.hendelser === 1 && e.om !== null, e);
e = await endre({ type: 'meta', id: xs, nokkel: '_stock_status', verdi: 'instock' });
sjekk('_stock_status skrevet rett med update_post_meta (synk-tillegg): jobb', e.om !== null && e.hendelser === 1, e);
e = await endre({ type: 'meta', id: xs, nokkel: '_price', verdi: '' });
sjekk('_price endret: jobb', e.om !== null, e);
e = await endre({ type: 'meta', id: xs, nokkel: '_test_1458', verdi: 'x' });
sjekk('annen meta: ingen jobb', e.om === null && e.hendelser === 0, e);
e = await endre({ type: 'ingenting' });
sjekk('ingen endring: ingen jobb', e.om === null, e);
b = await bygg({ kjor: true });
h = await hent();
sjekk('etter jobben: S på lager igjen (variant 2), XS uten pris teller ikke, «alle» utsolgt', J(h.j.produkter[String(d.enkel.id)]) === J(['S', 'M']) && J(h.j.produkter[String(d.alle.id)]) === J([]), [h.j.produkter[String(d.enkel.id)], h.j.produkter[String(d.alle.id)]]);

e = await endre({ type: 'papirkurv', id: d.studio.id });
sjekk('produkt i papirkurven: jobb', e.om !== null, e);
e = await endre({ type: 'term', tax: 'pa_storrelse', fra: 'M', verdi: 'Medium' });
sjekk('størrelse omdøpt: jobb', e.om !== null, e);
b = await bygg({ kjor: true });
h = await hent();
sjekk('etter jobben: produktet i papirkurven er ute, nytt navn på størrelsen', !(String(d.studio.id) in h.j.produkter) && J(h.j.produkter[String(d.enkel.id)]) === J(['S', 'Medium']), [String(d.studio.id) in h.j.produkter, h.j.produkter[String(d.enkel.id)]]);
e = await endre({ type: 'gjenopprett', id: d.studio.id });
e = await endre({ type: 'term', tax: 'pa_storrelse', fra: 'Medium', verdi: 'M' });
await bygg({ kjor: true });

// ── 1.4.60: butikk uten størrelser (Playlot selger kort) ────────────────────
console.log('\nButikk uten størrelser: lagerendringer bygger ikke');
let u = await get('/amendo-test/v1/v1460-uten-storrelser');
sjekk('lagret svar med 0 produkter = «uten størrelser»', u.uten === true, u);
for (const [navn, body] of [
  ['lagerstatus (WooCommerce, som Tellix-synken)', { type: 'lager', id: xs, verdi: 'outofstock' }],
  ['lagerstatus tilbake', { type: 'lager', id: xs, verdi: 'instock' }],
  ['_stock_status med update_post_meta', { type: 'meta', id: xs, nokkel: '_stock_status', verdi: 'outofstock' }],
  ['_stock med update_post_meta', { type: 'meta', id: xs, nokkel: '_stock', verdi: '7' }],
  ['_price med update_post_meta', { type: 'meta', id: xs, nokkel: '_price', verdi: '123' }],
  ['pris (WooCommerce)', { type: 'pris', id: xs, verdi: '199' }],
  ['produkt i papirkurven', { type: 'papirkurv', id: d.studio.id }],
]) {
  e = await endre(body);
  sjekk(`uten størrelser, ${navn}: ingen jobb`, e.om === null && e.hendelser === 0, e);
}
for (const [navn, body] of [
  ['produkt publisert igjen (fra papirkurven)', { type: 'gjenopprett', id: d.studio.id }],
  ['_product_attributes endret', { type: 'meta', id: xs, nokkel: '_product_attributes', verdi: 'x1460' }],
  ['attribute_* på en variant', { type: 'meta', id: xs, nokkel: 'attribute_test1460', verdi: 'y' }],
  ['størrelse omdøpt (pa_-term)', { type: 'term', tax: 'pa_storrelse', fra: 'M', verdi: 'Medium' }],
]) {
  await get('/amendo-test/v1/v1460-uten-storrelser');
  e = await endre(body);
  sjekk(`uten størrelser, ${navn}: kan gi en størrelse → jobb`, e.om !== null && e.hendelser === 1, e);
}
await get('/amendo-test/v1/v1460-uten-storrelser');
e = await endre({ type: 'term', tax: 'pa_storrelse', fra: 'Medium', verdi: 'M' });
await endre({ type: 'meta', id: xs, nokkel: '_stock_status', verdi: 'instock' });
await endre({ type: 'pris', id: xs, verdi: '' });
await bygg({ nullstill: true });
e = await endre({ type: 'lager', id: xs, verdi: 'instock' });
sjekk('aldri bygget: en lagerendring gir jobb som før (første bygg avgjør)', e.om !== null && e.hendelser === 1, e);
b = await bygg({ kjor: true });
sjekk('bygget med størrelsene igjen: ikke «uten»', b.lagret?.antall > 0, b.lagret?.antall);
e = await endre({ type: 'meta', id: xs, nokkel: '_stock_status', verdi: 'outofstock' });
sjekk('med størrelser: lagerendring gir jobb som før', e.om !== null && e.hendelser === 1, e);
await endre({ type: 'meta', id: xs, nokkel: '_stock_status', verdi: 'instock' });
await bygg({ kjor: true });

// ── Gammelt svar, lås ───────────────────────────────────────────────────────
console.log('\nGammelt svar og lås');
b = await bygg({ alder: 30 * 60 });
h = await hent();
b = await bygg();
sjekk('30 minutter gammelt: ingen jobb', h.status === 200 && b.om === null, b.om);
b = await bygg({ alder: 61 * 60 });
h = await hent();
b = await bygg();
sjekk('over en time gammelt: svaret med en gang, og en jobb (fanger skriving rett i databasen)', h.status === 200 && b.om !== null && b.lagret.tid < Date.now() / 1000 - 3600, [h.status, b.om]);

await bygg({ nullstill: true, las: 0 });
h = await hent();
sjekk('ingenting lagret og en annen bygger: 503 med Retry-After', h.status === 503 && h.j?.code === 'amendo_lager_bygges' && h.h.get('retry-after') === '10', [h.status, h.j, h.h.get('retry-after')]);
b = await bygg();
sjekk('låsen står, ingenting bygget', b.lagret === null && b.las !== null);
await bygg({ las: 10 * 60 });
h = await hent();
b = await bygg();
sjekk('lås fra et bygg som døde (10 min): bygges, låsen fjernet', h.status === 200 && b.lagret !== null && b.las === null, [h.status, b.las]);

// ── Aldri per produkt ───────────────────────────────────────────────────────
console.log('\nBygget: like mange spørringer uansett antall produkter');
const q1 = (await bygg({ kjor: true })).sporringer;
const for_ = Object.keys((await hent()).j.produkter).length;
await get('/amendo-test/v1/v1458-flere', { antall: 15 });
const b2 = await bygg({ kjor: true });
const etter = Object.keys((await hent()).j.produkter).length;
sjekk('15 nye produkter med varianter: med i svaret', etter === for_ + 15, [for_, etter]);
// Per produkt eller variant ville gitt minst 15 flere; ±2 er WordPress sine egne oppslag (cache).
sjekk(`like mange databasespørringer (${q1} → ${b2.sporringer}, ±2)`, q1 > 0 && Math.abs(b2.sporringer - q1) <= 2, [q1, b2.sporringer]);

// ── Admin og Oversikt ───────────────────────────────────────────────────────
console.log('\nAdmin og Oversikt');
let html = await side();
const kort = html.slice(html.indexOf('id="lager-storrelser"'), html.indexOf('id="lager-storrelser"') + 3000);
sjekk('kortet «Størrelser på lager» i Produktvisning', html.indexOf('id="lager-storrelser"') > html.indexOf('id="tab-produktvisning"') && /<h2>Størrelser på lager<\/h2>/.test(kort));
sjekk('status: sist bygget og antall produkter', /Sist bygget \d{1,2}\.\d{1,2}\.\d{4} \d\d:\d\d · \d+ produkter med størrelse/.test(kort), kort.slice(0, 600));
sjekk('produktet med to størrelsesattributter står med navnene og lenke', /⚠ 1 produkter har flere størrelsesattributter/.test(kort) && /post\.php\?post=\d+(&|&amp;|&#038;)action=edit/.test(kort) && kort.includes('Test 1458 to størrelser') && kort.includes('Størrelse, Str STUDIO/GOZZIP'), kort.slice(0, 1200));
const o = await get('/amendo-test/v1/v1458-oversikt');
sjekk('Oversikt (C): registrert, «mangler» med produktet', o.registrert === true && o.sjekk.status === 'mangler' && o.sjekk.antall === 1 && /Test 1458 to størrelser: Størrelse, Str STUDIO\/GOZZIP/.test(o.sjekk.linjer?.[0]?.tekst || ''), o);
await bygg({ nullstill: true });
html = await side();
sjekk('ikke bygget ennå: sagt i kortet', /Ikke bygget ennå/.test(html));
const o2 = await get('/amendo-test/v1/v1458-oversikt');
sjekk('Oversikt: skjult når ingenting er bygget', o2.sjekk.status === 'skjult', o2.sjekk);

// ── Kildekoden ──────────────────────────────────────────────────────────────
console.log('\nKildekoden');
const kilde = readFileSync(resolve(REPO, 'includes/lager-storrelser.php'), 'utf8');
const kode = kilde.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
sjekk('mønsteret er nøyaktig det retail-malen har', kilde.includes(`const AMENDO_STORRELSE_MONSTER = '${MONSTER}';`));
sjekk('ingen wc_get_product() per variant', !/wc_get_product\s*\(/.test(kode));
sjekk('ingen logging', !/error_log|wc_get_logger|amendo_logg/.test(kode));
sjekk('ingen butikknavn', !/lille ?lone|emmk|garçon|garcon|aanerud|playlot/i.test(kilde));
sjekk('åpen GET (permission_callback __return_true), bare GET', /'\/lager\/storrelser',\s*\[\s*'methods'\s*=>\s*'GET'/.test(kode) && /'permission_callback'\s*=>\s*'__return_true'/.test(kode));

ferdig();
