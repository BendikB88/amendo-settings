// 1.4.59: lagerreservasjon for headless-kassen — POST /reserver, sjekken før
// betaling (/adyen-betal, /adyen-session, /gateway-redirect), betalt etter at
// reservasjonen løp ut, /frakt og /lager/storrelser med samme tall, et eget
// lagerfelt via filtrene (som Playlot), innstillingene og låsen — også to kall
// SAMTIDIG mot siste eksemplar. Se includes/lager-reservasjon.php.
//
// Kjøres med flere PHP-arbeidere (ARBEIDERE i kjor.mjs), ellers ville
// samtidighetstesten bare testet at serveren tar ett kall om gangen.
import { sjekk, ferdig, get, B, frakt, med, SECRET, klargjorFrakt } from '../lib/felles.mjs';

const J = JSON.stringify;
const kall = async (rute, body, headers = { 'X-Amendo-Kasse-Secret': SECRET }) => {
  const t0 = Date.now();
  const r = await fetch(B + '/amendo-settings/v1/' + rute, { method: 'POST', headers: { 'content-type': 'application/json', ...headers }, body: J(body) });
  const tekst = await r.text();
  let json = null; try { json = JSON.parse(tekst); } catch {}
  return { status: r.status, json, tekst, ms: Date.now() - t0, h: r.headers };
};
const reserver = (o, headers) => kall('reserver', { ordre_id: o.id, ordrenokkel: o.nokkel }, headers);
const betalHode = { 'X-Amendo-Secret': SECRET };
const opt = o => get('/amendo-test/v1/opt', o);
const sett = options => get('/amendo-test/v1/v1454-sett', { options });
const produkt = body => get('/amendo-test/v1/v1459-produkt', body);
const ordre = (varer, ekstra = {}) => get('/amendo-test/v1/v1459-ordre', { varer, ...ekstra });
const endre = (id, varer) => get('/amendo-test/v1/v1459-ordre-endre', { id, varer });
const status = (id, s) => get('/amendo-test/v1/v1459-status', typeof s === 'string' ? { id, status: s } : { id, ...s });
const les = async id => (await fetch(`${B}/amendo-test/v1/v1459-les&id=${id}`)).json();
const lager = (ider, settTil) => get('/amendo-test/v1/v1459-lager', { ider, sett: settTil });
const utlop = id => get('/amendo-test/v1/v1459-utlop', { id });
const las = body => get('/amendo-test/v1/v1459-las', body);
const tall = (id, unntatt = 0) => get('/amendo-test/v1/v1459-tall', { id, unntatt });
const betalWebhook = id => get('/amendo-test/v1/v1459-betal', { id });
const bygg = body => get('/amendo-test/v1/v1458-bygg', body);
const storrelser = async () => (await fetch(B + '/amendo-settings/v1/lager/storrelser')).json();
const lagre = post => get('/amendo-test/v1/v1454-lagre', { post, rolle: 'admin' });
const side = async () => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
const tilstand = () => get('/amendo-test/v1/betaling-tilstand');
const kort = { type: 'scheme', encryptedCardNumber: 'adyenjs_0_1_25$KORT', encryptedExpiryMonth: 'adyenjs$MND', encryptedExpiryYear: 'adyenjs$AAR', encryptedSecurityCode: 'adyenjs$CVC' };
const betal = id => ({ ordre_id: id, paymentMethod: kort, browserInfo: { userAgent: 'Test' }, origin: 'https://butikk.test', returnUrl: `https://butikk.test/kasse/takk?ordre=${id}` });
const AVVIST_FELT = '["product_id","variation_id","grunn","navn","onsket","tilgjengelig"]';

// ── Oppsett ─────────────────────────────────────────────────────────────────
await opt({ amendo_test_stille: '1' });
await klargjorFrakt();
await opt({
  stub_betaling_av: null, stub_adyen_live: '0', stub_kort_id: 'bindestrek', stub_kort_svar: 'authorised', stub_detaljer_svar: 'authorised',
  'woocommerce_amendo-adyen-card_settings': { client_key: 'test_KORT' }, stub_provisjon: 0, stub_balance_account: '',
  amendo_lager_res_ordre_min: null, amendo_lager_res_betaling_min: null, amendo_test_lager_felt: null,
  amendo_test_lager_pause: null, amendo_test_lager_kast: null, amendo_kasse_test_secret: null,
  amendo_test_epost_fang: '1', amendo_test_epost: null, woocommerce_manage_stock: 'yes',
});
await las({ fjern: true });

console.log('Samtidighet er mulig i serveren');
{
  // Tidene måles i PHP: total tid i Actions har for mye støy fra oppstart av kallene.
  await Promise.all([get('/amendo-test/v1/v1459-sov', { ms: 1500, merke: 'a' }), get('/amendo-test/v1/v1459-sov', { ms: 1500, merke: 'b' })]);
  const a = (await get('/amendo-test/v1/v1459-opt-les', { navn: 'amendo_test_sov_a' })).verdi;
  const b = (await get('/amendo-test/v1/v1459-opt-les', { navn: 'amendo_test_sov_b' })).verdi;
  const overlapp = Array.isArray(a) && Array.isArray(b) ? Math.min(a[1], b[1]) - Math.max(a[0], b[0]) : null;
  sjekk('to kall som sover 1,5 s hver kjørte samtidig i PHP (overlapper ≥ 1 s — flere arbeidere)', overlapp !== null && overlapp >= 1, [a, b, overlapp]);
}

// ── Tilgang ─────────────────────────────────────────────────────────────────
console.log('\nTilgang');
const enkel = (await produkt({ navn: 'Unik 1459', lager: 1 })).id;
let A = await ordre([{ id: enkel }]);
let r = await reserver(A, {});
sjekk('uten X-Amendo-Kasse-Secret: 403', r.status === 403, r.status);
r = await reserver(A, { 'X-Amendo-Kasse-Secret': 'feil' });
sjekk('feil secret: 403', r.status === 403, r.status);
await opt({ amendo_kasse_test_secret: 'test-secret-1459-abc' });
r = await reserver(A, { 'X-Amendo-Kasse-Secret': 'test-secret-1459-abc' });
sjekk('test-secreten: 403 amendo_test_secret_ikke_tillatt', r.status === 403 && r.json?.code === 'amendo_test_secret_ikke_tillatt', r.json);
await opt({ amendo_kasse_test_secret: null, amendo_kasse_secret: null });
r = await reserver(A);
sjekk('ingen kasse-secret satt: 503', r.status === 503, r.status);
await opt({ amendo_kasse_secret: SECRET });
sjekk('… ingenting reservert av avviste kall', (await les(A.id)).rader.length === 0);

