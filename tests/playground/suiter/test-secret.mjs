// 1.4.55: test-secreten for Vercel Preview (`amendo_kasse_test_secret`,
// includes/test-secret.php). Den gir tilgang til /frakt (X-Amendo-Kasse-Secret)
// og rabatt/kunde + rabatt/telefon (X-Amendo-Secret, bare fra det lagrede, uten
// Tellix og uten skriving), og 403 `amendo_test_secret_ikke_tillatt` på alt
// annet under amendo-settings/v1 som ikke er en åpen GET. Tellix-stubben med
// HTTP-simuleringen (mu/tellix-stub.php, mu/v1450-tlf-test.php) teller alle
// kall mot Tellix; resten i mu/v1455-test.php.
//
// ⚠ Moduler og stubben lastes når pluginen lastes: tilstanden settes i ett
// kall og sjekkes i det neste.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { B, REPO, get, frakt, sjekk, ferdig, klargjorFrakt } from '../lib/felles.mjs';

const KASSE = 'hemmelig-test-123'; // klargjorFrakt()
const opt = o => get('/amendo-test/v1/opt', o);
const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const oppsett = o => get('/amendo-test/v1/v1450-tlf-oppsett', o);
const bruker = (epost, meta) => get('/amendo-test/v1/bedrift-bruker', { epost, meta });
const tilstand = (nullstill = false) => get('/amendo-test/v1/v1455-tilstand', nullstill ? { nullstill: true } : undefined);
const meta = async epost => (await fetch(B + '/amendo-test/v1/v1455-meta&epost=' + encodeURIComponent(epost))).json();