r = await kall('reserver', { ordre_id: A.id, ordrenokkel: 'wc_order_feil' });
sjekk('feil ordrenøkkel: 400', r.status === 400 && r.json?.code === 'amendo_reserver_ukjent', r.json);
r = await kall('reserver', { ordre_id: A.id });
sjekk('uten ordrenøkkel: 400', r.status === 400, r.status);
r = await kall('reserver', { ordre_id: 99999999, ordrenokkel: A.nokkel });
sjekk('ukjent ordre: 400', r.status === 400, r.status);
const ikkeKasse = await ordre([{ id: enkel }], { kasse: false });
r = await reserver(ikkeKasse);
sjekk('ordre som ikke er fra kassen: 400 (samme svar)', r.status === 400 && r.json?.code === 'amendo_reserver_ukjent', r.json);
const behandles = await ordre([{ id: enkel }], { status: 'processing' });
r = await reserver(behandles);
sjekk('ordre som ikke venter på betaling: 400 amendo_reserver_ikke_ubetalt (409 er bare for lager)', r.status === 400 && r.json?.code === 'amendo_reserver_ikke_ubetalt', r.json);
await lager([], { [enkel]: 1 });

// ── Reservere ───────────────────────────────────────────────────────────────
console.log('\nReservere');
r = await reserver(A);
sjekk('200 { reservert_til, varer }', r.status === 200 && J(Object.keys(r.json || {})) === '["reservert_til","varer"]', r.json);
sjekk('… varer = [{ product_id, variation_id: 0, antall: 1 }]', J(r.json?.varer) === J([{ product_id: enkel, variation_id: 0, antall: 1 }]), r.json?.varer);
const tilMin = (Date.parse(r.json?.reservert_til) - Date.now()) / 60000;
sjekk('… reservert_til ≈ om 10 minutter (ISO 8601 med sone)', /T\d\d:\d\d:\d\d[+-]\d\d:\d\d$/.test(r.json?.reservert_til || '') && tilMin > 8.5 && tilMin <= 10.1, [r.json?.reservert_til, tilMin]);
let l = await les(A.id);
sjekk('raden i wc_reserved_stock: varen, antall 1, utløper om ≈ 10 min (databasens klokke)', l.rader.length === 1 && l.rader[0].product_id === enkel && l.rader[0].stock_quantity === 1 && l.rader[0].min > 9.5 && l.rader[0].min <= 10.05, l.rader);
sjekk('ordren merket _amendo_lager_reservert', l.reservert === '1', l);
let t = await tall(enkel);
sjekk('tilgjengelig 1, ledig 0 for andre, 1 for ordren selv', t.tilgjengelig === 1 && t.ledig === 0 && (await tall(enkel, A.id)).ledig === 1, t);
r = await reserver(A);
sjekk('samme ordre igjen: 200, fortsatt én rad (fornyet, ikke doblet)', r.status === 200 && (await les(A.id)).rader.length === 1, (await les(A.id)).rader);

let B1 = await ordre([{ id: enkel }]);
r = await reserver(B1);
sjekk('en annen ordre på siste eksemplar: 409 amendo_lager_ikke_nok', r.status === 409 && r.json?.code === 'amendo_lager_ikke_nok', r.json);
sjekk('… avviste_varer med feltene i rekkefølge', J(Object.keys(r.json?.avviste_varer?.[0] || {})) === AVVIST_FELT, r.json?.avviste_varer);
sjekk('… { product_id, variation_id 0, grunn ikke_paa_lager, navn, onsket 1, tilgjengelig 0 }', J(r.json?.avviste_varer) === J([{ product_id: enkel, variation_id: 0, grunn: 'ikke_paa_lager', navn: 'Unik 1459', onsket: 1, tilgjengelig: 0 }]), r.json?.avviste_varer);
sjekk('… ingen rad for den avviste ordren', (await les(B1.id)).rader.length === 0);

const tre = (await produkt({ navn: 'Tre 1459', lager: 3 })).id;
const fri = (await produkt({ navn: 'Uten lager 1459', lager: null })).id;
const rest = (await produkt({ navn: 'Restordre 1459', lager: 0, restordre: true })).id;
const C = await ordre([{ id: tre, antall: 2 }, { id: fri, antall: 5 }, { id: rest, antall: 4 }]);
r = await reserver(C);
sjekk('flere linjer: bare varen med lagerstyring uten restordre reserveres', r.status === 200 && J(r.json?.varer) === J([{ product_id: tre, variation_id: 0, antall: 2 }]), r.json);
const D = await ordre([{ id: tre, antall: 2 }]);
r = await reserver(D);
sjekk('3 på lager, 2 reservert av andre, ønsker 2: 409 med tilgjengelig 1 og onsket 2', r.status === 409 && r.json?.avviste_varer?.[0]?.tilgjengelig === 1 && r.json?.avviste_varer?.[0]?.onsket === 2, r.json);
await endre(D.id, [{ id: tre, antall: 1 }]);
r = await reserver(D);
sjekk('… kurven endret til 1 (som PUT): 200', r.status === 200, r.json);
const F = await ordre([{ id: fri, antall: 50 }]);
r = await reserver(F);
sjekk('bare varer uten lagerstyring: 200 med varer [] og ingen rader', r.status === 200 && J(r.json?.varer) === '[]' && (await les(F.id)).rader.length === 0, r.json);

console.log('\nEndret kurv (PUT) og avvisning fjerner gamle rader');
const xId = (await produkt({ navn: 'X 1459', lager: 5 })).id;
const E = await ordre([{ id: xId }]);
r = await reserver(E);
sjekk('ordren reservert med varen X', r.status === 200 && r.json?.varer?.[0]?.product_id === xId, r.json);
const y = (await produkt({ navn: 'Y 1459', lager: 5 })).id;
await endre(E.id, [{ id: y, antall: 2 }]);
r = await reserver(E);
l = await les(E.id);
sjekk('linjene byttet: bare den nye varen står reservert', r.status === 200 && l.rader.length === 1 && l.rader[0].product_id === y && l.rader[0].stock_quantity === 2, l.rader);
sjekk('… den gamle varen er ledig igjen (5)', (await tall(xId)).ledig === 5);
await endre(E.id, [{ id: y, antall: 2 }, { id: enkel, antall: 1 }]);
r = await reserver(E);
l = await les(E.id);
sjekk('en vare som er tatt: 409, og INGEN rader står igjen for ordren (heller ikke den som var ledig)', r.status === 409 && l.rader.length === 0, l.rader);

// ── Frigis ──────────────────────────────────────────────────────────────────
console.log('\nFrigis');
await status(A.id, 'cancelled');
sjekk('avbrutt: radene slettet med en gang', (await les(A.id)).rader.length === 0);
r = await reserver(B1);
sjekk('… og neste kunde får varen med en gang (kassen erstatter ordren med en ny)', r.status === 200, r.json);
await status(B1.id, 'failed');
sjekk('feilet: radene slettet', (await les(B1.id)).rader.length === 0);
const G = await ordre([{ id: enkel }]);
await reserver(G);
await status(G.id, { papirkurv: true });
sjekk('papirkurven: radene slettet', (await les(G.id)).rader.length === 0);
const H = await ordre([{ id: enkel }]);
await reserver(H);
await utlop(H.id);
t = await tall(enkel);
sjekk('løpt ut: telles ikke lenger (ledig 1), uten at noen rydder', t.ledig === 1, t);
const I = await ordre([{ id: enkel }]);
r = await reserver(I);
sjekk('… en annen ordre får varen', r.status === 200, r.json);
await status(I.id, 'on-hold');
sjekk('on-hold: WooCommerce sletter radene', (await les(I.id)).rader.length === 0);
await lager([], { [enkel]: 1 });

// ── Låsen ───────────────────────────────────────────────────────────────────
console.log('\nSamtidighet: to kall mot siste eksemplar');
for (let runde = 1; runde <= 3; runde++) {
  const siste = (await produkt({ navn: `Siste ${runde} 1459`, lager: 1 })).id;
  const [o1, o2] = [await ordre([{ id: siste }]), await ordre([{ id: siste }])];
  await opt({ amendo_test_lager_pause: '1500' });
  const [s1, s2] = await Promise.all([reserver(o1), reserver(o2)]);
  await opt({ amendo_test_lager_pause: null });
  const koder = [s1.status, s2.status].sort();
  sjekk(`runde ${runde}: nøyaktig ett ja (200) og ett nei (409)`, J(koder) === '[200,409]', [s1.status, s2.status, s1.json, s2.json]);
  const inn = await get('/amendo-test/v1/v1459-inn', { ider: [o1.id, o2.id] });
  const diff = Math.abs(inn[o1.id] - inn[o2.id]);
  sjekk(`runde ${runde}: kallene var inne i låsen etter hverandre (≥ 1,4 s mellom), ikke samtidig`, diff >= 1.4, diff);
  const rader = (await les(o1.id)).rader.length + (await les(o2.id)).rader.length;
  sjekk(`runde ${runde}: én rad totalt, og ingen lås står igjen`, rader === 1 && (await las({})).laser.length === 0, [rader, await las({})]);
}

console.log('\nLåsen løper ut av seg selv');
const lv = (await produkt({ navn: 'Låst 1459', lager: 2 })).id;
// Grunnlinje: samme kall uten lås (Playground bruker ofte 2–3 s per kall i Actions).
const L0 = await ordre([{ id: lv }]);
const grunn = (await reserver(L0)).ms;
await status(L0.id, 'cancelled');
await las({ sett: { [lv]: -30 } });
let L1 = await ordre([{ id: lv }]);
r = await reserver(L1);
sjekk('en lås som har løpt ut (fra et kall som døde): 200 uten å vente (≤ grunnlinjen + 1,5 s)', r.status === 200 && r.ms < grunn + 1500, [r.status, r.ms, grunn]);
let L2 = await ordre([{ id: lv }]);
const satt = (await las({ sett: { [lv]: 3 } })).naa;
r = await reserver(L2);
const inn2 = (await get('/amendo-test/v1/v1459-inn', { ider: [L2.id] }))[L2.id];
// Målt i PHP: låsen løper ut når hele sekundet etter utløpet er passert (> 3 s etter at den ble satt).
sjekk('en lås som holdes i 3 s til: kallet venter til den løper ut og får 200', r.status === 200 && inn2 - satt >= 2.9 && inn2 - satt < 9, [r.status, inn2 - satt]);
sjekk('… ingen lås står igjen', (await las({})).laser.length === 0, await las({}));

console.log('\nLåsen slippes når kallet feiler');
const fv = (await produkt({ navn: 'Feil 1459', lager: 2 })).id;
const F1 = await ordre([{ id: fv }]);
await opt({ amendo_test_lager_kast: '1' });
r = await reserver(F1);
await opt({ amendo_test_lager_kast: null });
sjekk('feil mens låsen holdes: kallet feiler (500)', r.status >= 500, r.status);
sjekk('… låsen er sluppet med en gang', (await las({})).laser.length === 0, await las({}));
const F2 = await ordre([{ id: fv }]);
r = await reserver(F2);
sjekk('… neste kall på samme vare: 200 uten å vente', r.status === 200 && r.ms < 3000, [r.status, r.ms]);
sjekk('… den feilede ordren har ingen rader', (await les(F1.id)).rader.length === 0);