/** Kall en rute under amendo-settings/v1 med headerne i `h`. */
const kall = async (metode, sti, h = {}, body) => {
  const r = await fetch(B + '/amendo-settings/v1/' + sti, {
    method: metode,
    headers: { 'content-type': 'application/json', ...h },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const tekst = await r.text();
  let json = null; try { json = JSON.parse(tekst); } catch {}
  return { status: r.status, json, tekst, h: r.headers };
};

// ── Oppsett ─────────────────────────────────────────────────────────────────
const ids = await klargjorFrakt();
const GRUPPER = [
  { id: 14, name: 'Bedriftskunder', discountPercent: 10 },
  { id: 4, name: 'NAV Lillestrøm', discountPercent: 40 },
];
const KUNDER = [
  { id: 'T2', uuid: 'U2', groupId: 4, email: 'nav@example.com', phone: '+4790000001', name: 'Ola Nordmann' },
  { id: 'T5', uuid: 'U5', groupId: 14, email: 'bedrift@example.com', phone: '+4790000005', name: 'Per Persen' },
];
await klargjor({ moduler: ['b2b', 'gavekort', 'wolt'], tellix: '1', grupper: GRUPPER, kunder: KUNDER, helsebygget: { 4: 40 }, sov: null, kast: null, rabattkast: null, api_feil: null, side: null, store_groups: null, kundegrupper: null, kundegrupper_ny: null, liste_slett: true, nullstill: true });
await oppsett({ http: null, sov: null, nede: null, frist: null, jobb_bort: true });
await bruker('+4790000001@dummy.com', { _tellixGroupId: '4' });
await bruker('lagret@example.com', { _tellixGroupId: '4', _tellixCustomerUuId: 'U2' });
// Tellix har gruppe 14 for denne, kontoen har ingenting lagret: rabatt/kunde
// med kasse-secreten SKRIVER gruppen og koblingen — test-secreten skal ikke.
await bruker('bedrift@example.com', {});

// Grunnlinjen med kasse-secreten fyller kopien av rabattlista og kundelista.
let r = await kall('GET', 'rabatt/telefon&nr=90000001', { 'X-Amendo-Secret': KASSE });
sjekk('grunnlinje: rabatt/telefon med kasse-secreten (gruppe 4, navn fra Tellix, uten kilde)', r.status === 200 && r.json?.gruppe_id === 4 && r.json?.fornavn === 'Ola' && !('kilde' in r.json), r.json);
const FASIT_TLF = r.json;

// ── Admin: «Generer ny», vist én gang ───────────────────────────────────────
console.log('\nAdmin: «Generer ny» og visning én gang');
const a = await get('/amendo-test/v1/v1455-admin');
for (const [k, v] of Object.entries(a.sjekker || {})) sjekk(k, v === true, v);
const TEST = a.secret;
sjekk('suiten har test-secreten', typeof TEST === 'string' && TEST.length === 64, TEST);
const MT = { 'X-Amendo-Secret': TEST };
const MTK = { 'X-Amendo-Kasse-Secret': TEST };

// Fra nå telles alle kall mot Tellix (HTTP-simuleringen logger hvert kall).
await oppsett({ http: '1', sov: '0', nede: null });
await tilstand(true);
const for0 = await tilstand();

// ── /frakt ──────────────────────────────────────────────────────────────────
console.log('\n/frakt med test-secreten');
const kurv = (ekstra = {}) => ({ varer: [{ product_id: ids.brod, antall: 2 }], land: 'NO', postnummer: '0150', ...ekstra });
const fk = await frakt(kurv(), { 'X-Amendo-Kasse-Secret': KASSE });
const ft = await frakt(kurv(), MTK);
sjekk('200 med test-secreten', ft.status === 200, ft.json);
sjekk('samme svar som med kasse-secreten', JSON.stringify(ft.json) === JSON.stringify(fk.json), { ft: ft.json, fk: fk.json });
sjekk('unntatt fra grensen per IP (ingen X-RateLimit-Remaining), som kasse-secreten', !ft.h.get('x-ratelimit-remaining') && !fk.h.get('x-ratelimit-remaining'), ft.h.get('x-ratelimit-remaining'));
const uten = await frakt(kurv(), {});
sjekk('uten secret: begrenset per IP (X-RateLimit-Remaining) som før', uten.status === 200 && uten.h.get('x-ratelimit-remaining') !== null, uten.h.get('x-ratelimit-remaining'));
let k = await frakt(kurv({ kupong: 'finnes-ikke' }), MTK);
sjekk('kupong godtas med test-secreten (ikke amendo_frakt_kupong_krever_secret)', k.status === 200 && k.json?.code !== 'amendo_frakt_kupong_krever_secret', k.json);
const kk = await frakt(kurv({ kupong: 'finnes-ikke' }), { 'X-Amendo-Kasse-Secret': KASSE });
sjekk('kupongsvaret likt kasse-secretens', JSON.stringify(k.json) === JSON.stringify(kk.json), { k: k.json, kk: kk.json });
k = await frakt(kurv({ kupong: 'finnes-ikke' }), { 'X-Amendo-Kasse-Secret': TEST + 'x' });
sjekk('feil secret: kupong avvist med 403 som før', k.status === 403 && k.json?.code === 'amendo_frakt_kupong_krever_secret', k.json);
k = await frakt(kurv({ kupong: 'finnes-ikke' }), MT);
sjekk('test-secreten i X-Amendo-Secret gir ikke unntaket på /frakt (headeren er X-Amendo-Kasse-Secret)', k.status === 403 && k.json?.code === 'amendo_frakt_kupong_krever_secret', k.json);

// ── rabatt/kunde og rabatt/telefon ──────────────────────────────────────────
console.log('\nRabatt med test-secreten: bare det lagrede');
const mLagret = await meta('lagret@example.com');
r = await kall('GET', 'rabatt/kunde/' + mLagret.id, MT);
sjekk('rabatt/kunde 200, kilde: "lagret"', r.status === 200 && r.json?.kilde === 'lagret', r.json);
sjekk('gruppen fra kontoen (4) og satsene fra kopien (Helsebygget 40 %)', r.json?.gruppe_id === 4 && r.json?.gruppe_navn === 'NAV Lillestrøm' && r.json?.helsebygget?.prosent === 40 && r.json?.nettbutikk === null, r.json);
sjekk('tellix_koblet fra kontoen, faktura som boolsk', r.json?.tellix_koblet === true && typeof r.json?.faktura === 'boolean', r.json);
sjekk('samme felter som ellers + kilde', JSON.stringify(Object.keys(r.json || {})) === JSON.stringify(['gruppe_id', 'gruppe_navn', 'nettbutikk', 'helsebygget', 'tellix_koblet', 'faktura', 'kilde']), Object.keys(r.json || {}));

const mB = await meta('bedrift@example.com');
r = await kall('GET', 'rabatt/kunde/' + mB.id, MT);
sjekk('konto uten lagret gruppe: ingen gruppe (Tellix spørres ikke)', r.status === 200 && r.json?.gruppe_id === null && r.json?.nettbutikk === null && r.json?.tellix_koblet === false && r.json?.kilde === 'lagret', r.json);
r = await kall('GET', 'rabatt/kunde/999999', MT);
sjekk('ukjent bruker: ingen gruppe, 200', r.status === 200 && r.json?.gruppe_id === null && r.json?.faktura === false, r.json);

r = await kall('GET', 'rabatt/telefon&nr=90000001', MT);
sjekk('rabatt/telefon 200: gruppen og satsene som med kasse-secreten', r.status === 200 && r.json?.gruppe_id === FASIT_TLF.gruppe_id && JSON.stringify(r.json?.helsebygget) === JSON.stringify(FASIT_TLF.helsebygget), r.json);
sjekk('rabatt/telefon: aldri navn eller e-post', r.json?.fornavn === null && r.json?.etternavn === null && r.json?.epost === null && r.json?.kilde === 'lagret', r.json);
sjekk('rabatt/telefon: samme felter + kilde', JSON.stringify(Object.keys(r.json || {})) === JSON.stringify([...Object.keys(FASIT_TLF), 'kilde']), Object.keys(r.json || {}));
r = await kall('GET', 'rabatt/telefon&nr=90000005', MT);
sjekk('nummer uten SMS-konto: ingen gruppe', r.status === 200 && r.json?.gruppe_id === null && r.json?.kilde === 'lagret', r.json);
r = await kall('GET', 'rabatt/telefon&nr=abc', MT);
sjekk('ugyldig nummer: 400 som før', r.status === 400, r.json);

let s = await tilstand();
sjekk('INGEN kall mot Tellix (HTTP, kundesøk, gruppenavn, web-API)', s.http === 0 && s.sok === 0 && s.navn === 0 && s.api === 0, s);
sjekk('ingen automatisk godkjenning (amendo_tellix_kunde_oppslag), ingen bakgrunnsjobb', s.oppslag === 0 && !s.jobb, s);
sjekk('kopien av rabattlista ikke skrevet', s.kopi_tid === for0.kopi_tid, s);
const mB2 = await meta('bedrift@example.com');
sjekk('ingenting skrevet på kontoen', JSON.stringify(mB2.meta) === JSON.stringify(mB.meta), mB2.meta);

r = await kall('GET', 'rabatt/kunde/' + mB.id, { 'X-Amendo-Secret': KASSE });
s = await tilstand();
const mB3 = await meta('bedrift@example.com');
sjekk('kontroll: kasse-secreten slår opp og skriver gruppen (14) som før, uten kilde', r.status === 200 && r.json?.gruppe_id === 14 && !('kilde' in r.json) && mB3.meta._tellixGroupId === '14', { svar: r.json, meta: mB3.meta, s });
await tilstand(true);

// ── Avvisning: alt annet ────────────────────────────────────────────────────
console.log('\nAvvist med 403 for test-secreten');
const brukereFor = (await tilstand()).brukere;
const ordreFor = (await tilstand()).ordre;
await opt({ amendo_test_1455_fang: '1' });
const AVVIS = [
  ['POST', 'adyen-session', { order_id: 1, amount: 100 }],
  ['POST', 'gateway-redirect', { order_id: 1, gateway: 'vipps' }],
  ['POST', 'adyen-metoder', { order_id: 1 }],
  ['POST', 'adyen-betal', { order_id: 1, paymentMethod: { type: 'scheme' } }],
  ['POST', 'adyen-detaljer', { order_id: 1, details: {} }],
  ['GET', 'bedrift-sok&org_nr=911222333'],
  ['POST', 'b2b-soknad', { bruker_id: mB.id, org_nr: '911222333' }],
  ['GET', 'b2b/kolleger/' + mB.id],
  ['POST', 'kontakt', { navn: 'Test', epost: 't@example.com', melding: 'Hei' }],
  ['POST', 'kakebilder', { order_id: 1 }],
  ['POST', 'helsebygget/admin-innlogging', { ansatt: '1', pin: '1234' }],
  ['POST', 'helsebygget-produkter', { produkter: [] }],
  ['POST', 'gavekort/sjekk', { kode: 'AAAA-BBBB-CCCC-DDDD' }],
  ['POST', 'gavekort/los-inn', { order_id: 1, kode: 'AAAA-BBBB-CCCC-DDDD', belop: 10 }],
  ['POST', 'wolt-tilbud', { postnummer: '0150', tidspunkt: '2030-01-01T10:00:00Z' }],
  ['GET', 'nettbutikk/deploy-hook'],
];
for (const [metode, sti, body] of AVVIS) {
  for (const [navn, h] of [['X-Amendo-Secret', MT], ['X-Amendo-Kasse-Secret', MTK]]) {
    r = await kall(metode, sti, h, body);
    sjekk(`${metode} ${sti.split('&')[0]} (${navn}): 403 amendo_test_secret_ikke_tillatt`, r.status === 403 && r.json?.code === 'amendo_test_secret_ikke_tillatt', { status: r.status, json: r.json });
  }
}
// Med kasse-secreten i én header og test-secreten i den andre: fortsatt sperret.
r = await kall('POST', 'adyen-session', { 'X-Amendo-Secret': KASSE, 'X-Amendo-Kasse-Secret': TEST }, { order_id: 1 });
sjekk('kasse-secret + test-secret samtidig: sperret', r.status === 403 && r.json?.code === 'amendo_test_secret_ikke_tillatt', r.json);
r = await kall('GET', 'b2b-soknad', MT);
sjekk('feil metode på en sperret rute: ikke 200', r.status !== 200, r.status);

// /adyen-session og /gateway-redirect slipper alle inn når kasse-secreten er tom — ikke test-secreten.
await opt({ amendo_kasse_secret: null });
for (const sti of ['adyen-session', 'gateway-redirect']) {
  r = await kall('POST', sti, MT, { order_id: 1 });
  sjekk(`${sti} uten kasse-secret: test-secreten likevel 403`, r.status === 403 && r.json?.code === 'amendo_test_secret_ikke_tillatt', r.json);
}
r = await kall('GET', 'rabatt/kunde/' + mLagret.id, MT);
sjekk('rabatt/kunde med test-secreten virker også uten kasse-secret', r.status === 200 && r.json?.gruppe_id === 4 && r.json?.kilde === 'lagret', r.json);
await opt({ amendo_kasse_secret: KASSE });

// Ordre via WooCommerce sin egen REST: test-secreten gir ingenting.
const wc = await fetch(B + '/wc/v3/orders', { method: 'POST', headers: { 'content-type': 'application/json', ...MT, ...MTK }, body: JSON.stringify({ status: 'processing', line_items: [{ product_id: ids.brod, quantity: 1 }] }) });
sjekk('wc/v3/orders med test-secreten: ikke laget (401)', wc.status === 401, wc.status);

s = await tilstand();
sjekk('ingen ordre laget', s.ordre === ordreFor, s);
sjekk('ingen brukere laget', s.brukere === brukereFor, s);
sjekk('ingen e-post sendt (kontaktskjemaet)', s.epost === 0, s);
sjekk('ingen kall mot Tellix i sperrene', s.http === 0 && s.sok === 0 && s.navn === 0 && s.api === 0 && s.oppslag === 0, s);
const mB4 = await meta('bedrift@example.com');
sjekk('ingen søknad lagret (b2b-soknad)', !mB4.meta._b2b_status && !mB4.meta._orgnr_soknad, mB4.meta);
await opt({ amendo_test_1455_fang: null });

// ── Åpne GET-ruter er urørt ────────────────────────────────────────────────
console.log('\nÅpne GET-ruter med headeren');
for (const sti of ['settings', 'leveringsregler']) {
  const med = await kall('GET', sti, MT);
  const uten = await kall('GET', sti);
  sjekk(`GET /${sti} med test-secreten: 200 og likt svar som uten`, med.status === 200 && JSON.stringify(med.json) === JSON.stringify(uten.json), med.status);
}
r = await kall('GET', 'settings');
sjekk('test-secreten står aldri i /settings', !r.tekst.includes(TEST), null);

// ── Kasse-secreten som før ──────────────────────────────────────────────────
console.log('\nKasse-secreten som før');
r = await kall('GET', 'bedrift-sok&org_nr=911222333', { 'X-Amendo-Secret': KASSE });
sjekk('bedrift-sok med kasse-secreten: ikke avvist', r.status !== 401 && r.status !== 403, r.status);
r = await kall('GET', 'rabatt/kunde/' + mLagret.id, { 'X-Amendo-Secret': KASSE });
sjekk('rabatt/kunde med kasse-secreten: fra Tellix, uten kilde', r.status === 200 && !('kilde' in r.json), r.json);
r = await kall('GET', 'rabatt/kunde/' + mLagret.id);
sjekk('rabatt/kunde uten secret: 401 som før', r.status === 401, r.status);

// ── Test-secreten slettet / tom ─────────────────────────────────────────────
console.log('\nTom test-secret');
await opt({ amendo_kasse_test_secret: null });
r = await kall('GET', 'rabatt/kunde/' + mLagret.id, MT);
sjekk('slettet: den gamle gir 401 på rabatt (som en hvilken som helst feil secret)', r.status === 401, r.json);
r = await kall('POST', 'adyen-betal', MT, { order_id: 1 });
sjekk('slettet: den gamle er bare en feil secret (403 amendo_ingen_tilgang, ikke sperren)', r.status === 403 && r.json?.code === 'amendo_ingen_tilgang', r.json);
const ftom = await frakt(kurv(), MTK);
sjekk('slettet: /frakt begrenset per IP igjen', ftom.status === 200 && ftom.h.get('x-ratelimit-remaining') !== null, ftom.h.get('x-ratelimit-remaining'));
await opt({ amendo_kasse_test_secret: '' });
r = await kall('GET', 'rabatt/kunde/' + mLagret.id, { 'X-Amendo-Secret': '' });
sjekk('tom test-secret og tom header: 401', r.status === 401, r.status);
await opt({ amendo_kasse_test_secret: null });

// ── B2B av: rabattrutene finnes ikke ────────────────────────────────────────
await opt({ amendo_kasse_test_secret: TEST });
await klargjor({ moduler: [] });
r = await kall('GET', 'rabatt/kunde/' + mLagret.id, MT);
sjekk('B2B av: rabatt/kunde 404 også med test-secreten', r.status === 404, r.status);
r = await kall('POST', 'gavekort/sjekk', MT, { kode: 'x' });
sjekk('modulen av: gavekort 404 (ruten finnes ikke)', r.status === 404, r.status);
await opt({ amendo_kasse_test_secret: null });
await oppsett({ http: null, sov: null, nede: null, jobb_bort: true });

// ── Kildekoden ──────────────────────────────────────────────────────────────
console.log('\nKildekoden');
const src = readFileSync(resolve(REPO, 'includes/test-secret.php'), 'utf8');
sjekk('ingen logging i test-secret.php', !/error_log|wc_get_logger|amendo_tellix_logg/.test(src), null);
sjekk('ingen butikknavn', !/garcon|garçon|aanerud|emmk/i.test(src), null);
sjekk('hash_equals for sammenligningen', /hash_equals\(/.test(src), null);
const tellix = readFileSync(resolve(REPO, 'includes/moduler/b2b-tellix.php'), 'utf8');
const testdel = tellix.slice(tellix.indexOf('function amendo_tellix_kunde_test'), tellix.indexOf('// ── Til tabellen i B2B → Kundegrupper'));
sjekk('test-veien i rabatt: ingen Tellix-oppslag, skriving eller jobb', testdel.length > 100 && !/amendo_tellix_finn|amendo_tellix_bruker_plan|amendo_tellix_bruker_skriv|update_user_meta|amendo_tellix_grupper\(|amendo_tellix_liste_hent|do_action|wp_schedule|amendo_tellix_bakgrunn/.test(testdel), testdel.length);

ferdig();