// ── Innstillingene ──────────────────────────────────────────────────────────
console.log('\nInnstillinger');
let html = await side();
sjekk('kortet «Lagerreservasjon i kassen» i Butikk med de to feltene', /id="lager-reservasjon"/.test(html) && /name="lager_res_ordre_min"/.test(html) && /name="lager_res_betaling_min"/.test(html), null);
sjekk('… tomme felt med 10 og 30 som plassholder', /name="lager_res_ordre_min" value="" placeholder="10"/.test(html) && /name="lager_res_betaling_min" value="" placeholder="30"/.test(html), null);
await lagre({ lager_res_ordre_min: '5', lager_res_betaling_min: '20' });
html = await side();
sjekk('lagret 5 og 20', /name="lager_res_ordre_min" value="5"/.test(html) && /name="lager_res_betaling_min" value="20"/.test(html), null);
const S5 = await ordre([{ id: (await produkt({ navn: 'Fem 1459', lager: 2 })).id }]);
r = await reserver(S5);
l = await les(S5.id);
sjekk('… reservasjonen varer nå 5 minutter', r.status === 200 && l.rader[0]?.min > 4.5 && l.rader[0]?.min <= 5.05, l.rader);
await lagre({ annet_felt: 'x' });
html = await side();
sjekk('lagring uten feltene: urørt', /name="lager_res_ordre_min" value="5"/.test(html), null);
for (const ugyldig of ['0', '241', 'abc', '-3', '1.5']) {
  await lagre({ lager_res_ordre_min: ugyldig });
  html = await side();
  sjekk(`ugyldig «${ugyldig}»: forrige verdi står`, /name="lager_res_ordre_min" value="5"/.test(html), null);
}
await lagre({ lager_res_ordre_min: '', lager_res_betaling_min: '' });
html = await side();
sjekk('tomme felt: tilbake til standard', /name="lager_res_ordre_min" value=""/.test(html) && /name="lager_res_betaling_min" value=""/.test(html), null);
await status(S5.id, 'cancelled');

// ── Før betaling ────────────────────────────────────────────────────────────
console.log('\nFør betaling: /adyen-betal');
const kb = (await produkt({ navn: 'Kort 1459', lager: 1 })).id;
const K1 = await ordre([{ id: kb }]);
await reserver(K1);
await opt({ stub_adyen_kall: null });
r = await kall('adyen-betal', betal(K1.id), betalHode);
l = await les(K1.id);
sjekk('reservert og ledig: betalingen går (Authorised)', r.status === 200 && r.json?.resultCode === 'Authorised', r.json);
sjekk('… betalt: «Behandler», lageret trukket (1 → 0), radene borte, ikke lager_mangler', l.status === 'processing' && (await lager([kb]))[kb] === 0 && l.rader.length === 0 && !r.json?.lager_mangler && l.lager_mangler === '', [l, r.json]);

await lager([], { [kb]: 1 });
await opt({ stub_kort_svar: 'challenge' });
const K2 = await ordre([{ id: kb }]);
await reserver(K2);
r = await kall('adyen-betal', betal(K2.id), betalHode);
l = await les(K2.id);
sjekk('betalingen startet (3D Secure): reservasjonen forlenget til ≈ 30 min', r.json?.resultCode === 'ChallengeShopper' && l.rader[0]?.min > 29 && l.rader[0]?.min <= 30.05, l.rader);
await opt({ stub_kort_svar: 'authorised' });

const K3 = await ordre([{ id: kb }]);
r = await reserver(K3);
sjekk('en annen ordre får ikke varen mens betalingen pågår', r.status === 409, r.status);
await utlop(K2.id);
r = await reserver(K3);
sjekk('… men får den når den første reservasjonen har løpt ut', r.status === 200, r.json);
await opt({ stub_adyen_kall: null });
r = await kall('adyen-betal', betal(K2.id), betalHode);
sjekk('/adyen-betal for ordren som mistet varen: 409 amendo_lager_ikke_nok med avviste_varer', r.status === 409 && r.json?.code === 'amendo_lager_ikke_nok' && J(Object.keys(r.json?.avviste_varer?.[0] || {})) === AVVIST_FELT && r.json?.avviste_varer?.[0]?.tilgjengelig === 0, r.json);
sjekk('… ingen betaling startet (Adyen ikke kalt), ordren venter fortsatt, notat', (await tilstand()).adyen_kall == null && (await les(K2.id)).status === 'pending' && (await les(K2.id)).notater.some(n => /ikke nok på lager/i.test(n)), await tilstand());

const ureservert = await ordre([{ id: kb }]);
r = await kall('adyen-betal', betal(ureservert.id), betalHode);
sjekk('ordre som aldri er reservert: som før (betales, ingen sjekk)', r.status === 200 && r.json?.resultCode === 'Authorised', r.json);
await lager([], { [kb]: 1 });
await status(K3.id, 'cancelled');

console.log('\nFør betaling: /gateway-redirect og /adyen-session');
const gv = (await produkt({ navn: 'Vipps 1459', lager: 1 })).id;
const V1 = await ordre([{ id: gv }]);
await reserver(V1);
r = await kall('gateway-redirect', { order_id: V1.id, gateway_id: 'vipps', return_url: 'https://butikk.test/kasse/takk' }, betalHode);
sjekk('/gateway-redirect for reservert ordre med varen: redirect som før', r.status === 200 && /vipps\.example/.test(r.json?.redirect || ''), r.json);
sjekk('… reservasjonen forlenget til ≈ 30 min', (await les(V1.id)).rader[0]?.min > 29, (await les(V1.id)).rader);
await utlop(V1.id);
const V2 = await ordre([{ id: gv }]);
await reserver(V2);
r = await kall('gateway-redirect', { order_id: V1.id, gateway_id: 'vipps', return_url: 'https://butikk.test/kasse/takk' }, betalHode);
sjekk('/gateway-redirect når varen er tatt: 409 med avviste_varer', r.status === 409 && r.json?.code === 'amendo_lager_ikke_nok' && r.json?.avviste_varer?.length === 1, r.json);
await opt({ stub_adyen_kall: null });
r = await kall('adyen-session', { amount: 100, currency: 'NOK', countryCode: 'NO', reference: String(V1.id), payment_method: 'klarna' }, betalHode);
sjekk('/adyen-session (Klarna, reference = ordre-ID) når varen er tatt: 409, ingen sesjon', r.status === 409 && r.json?.code === 'amendo_lager_ikke_nok' && (await tilstand()).adyen_kall == null, r.json);
r = await kall('adyen-session', { amount: 100, currency: 'NOK', countryCode: 'NO', reference: String(V2.id), payment_method: 'klarna' }, betalHode);
sjekk('/adyen-session for ordren som har varen: sesjon som før', r.status === 200 && !!r.json?.sessionId, r.json);
r = await kall('adyen-session', { amount: 100, currency: 'NOK', countryCode: 'NO', reference: 'ordre-1' }, betalHode);
sjekk('/adyen-session med en referanse som ikke er en ordre-ID: som før', r.status === 200 && !!r.json?.sessionId, r.json);
await status(V2.id, 'cancelled');
await status(V1.id, 'cancelled');

// ── Betalt etter at reservasjonen løp ut ────────────────────────────────────
console.log('\nBetalt etter at reservasjonen løp ut');
const ut = (await produkt({ navn: 'Utsolgt 1459', lager: 1 })).id;
const P1 = await ordre([{ id: ut }]);
await reserver(P1);
await utlop(P1.id);
const P2 = await ordre([{ id: ut }]);
await reserver(P2);
await betalWebhook(P2.id);
sjekk('den andre kunden kjøpte varen (1 → 0)', (await lager([ut]))[ut] === 0);
await opt({ amendo_test_epost: null });
await betalWebhook(P1.id);
l = await les(P1.id);
sjekk('payment_complete (webhooken): «On hold», ikke «Behandler»', l.status === 'on-hold', l.status);
sjekk('… _lager_mangler = 1, lageret IKKE trukket (fortsatt 0, merket usant)', l.lager_mangler === '1' && (await lager([ut]))[ut] === 0 && l.trukket === false, [l, await lager([ut])]);
sjekk('… notat med varen, antallet og hva som er ledig', l.notater.some(n => /Utsolgt 1459 × 1 \(0 ledig\)/.test(n) && /On hold/.test(n)), l.notater);
const epost = await get('/amendo-test/v1/v1459-opt-les', { navn: 'amendo_test_epost' });
const liste = Array.isArray(epost?.verdi) ? epost.verdi : [];
sjekk('… e-post til butikken: «Utsolgt under betaling», varen, ingen kundedata', liste.some(e => /Utsolgt under betaling: ordre #/.test(e.emne) && /Utsolgt 1459 × 1/.test(e.html) && !/lager@example\.com/.test(e.html)), liste.map(e => e.emne));
await status(P1.id, 'processing');
sjekk('butikken setter «Behandler»: lageret trekkes da (0 → -1)', (await lager([ut]))[ut] === -1, await lager([ut]));

console.log('\nBetalt etter utløp via /adyen-detaljer (Klarna/Vipps tilbake)');
const kd = (await produkt({ navn: 'Detaljer 1459', lager: 1 })).id;
const Q1 = await ordre([{ id: kd }]);
await reserver(Q1);
await utlop(Q1.id);
const Q2 = await ordre([{ id: kd }]);
await reserver(Q2);
await betalWebhook(Q2.id);
await opt({ stub_kort_ordre: Q1.id, stub_detaljer_svar: 'authorised' });
r = await kall('adyen-detaljer', { ordre_id: Q1.id, details: { redirectResult: 'abc' } }, betalHode);
l = await les(Q1.id);
sjekk('svaret: resultCode Authorised og lager_mangler: true', r.status === 200 && r.json?.resultCode === 'Authorised' && r.json?.lager_mangler === true, r.json);
sjekk('… ordren «On hold» med _lager_mangler', l.status === 'on-hold' && l.lager_mangler === '1', l);

console.log('\nBetalt etter at ordren var avbrutt (1.4.56) og varen er solgt');
const av = (await produkt({ navn: 'Avbrutt 1459', lager: 1 })).id;
const R1 = await ordre([{ id: av }]);
await reserver(R1);
await status(R1.id, 'cancelled');
const R2 = await ordre([{ id: av }]);
await reserver(R2);
await betalWebhook(R2.id);
await opt({ stub_kort_ordre: R1.id });
r = await kall('adyen-detaljer', { ordre_id: R1.id, details: { redirectResult: 'abc' } }, betalHode);
l = await les(R1.id);
sjekk('«On hold» som i 1.4.56, med «Ikke nok på lager» i notatet og lager_mangler i svaret', l.status === 'on-hold' && l.lager_mangler === '1' && r.json?.lager_mangler === true && l.notater.some(n => /Betalt etter at ordren var avbrutt/.test(n) && /Ikke nok på lager: Avbrutt 1459 × 1/.test(n)), [r.json, l.notater]);

console.log('\nBetalt med nok på lager, og ordre uten reservasjon');
const nok = (await produkt({ navn: 'Nok 1459', lager: 3 })).id;
const N1 = await ordre([{ id: nok }]);
await reserver(N1);
await utlop(N1.id);
await betalWebhook(N1.id);
l = await les(N1.id);
sjekk('reservasjonen løp ut, men det er nok igjen: «Behandler», trukket (3 → 2)', l.status === 'processing' && l.lager_mangler === '' && (await lager([nok]))[nok] === 2, l);
const tom = (await produkt({ navn: 'Tom 1459', lager: 0 })).id;
const U1 = await ordre([{ id: tom }]);
await betalWebhook(U1.id);
l = await les(U1.id);
sjekk('ordre som aldri er reservert: som før («Behandler», ingen _lager_mangler)', l.status === 'processing' && l.lager_mangler === '', l);

// ── /frakt ──────────────────────────────────────────────────────────────────
console.log('\n/frakt med samme tall');
const fr = (await produkt({ navn: 'Frakt 1459', lager: 1 })).id;
const FA = await ordre([{ id: fr }]);
await reserver(FA);
const fb = (extra = {}) => frakt({ varer: [{ product_id: fr, antall: 1 }], land: 'NO', postnummer: '0150', ...extra }, med);
r = await fb();
sjekk('varen er reservert av en annen ordre: avvist med ikke_paa_lager', r.status === 200 && r.json?.avviste_varer?.some(a => a.product_id === fr && a.grunn === 'ikke_paa_lager'), r.json?.avviste_varer);
r = await fb({ ordre_id: FA.id });
sjekk('… med ordre_id til ordren som har reservasjonen: ikke avvist', r.status === 200 && !r.json?.avviste_varer?.some(a => a.product_id === fr), r.json?.avviste_varer);
await status(FA.id, 'cancelled');
r = await fb();
sjekk('… avbrutt: ikke avvist lenger', r.status === 200 && !r.json?.avviste_varer?.some(a => a.product_id === fr), r.json?.avviste_varer);

// ── Eget lagerfelt (Playlot) ────────────────────────────────────────────────
console.log('\nEget lagerfelt via amendo_lager_tilgjengelig');
const pl = (await produkt({ navn: 'Playlot 1459', lager: null, sellable: 1 })).id;
await opt({ amendo_test_lager_felt: '1' });
t = await tall(pl);
sjekk('uten lagerstyring, men feltet sier 1: tilgjengelig 1', t.tilgjengelig === 1, t);
const PL1 = await ordre([{ id: pl }]);
const PL2 = await ordre([{ id: pl }]);
r = await reserver(PL1);
sjekk('første ordre: 200 og varen reservert', r.status === 200 && r.json?.varer?.length === 1, r.json);
r = await reserver(PL2);
sjekk('andre ordre: 409 (feltet, ikke _stock / _stock_status)', r.status === 409 && r.json?.avviste_varer?.[0]?.tilgjengelig === 0, r.json);
r = await frakt({ varer: [{ product_id: pl, antall: 1 }], land: 'NO', postnummer: '0150' }, med);
sjekk('/frakt bruker også feltet', r.json?.avviste_varer?.some(a => a.product_id === pl && a.grunn === 'ikke_paa_lager'), r.json?.avviste_varer);
await opt({ amendo_test_lager_felt: null });
t = await tall(pl);
sjekk('uten filteret: WooCommerce sitt lager (ubegrenset = null)', t.tilgjengelig === null, t);
await status(PL1.id, 'cancelled');

// ── /lager/storrelser ───────────────────────────────────────────────────────
console.log('\n/lager/storrelser trekker fra reservasjonene');
const v = await get('/amendo-test/v1/v1459-variabel', { navn: 'Størrelser 1459', lager: { S: 1, M: 2 } });
await bygg({ nullstill: true, kjor: true });
let s = await storrelser();
sjekk('S og M på lager', J(s.produkter?.[v.id]) === '["S","M"]', s.produkter?.[v.id]);
const SV = await ordre([{ id: v.S }]);
r = await reserver(SV);
sjekk('reservasjon av S: variant-ID i varer', r.status === 200 && J(r.json?.varer) === J([{ product_id: v.id, variation_id: v.S, antall: 1 }]), r.json);
t = await tall(v.S);
sjekk('… et nytt bygg er planlagt, og en jobb når reservasjonen løper ut', t.bygg_planlagt === true && t.utlopt_jobber >= 1, t);
await bygg({ kjor: true });
s = await storrelser();
sjekk('… S er ikke på lager lenger (den siste er reservert), M står', J(s.produkter?.[v.id]) === '["M"]', s.produkter?.[v.id]);
await status(SV.id, 'cancelled');
t = await tall(v.S);
sjekk('avbrutt: nytt bygg planlagt', t.bygg_planlagt === true, t);
await bygg({ kjor: true });
s = await storrelser();
sjekk('… S tilbake', J(s.produkter?.[v.id]) === '["S","M"]', s.produkter?.[v.id]);

const vp = await get('/amendo-test/v1/v1459-variabel', { navn: 'Felt 1459', sellable: { S: 0, M: 4 } });
await opt({ amendo_test_lager_felt: '1', amendo_test_mange_kalt: null });
await bygg({ kjor: true });
s = await storrelser();
sjekk('eget felt (bare enkeltfilteret): S med 0 i feltet er ute, selv om _stock_status er instock', J(s.produkter?.[vp.id]) === '["M"]', s.produkter?.[vp.id]);
await opt({ amendo_test_lager_felt: '2', amendo_test_mange_kalt: null });
await bygg({ kjor: true });
s = await storrelser();
const kalt = (await get('/amendo-test/v1/v1459-opt-les', { navn: 'amendo_test_mange_kalt' }))?.verdi;
sjekk('filteret for mange varer: samme svar, kalt én gang i bygget', J(s.produkter?.[vp.id]) === '["M"]' && Number(kalt) === 1, [s.produkter?.[vp.id], kalt]);
const VP = await ordre([{ id: vp.M, antall: 4 }]);
r = await reserver(VP);
await bygg({ kjor: true });
s = await storrelser();
sjekk('… alle fire M reservert: ingen størrelser igjen', r.status === 200 && J(s.produkter?.[vp.id]) === '[]', [r.json, s.produkter?.[vp.id]]);
await opt({ amendo_test_lager_felt: null });
await status(VP.id, 'cancelled');

const vf = await get('/amendo-test/v1/v1459-variabel', { navn: 'Forelder 1459', forelder_lager: 1 });
const VF1 = await ordre([{ id: vf.S }]);
r = await reserver(VF1);
sjekk('lager på forelderen: reservert på forelderen (variant-ID i svaret)', r.status === 200 && J(r.json?.varer) === J([{ product_id: vf.id, variation_id: vf.S, antall: 1 }]) && (await les(VF1.id)).rader[0]?.product_id === vf.id, [r.json, (await les(VF1.id)).rader]);
const VF2 = await ordre([{ id: vf.M }]);
r = await reserver(VF2);
sjekk('… en annen størrelse av samme forelder: 409 (samme lager)', r.status === 409 && r.json?.avviste_varer?.[0]?.variation_id === vf.M, r.json);
await bygg({ kjor: true });
s = await storrelser();
sjekk('… /lager/storrelser: ingen størrelser når forelderens eneste er reservert', J(s.produkter?.[vf.id]) === '[]', s.produkter?.[vf.id]);
await status(VF1.id, 'cancelled');

// ── Butikkens egne lagerfiltre (produktobjektet) ────────────────────────────
console.log('\nButikkens egne filtre på produktobjektet, uten Amendo-filteret');
const wf = (await produkt({ navn: 'Wcfilter 1459', lager: 100, sellable: 1 })).id;
// Varen lages FØR filteret slås på: WooCommerce setter lagerstatusen ved lagring ut fra
// det filtrerte tallet, og det er ikke det som testes her (en slik butikk holder statusen selv).
const vw = await get('/amendo-test/v1/v1459-variabel', { navn: 'Wc 1459', lager: { S: 5, M: 5 }, sellable: { S: 0, M: 3 } });
await opt({ amendo_test_lager_wcfilter: '1' });
t = await tall(wf);
sjekk('tilgjengelig = get_stock_quantity() gjennom butikkens filter (1), ikke _stock (100) — også for mange varer', t.tilgjengelig === 1 && t.mange?.[wf] === 1, t);
const W1 = await ordre([{ id: wf }]);
const W2 = await ordre([{ id: wf }]);
const w1 = await reserver(W1);
const w2 = await reserver(W2);
sjekk('første ordre 200, andre 409', w1.status === 200 && w2.status === 409, [w1.status, w2.status]);
await bygg({ kjor: true });
s = await storrelser();
sjekk('/lager/storrelser: S (0 gjennom filteret) ute, M står', J(s.produkter?.[vw.id]) === '["M"]', [s.produkter?.[vw.id], await tall(vw.S), await tall(vw.M), await les(W2.id)]);
await opt({ amendo_test_lager_wcfilter: null });
await status(W1.id, 'cancelled');

// ── To tall: lager og selgbart (is_purchasable) ─────────────────────────────
console.log('\nTo tall: lager 3, selgbart 1 — filteret gir det laveste, is_purchasable styrer salget');
await opt({ amendo_test_lager_felt: '3' });
const to = (await produkt({ navn: 'To tall 1459', lager: 3, sellable: 1 })).id;
t = await tall(to);
sjekk('tilgjengelig = 1 (det laveste), også for mange varer', t.tilgjengelig === 1 && t.mange?.[to] === 1, t);
const T3 = [await ordre([{ id: to }]), await ordre([{ id: to }]), await ordre([{ id: to }])];
const svar3 = await Promise.all(T3.map(o => reserver(o)));
sjekk('tre reservasjoner samtidig: nøyaktig én 200, to 409', svar3.filter(x => x.status === 200).length === 1 && svar3.filter(x => x.status === 409).length === 2, svar3.map(x => x.status));
for (const o of T3) await status(o.id, 'cancelled');
await lager([to], { [to]: 3 });
await get('/amendo-test/v1/v1459-meta', { id: to, nokkel: '_test_sellable', verdi: '0' });
t = await tall(to);
sjekk('selgbart 0: ikke kjøpbar → tilgjengelig 0 selv med lager 3', t.tilgjengelig === 0 && t.mange?.[to] === 0, t);
const T4 = await ordre([{ id: to }]);
r = await reserver(T4);
sjekk('… /reserver 409 med tilgjengelig 0', r.status === 409 && r.json?.avviste_varer?.[0]?.tilgjengelig === 0, r.json);
await status(T4.id, 'cancelled');
await opt({ amendo_test_lager_felt: null });
console.log('\nIkke kjøpbar uten Amendo-filteret (bare WooCommerce sitt is_purchasable)');
await opt({ amendo_test_ikke_kjopbar: '1' });
const ik = (await produkt({ navn: 'Ikke kjøpbar 1459', lager: 5, sellable: 0 })).id;
t = await tall(ik);
sjekk('is_purchasable() usann → tilgjengelig 0 (lager 5), også for mange varer', t.tilgjengelig === 0 && t.mange?.[ik] === 0, t);
const IK = await ordre([{ id: ik }]);
r = await reserver(IK);
sjekk('… /reserver 409', r.status === 409, r.status);
r = await frakt({ varer: [{ product_id: ik, antall: 1 }], land: 'NO', postnummer: '0150' }, med);
sjekk('… /frakt avviser varen', r.json?.avviste_varer?.some(a => a.product_id === ik), r.json?.avviste_varer);
await status(IK.id, 'cancelled');
await opt({ amendo_test_ikke_kjopbar: null });

// ── Feil i butikkens filter gir aldri 0 ─────────────────────────────────────
console.log('\nEt filter som feiler: standardtallet står, aldri 0');
await opt({ amendo_test_lager_felt: '4' });
for (const feil of ['kast', 'false', 'tom']) {
  const fid = (await produkt({ navn: 'Filterfeil ' + feil + ' 1459', lager: 4, sellable: feil })).id;
  t = await tall(fid);
  sjekk(`filteret ${feil === 'kast' ? 'kaster' : 'gir ' + feil}: tilgjengelig 4 (WooCommerce sitt), også for mange varer`, t.tilgjengelig === 4 && t.mange?.[fid] === 4, t);
  const FO = await ordre([{ id: fid }]);
  r = await reserver(FO);
  sjekk(`… /reserver 200`, r.status === 200, [r.status, r.json]);
  await status(FO.id, 'cancelled');
}
await opt({ amendo_test_lager_felt: null });

// ── Revalidering når lageret endres ─────────────────────────────────────────
console.log('\nRevalidering når lageret trekkes eller legges tilbake');
const revLes = async () => (await get('/amendo-test/v1/v1459-opt-les', { navn: 'amendo_test_reval' })).verdi || [];
const sortert = a => J([...(a || [])].sort());
await opt({ amendo_frontend_url: 'https://butikk.test', amendo_revalidate_secret: 'rev-1459', amendo_test_reval_fang: '1', amendo_test_reval: null });
const rv = await produkt({ navn: 'Reval 1459', slug: 'reval-1459', lager: 5, kategorier: ['Klaer 1459', 'Jakker 1459'] });
const forventet = ['produkt-reval-1459', `kategori-${rv.kategorier[1]}`];
const RV = await ordre([{ id: rv.id, antall: 2 }]);
await reserver(RV);
sjekk('reservasjon: ingen revalidering', (await revLes()).length === 0, await revLes());
await betalWebhook(RV.id);
let rev = await revLes();
sjekk('betalt (lageret trukket 5 → 3): ett kall med produkt-<slug> og varens egen kategori, ikke overkategorien (malen legger den til)', rev.length === 1 && sortert(rev[0]) === sortert(forventet) && (await lager([rv.id]))[rv.id] === 3, [rev, forventet]);
await opt({ amendo_test_reval: null });
await status(RV.id, 'cancelled');
rev = await revLes();
sjekk('avbrutt (lagt tilbake 3 → 5): de samme taggene', rev.length === 1 && sortert(rev[0]) === sortert(forventet) && (await lager([rv.id]))[rv.id] === 5, rev);
const vr = await get('/amendo-test/v1/v1459-variabel', { navn: 'Variant reval 1459', lager: { S: 3, M: 3 } });
await opt({ amendo_test_reval: null });
const VR = await ordre([{ id: vr.S }]);
await betalWebhook(VR.id);
rev = await revLes();
sjekk('variant: hovedproduktets slug, ikke variantens', rev.length === 1 && rev[0].includes('produkt-' + vr.slug) && rev[0].filter(x => x.startsWith('produkt-')).length === 1, [rev, vr.slug]);
const RF = await ordre([{ id: rv.id }]);
await betalWebhook(RF.id);
await opt({ amendo_test_reval: null });
await get('/amendo-test/v1/v1459-refunder', { id: RF.id });
rev = await revLes();
sjekk('refusjon med «legg tilbake på lager»: produkt-<slug> og kategorien', rev.length >= 1 && rev.flat().includes('produkt-reval-1459') && rev.flat().includes(`kategori-${rv.kategorier[1]}`) && !rev.flat().includes(`kategori-${rv.kategorier[0]}`), rev);
await opt({ amendo_test_reval: null });
await get('/amendo-test/v1/v1459-reval-mange', { antall: 650 });
rev = await revLes();
sjekk('650 tagger: delt i kall på høyst 300 (300, 300, 50), ingen tagg to ganger', J(rev.map(x => x.length)) === '[300,300,50]' && new Set(rev.flat()).size === 650, rev.map(x => x.length));
// 1.4.59.1: oppfølgingen etter 30 s deler også opp, og de faste taggene går for seg.
const lagerTagger = n => Array.from({ length: n }, (_, i) => 'kategori-' + (800000 + i));
await opt({ amendo_test_reval: null });
let of = await get('/amendo-test/v1/v1459-reval-oppfolging', { ventende: ['innstillinger', ...lagerTagger(650), 'side', 'innstillinger'] });
rev = await revLes();
sjekk('oppfølgingen: faste tagger i ett kall for seg, lagertaggene i 300/300/50, ingen to ganger, ingenting igjen', J(rev.map(x => x.length)) === '[2,300,300,50]' && sortert(rev[0]) === sortert(['innstillinger', 'side']) && !rev.slice(1).flat().some(t => ['innstillinger', 'forside', 'side'].includes(t)) && new Set(rev.slice(1).flat()).size === 650 && of.igjen === null, [rev.map(x => x.length), rev[0], of.igjen]);
await opt({ amendo_test_reval: null });
await get('/amendo-test/v1/v1459-reval-oppfolging', { ventende: ['innstillinger', 'forside', 'side'] });
rev = await revLes();
sjekk('oppfølgingen etter en lagring i admin: ett kall med de tre faste, som før', rev.length === 1 && sortert(rev[0]) === sortert(['innstillinger', 'forside', 'side']), rev);
await opt({ amendo_test_reval: null });
await get('/amendo-test/v1/v1459-reval-oppfolging', { ventende: lagerTagger(3) });
rev = await revLes();
sjekk('oppfølgingen med bare lagertagger: ett kall uten de faste', rev.length === 1 && sortert(rev[0]) === sortert(lagerTagger(3)), rev);
await opt({ amendo_test_reval: null });
await get('/amendo-test/v1/v1459-reval-oppfolging', {});
rev = await revLes();
sjekk('oppfølgingen uten noe som venter: de tre faste, som før', rev.length === 1 && sortert(rev[0]) === sortert(['innstillinger', 'forside', 'side']), rev);
await opt({ amendo_test_reval: null, amendo_frontend_url: null });
const RX = await ordre([{ id: rv.id }]);
await betalWebhook(RX.id);
sjekk('uten Frontend-URL: ingen kall', (await revLes()).length === 0, await revLes());
await opt({ amendo_test_reval_fang: null, amendo_revalidate_secret: null, amendo_test_reval: null });

// ── Kildekoden ──────────────────────────────────────────────────────────────
console.log('\nKildekoden');
const { readFileSync } = await import('node:fs');
const { REPO } = await import('../lib/felles.mjs');
const kilde = readFileSync(REPO + '/includes/lager-reservasjon.php', 'utf8');
const uten = kilde.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
sjekk('bruker ikke WooCommerce sin ReserveStock (leser _stock rett i SQL)', !/ReserveStock|wc_reserve_stock_for_order/.test(uten));
sjekk('låsen med vanlig INSERT, ikke add_option (ON DUPLICATE KEY)', /INSERT INTO \{\$wpdb->options\}/.test(uten) && !/add_option\(/.test(uten));
sjekk('ingen logging eller butikknavn', !/error_log|wc_get_logger|amendo_betaling_logg/.test(uten) && !/emmk|garcon|garçon|aanerud|playlot|lille lone/i.test(uten));

// Rydd
await opt({ amendo_test_lager_felt: null, amendo_test_lager_pause: null, amendo_test_lager_kast: null, amendo_test_epost_fang: null, amendo_test_epost: null, amendo_lager_res_ordre_min: null, amendo_lager_res_betaling_min: null });
await las({ fjern: true });
ferdig();
