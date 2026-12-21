// 1.4.55: POST /amendo-settings/v1/nettbutikk/klargjor (includes/klargjor.php)
// — platform kobler en ny frontend: to WooCommerce-nøkkelpar, kasse-,
// revaliderings- og test-secret, frontend_url. Bare administrator med
// applikasjonspassord, med EKTE Basic auth over HTTP. Rutene i
// mu/v1455-klargjor-test.php.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { B, REPO, get, frakt, sjekk, ferdig, klargjorFrakt } from '../lib/felles.mjs';

const app = rolle => get('/amendo-test/v1/v1455-app', { rolle });
const nokler = (lag = false) => get('/amendo-test/v1/v1455-nokler', lag ? { lag: true } : undefined);
const nokkel = (ck, cs) => get('/amendo-test/v1/v1455-nokkel', { ck, cs });
const lagret = () => get('/amendo-test/v1/v1455-lagret');
const basic = (login, pass) => ({ Authorization: 'Basic ' + Buffer.from(`${login}:${pass}`).toString('base64') });

const klargjor = async (h, body) => {
  const r = await fetch(B + '/amendo-settings/v1/nettbutikk/klargjor', {
    method: 'POST', headers: { 'content-type': 'application/json', ...h }, body: body === undefined ? undefined : JSON.stringify(body),
  });
  const tekst = await r.text();
  let json = null; try { json = JSON.parse(tekst); } catch {}
  return { status: r.status, json, tekst, h: r.headers };
};
/** wc/v3 med et nøkkelpar (Basic auth krever https hos WooCommerce — se mu-fila). */
const wc = async (metode, sti, ck, cs, body) => {
  const r = await fetch(B + '/wc/v3/' + sti, {
    method: metode,
    headers: { 'content-type': 'application/json', 'X-Amendo-Test-Https': '1', ...basic(ck, cs) },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  let json = null; try { json = await r.json(); } catch {}
  return { status: r.status, json };
};
const HEX64 = /^[0-9a-f]{64}$/;

const ids = await klargjorFrakt();
await nokler(true); // en nøkkel som ikke er vår — den skal aldri slettes
const ANNEN = (await nokler()).nokler.find(n => n.description === 'Annen nøkkel');
const for0 = await lagret();
const n0 = (await nokler()).nokler.length;

// ── Tilgang ─────────────────────────────────────────────────────────────────
console.log('Tilgang');
const URL1 = { frontend_url: 'https://butikk-en.vercel.app/' };
let r = await klargjor({}, URL1);
sjekk('uten innlogging: 401', r.status === 401 && r.json?.code === 'amendo_klargjor_innlogging', r.json);
const admin = await app('admin');
sjekk('applikasjonspassord laget for administrator', !!admin.passord, admin);
r = await klargjor(basic(admin.login, 'feil passord feil passord'), URL1);
sjekk('feil applikasjonspassord: 401', r.status === 401, { status: r.status, code: r.json?.code });
for (const rolle of ['shop_manager', 'editor', 'customer']) {
  const u = await app(rolle);
  r = await klargjor(basic(u.login, u.passord), URL1);
  sjekk(`${rolle} med applikasjonspassord: 403`, r.status === 403 && r.json?.code === 'amendo_klargjor_tilgang', { status: r.status, json: r.json });
}
const kapsel = await get('/amendo-test/v1/v1455-klargjor-kapsel');
sjekk('administrator uten applikasjonspassord (kapsel): 403', kapsel.status === 403 && kapsel.data?.code === 'amendo_klargjor_applikasjonspassord', kapsel);
r = await fetch(B + '/amendo-settings/v1/nettbutikk/klargjor', { headers: basic(admin.login, admin.passord) });
sjekk('GET finnes ikke (bare POST)', r.status === 404, r.status);

const A = basic(admin.login, admin.passord);
for (const [navn, body] of [['uten kropp', undefined], ['uten frontend_url', {}], ['http://', { frontend_url: 'http://butikk.example.com' }], ['javascript:', { frontend_url: 'javascript:alert(1)' }], ['tekst', { frontend_url: 'ikke en adresse' }], ['tekst med https:// foran', { frontend_url: 'https://ikke en adresse' }], ['vert uten punktum', { frontend_url: 'https://localhost:3000' }], ['liste', { frontend_url: ['https://a.example.com'] }]]) {
  r = await klargjor(A, body);
  sjekk(`ugyldig frontend_url (${navn}): 400`, r.status === 400 && r.json?.code === 'amendo_klargjor_ugyldig_url', { status: r.status, json: r.json });
}
// 1.4.57: ugyldig mal avvises også før noe endres.
for (const [navn, mal] of [['ukjent', 'tull'], ['tom', ''], ['store bokstaver', 'Retail'], ['med mellomrom', ' retail'], ['liste', ['retail']], ['tall', 1], ['true', true]]) {
  r = await klargjor(A, { ...URL1, mal });
  sjekk(`ugyldig mal (${navn}): 400`, r.status === 400 && r.json?.code === 'amendo_klargjor_ugyldig_mal', { status: r.status, json: r.json });
}
let s = await lagret();
sjekk('ingenting endret av avviste kall (secrets og Frontend-URL)', JSON.stringify(s) === JSON.stringify(for0), { s, for0 });
sjekk('ingen nøkler laget av avviste kall', (await nokler()).nokler.length === n0, null);

// ── Første kall ─────────────────────────────────────────────────────────────
console.log('\nKlargjør');
r = await klargjor(A, URL1);
const en = r.json;
sjekk('administrator med applikasjonspassord: 200', r.status === 200, { status: r.status, json: en });
sjekk('no-store i svaret', /no-store/.test(r.h.get('cache-control') || ''), r.h.get('cache-control'));
sjekk('frontend_url lagret og i svaret (uten avsluttende /)', en?.frontend_url === 'https://butikk-en.vercel.app', en?.frontend_url);
sjekk('uten mal: malen urørt, svaret har mal: "" (ikke valgt)', en?.mal === '' && (await lagret()).mal === null, { svar: en?.mal });
const P = en?.woocommerce?.production, V = en?.woocommerce?.preview;
sjekk('Production: read_write, ck_/cs_', P?.tilgang === 'read_write' && /^ck_[0-9a-f]{40}$/.test(P?.consumer_key) && /^cs_[0-9a-f]{40}$/.test(P?.consumer_secret), P);
sjekk('Preview: read, ck_/cs_', V?.tilgang === 'read' && /^ck_[0-9a-f]{40}$/.test(V?.consumer_key) && /^cs_[0-9a-f]{40}$/.test(V?.consumer_secret), V);
sjekk('tre secrets, 64 hex, alle ulike', [en?.kasse_secret, en?.revalidate_secret, en?.test_secret].every(x => HEX64.test(x)) && new Set([en?.kasse_secret, en?.revalidate_secret, en?.test_secret]).size === 3, en);
sjekk('ingen gamle nøkler å slette første gang', en?.slettede_nokler === 0, en?.slettede_nokler);
s = await lagret();
sjekk('lagret: kasse-, revaliderings- og test-secret som i svaret', s.kasse === en?.kasse_secret && s.revalidering === en?.revalidate_secret && s.test === en?.test_secret, null);
sjekk('lagret: Frontend-URL', s.frontend_url === 'https://butikk-en.vercel.app', s.frontend_url);
let rader = (await nokler()).nokler;
const radP = rader.find(n => n.key_id === P?.key_id), radV = rader.find(n => n.key_id === V?.key_id);
sjekk('nøklene i WooCommerce med navn og tilgang', radP?.description === 'Vercel Production' && radP?.permissions === 'read_write' && radV?.description === 'Vercel Preview' && radV?.permissions === 'read', { radP, radV });
sjekk('nøklene hører til administratoren som kalte', radP?.user_id === admin.id && radV?.user_id === admin.id, { radP, radV });
sjekk('consumer key lagres bare som hash (bare de 7 siste tegnene)', radP?.truncated_key === P?.consumer_key.slice(-7), radP);
let k = await nokkel(P.consumer_key, P.consumer_secret);
sjekk('Production-paret slås opp som WooCommerce gjør', k.finnes && k.secret_stemmer && k.permissions === 'read_write', k);

// Ekte wc/v3 med nøklene.
let w = await wc('GET', 'products', V.consumer_key, V.consumer_secret);
sjekk('Preview-nøkkelen leser wc/v3/products', w.status === 200 && Array.isArray(w.json), w.status);
w = await wc('POST', 'products', V.consumer_key, V.consumer_secret, { name: 'Skal ikke lages' });
sjekk('Preview-nøkkelen kan ikke skrive (401)', w.status === 401, { status: w.status, code: w.json?.code });
w = await wc('GET', 'products', P.consumer_key, P.consumer_secret);
sjekk('Production-nøkkelen leser', w.status === 200, w.status);
w = await wc('PUT', 'products/' + ids.brod, P.consumer_key, P.consumer_secret, {});
sjekk('Production-nøkkelen kan skrive (PUT uten endring: 200)', w.status === 200, { status: w.status, code: w.json?.code });

// Secretene virker.
let f = await frakt({ varer: [{ product_id: ids.brod, antall: 1 }], land: 'NO', postnummer: '0150' }, { 'X-Amendo-Kasse-Secret': en.kasse_secret });
sjekk('ny kasse-secret virker på /frakt (unntatt grensen)', f.status === 200 && !f.h.get('x-ratelimit-remaining'), f.status);
f = await frakt({ varer: [{ product_id: ids.brod, antall: 1 }], land: 'NO', postnummer: '0150' }, { 'X-Amendo-Kasse-Secret': en.test_secret });
sjekk('ny test-secret virker på /frakt', f.status === 200 && !f.h.get('x-ratelimit-remaining'), f.status);
f = await frakt({ varer: [{ product_id: ids.brod, antall: 1 }], land: 'NO', postnummer: '0150' }, { 'X-Amendo-Kasse-Secret': 'hemmelig-test-123' });
sjekk('den gamle kasse-secreten virker ikke lenger', f.status === 200 && f.h.get('x-ratelimit-remaining') !== null, f.status);

// ── Hemmelighetene havner aldri andre steder ───────────────────────────────
console.log('\nAldri i /settings, admin eller logg');
const alle1 = [P.consumer_key, P.consumer_secret, V.consumer_key, V.consumer_secret, en.kasse_secret, en.revalidate_secret, en.test_secret];
let st = await (await fetch(B + '/amendo-settings/v1/settings')).text();
sjekk('ingen av verdiene i /settings', alle1.every(v => !st.includes(v)), null);
let lev = await (await fetch(B + '/amendo-settings/v1/leveringsregler')).text();
sjekk('ingen av verdiene i /leveringsregler', alle1.every(v => !lev.includes(v)), null);
let sok = await get('/amendo-test/v1/v1455-sok', { verdier: alle1 });
sjekk('ingen av verdiene på admin-siden (bare «Satt, 64 tegn» for de tre)', sok.treff?.admin === 0 && sok.satt >= 3, sok);
sjekk('ingen av verdiene i loggfilene', sok.treff?.logg === 0, sok);

// ── Nytt kall: nye verdier, de gamle nøklene slettet ───────────────────────
console.log('\nNytt kall (gjenoppretting)');
r = await klargjor(A, { frontend_url: 'https://butikk-to.vercel.app' });
const to = r.json;
sjekk('200 igjen', r.status === 200, { status: r.status, json: to });
sjekk('nye nøkler og secrets (alt ulikt første kall)', to && to.woocommerce.production.consumer_key !== P.consumer_key && to.woocommerce.preview.consumer_key !== V.consumer_key && to.kasse_secret !== en.kasse_secret && to.revalidate_secret !== en.revalidate_secret && to.test_secret !== en.test_secret, null);
sjekk('to gamle nøkler slettet', to?.slettede_nokler === 2, to?.slettede_nokler);
k = await nokkel(P.consumer_key, P.consumer_secret);
sjekk('gammel Production-nøkkel finnes ikke', k.finnes === false, k);
k = await nokkel(V.consumer_key, V.consumer_secret);
sjekk('gammel Preview-nøkkel finnes ikke', k.finnes === false, k);
w = await wc('GET', 'products', V.consumer_key, V.consumer_secret);
sjekk('gammel Preview-nøkkel avvist av wc/v3 (401)', w.status === 401, w.status);
w = await wc('GET', 'products', to.woocommerce.preview.consumer_key, to.woocommerce.preview.consumer_secret);
sjekk('ny Preview-nøkkel virker', w.status === 200, w.status);
rader = (await nokler()).nokler;
sjekk('nøyaktig de to nye fra klargjør, og den andre nøkkelen står', rader.filter(n => /^Vercel /.test(n.description)).map(n => n.key_id).sort().join() === [to.woocommerce.production.key_id, to.woocommerce.preview.key_id].sort().join() && rader.some(n => n.key_id === ANNEN?.key_id), rader);
s = await lagret();
sjekk('lagret: de nye secretene og den nye Frontend-URL-en', s.kasse === to.kasse_secret && s.revalidering === to.revalidate_secret && s.test === to.test_secret && s.frontend_url === 'https://butikk-to.vercel.app', s.frontend_url);
const alle2 = [to.woocommerce.production.consumer_key, to.woocommerce.production.consumer_secret, to.woocommerce.preview.consumer_key, to.woocommerce.preview.consumer_secret, to.kasse_secret, to.revalidate_secret, to.test_secret];
st = await (await fetch(B + '/amendo-settings/v1/settings')).text();
sjekk('heller ikke de nye i /settings', alle2.every(v => !st.includes(v)), null);
sok = await get('/amendo-test/v1/v1455-sok', { verdier: [...alle1, ...alle2] });
sjekk('ingen av verdiene på admin-siden eller i loggfilene', sok.treff?.admin === 0 && sok.treff?.logg === 0, sok);

// En butikkansvarlig etter et vellykket kall: fortsatt 403, ingenting endret.
const sm = await app('shop_manager');
r = await klargjor(basic(sm.login, sm.passord), URL1);
const s2 = await lagret();
sjekk('butikkansvarlig etterpå: 403 og ingenting endret', r.status === 403 && JSON.stringify(s2) === JSON.stringify(s), r.status);

// ── PUT nettbutikk/frontend-url ────────────────────────────────────────────
console.log('\nPUT nettbutikk/frontend-url');
const putUrl = async (h, body, metode = 'PUT') => {
  const res = await fetch(B + '/amendo-settings/v1/nettbutikk/frontend-url', { method: metode, headers: { 'content-type': 'application/json', ...h }, body: body === undefined ? undefined : JSON.stringify(body) });
  let json = null; try { json = await res.json(); } catch {}
  return { status: res.status, json, h: res.headers };
};
const nokler0 = JSON.stringify((await nokler()).nokler);
const lagret0 = await lagret();
r = await putUrl({}, { url: 'https://ny.example.com' });
sjekk('uten innlogging: 401', r.status === 401 && r.json?.code === 'amendo_klargjor_innlogging', r.json);
r = await putUrl(basic(sm.login, sm.passord), { url: 'https://ny.example.com' });
sjekk('butikkansvarlig med applikasjonspassord: 403', r.status === 403 && r.json?.code === 'amendo_klargjor_tilgang', r.json);
const fk = await get('/amendo-test/v1/v1455-frontend-kapsel');
sjekk('administrator uten applikasjonspassord (kapsel): 403', fk.status === 403 && fk.data?.code === 'amendo_klargjor_applikasjonspassord', fk);
for (const m of ['GET', 'POST']) {
  r = await putUrl(A, m === 'GET' ? undefined : { url: 'https://ny.example.com' }, m);
  sjekk(`${m} finnes ikke (bare PUT)`, r.status === 404, r.status);
}
for (const [navn, body] of [['uten kropp', undefined], ['uten url', {}], ['frontend_url i stedet for url', { frontend_url: 'https://ny.example.com' }], ['http://', { url: 'http://ny.example.com' }], ['javascript:', { url: 'javascript:alert(1)' }], ['liste', { url: ['https://ny.example.com'] }], ['tekst', { url: 'ikke en adresse' }], ['tekst med https:// foran', { url: 'https://ikke en adresse' }], ['tom', { url: '' }]]) {
  r = await putUrl(A, body);
  sjekk(`ugyldig url (${navn}): 400`, r.status === 400 && r.json?.code === 'amendo_klargjor_ugyldig_url', { status: r.status, json: r.json });
}
s = await lagret();
sjekk('ingenting endret av avviste kall', JSON.stringify(s) === JSON.stringify(lagret0), { s, lagret0 });
r = await putUrl(A, { url: 'https://www.nytt-domene.no/' });
sjekk('administrator med applikasjonspassord: 200 med adressen (uten avsluttende /)', r.status === 200 && JSON.stringify(r.json) === JSON.stringify({ frontend_url: 'https://www.nytt-domene.no' }), r.json);
sjekk('no-store i svaret', /no-store/.test(r.h.get('cache-control') || ''), r.h.get('cache-control'));
s = await lagret();
sjekk('Frontend-URL oppdatert', s.frontend_url === 'https://www.nytt-domene.no', s.frontend_url);
sjekk('kasse-, revaliderings- og test-secret urørt', s.kasse === lagret0.kasse && s.revalidering === lagret0.revalidering && s.test === lagret0.test, null);
sjekk('nøklene urørt (samme rader)', JSON.stringify((await nokler()).nokler) === nokler0, null);
k = await nokkel(to.woocommerce.production.consumer_key, to.woocommerce.production.consumer_secret);
sjekk('Production-nøkkelen virker fortsatt', k.finnes && k.secret_stemmer, k);

// ── Hvem nøklene tilhører ───────────────────────────────────────────────────
console.log('\nHvem nøklene tilhører (kortet Frontend og Oversikt)');
let e = await get('/amendo-test/v1/v1455-eiere');
sjekk('kortet viser eieren av «Vercel Production» og «Vercel Preview»', /<strong>Vercel Production:<\/strong> [^<]*\(admin\) — administrator/.test(e.html || '') && /<strong>Vercel Preview:<\/strong> [^<]*\(admin\) — administrator/.test(e.html || ''), e.html);
sjekk('ingen advarsel når eieren er administrator', !(e.html || '').includes('⚠'), e.html);
await get('/amendo-test/v1/v1414-klargjor', { moduler: ['hovedside'] });
let o = await get('/amendo-test/v1/v1455-oversikt', { tving: true });
sjekk('Oversikt (C): grønt når begge tilhører en administrator', o.modul && o.sjekk?.status === 'ok' && o.pa_siden, o);

const admin2 = await app('administrator');
r = await klargjor(basic(admin2.login, admin2.passord), { frontend_url: 'https://butikk-tre.vercel.app' });
sjekk('klargjør med en annen administrator', r.status === 200, r.status);
e = await get('/amendo-test/v1/v1455-eiere');
sjekk('kortet viser den nye eieren', (e.html || '').includes('(' + admin2.login + ') — administrator') && e.eiere?.every(x => x.user_id === admin2.id), e.html);
o = await get('/amendo-test/v1/v1455-oversikt');
sjekk('Oversikt etter nytt klargjør: grønt (cachen tømt)', o.sjekk?.status === 'ok', o.sjekk);

await get('/amendo-test/v1/v1455-bruker', { login: admin2.login, rolle: 'shop_manager' });
o = await get('/amendo-test/v1/v1455-oversikt'); // uten tving: rolleendringen tømmer cachen
sjekk('eieren er ikke lenger administrator: varsel på Oversikt med antall 2', o.sjekk?.status === 'mangler' && o.sjekk?.antall === 2 && o.pa_siden, o.sjekk);
sjekk('… linjene sier hvilken nøkkel og hvorfor', (o.sjekk?.linjer || []).map(l => l.tekst).join('|') === `Vercel Production: ${admin2.login} er ikke lenger administrator|Vercel Preview: ${admin2.login} er ikke lenger administrator`, o.sjekk?.linjer);
e = await get('/amendo-test/v1/v1455-eiere');
sjekk('kortet varsler også', (e.html || '').includes('⚠ ' + admin2.login + ' er ikke lenger administrator'), e.html);
await get('/amendo-test/v1/v1455-bruker', { login: admin2.login, rolle: 'administrator' });
o = await get('/amendo-test/v1/v1455-oversikt');
sjekk('administrator igjen: grønt', o.sjekk?.status === 'ok', o.sjekk);

await get('/amendo-test/v1/v1455-bruker', { login: admin2.login, slett: true });
o = await get('/amendo-test/v1/v1455-oversikt');
sjekk('eieren slettet: varsel med antall 2', o.sjekk?.status === 'mangler' && o.sjekk?.antall === 2, o.sjekk);
sjekk('… «finnes ikke» (brukeren eller nøkkelen, om WooCommerce sletter nøklene med brukeren)', (o.sjekk?.linjer || []).length === 2 && o.sjekk.linjer.every(l => /finnes ikke/.test(l.tekst)), o.sjekk?.linjer);
e = await get('/amendo-test/v1/v1455-eiere');
sjekk('kortet varsler om slettet eier', ((e.html || '').match(/⚠/g) || []).length === 2 && /finnes ikke/.test(e.html || ''), e.html);
await get('/amendo-test/v1/v1414-klargjor', { moduler: [] });
o = await get('/amendo-test/v1/v1455-oversikt');
sjekk('modulen av: ingen Oversikt (kortet i Butikk står)', o.modul === false, o);

// ── Innlogging via amendo-login (platform-token) ───────────────────────────
console.log('\nInnlogging via amendo-login (stubben i mu/amendo-login-stub.php)');
const opt = o => get('/amendo-test/v1/opt', o);
const sm2 = await app('shop_manager');
await opt({ amendo_test_login_stub: '1', amendo_test_login_tokens: { 'tok-admin': 'admin', 'tok-sm': sm2.login }, amendo_test_login_forskyv: null });
const TA = { 'X-Amendo-Test-Login': 'tok-admin' };
r = await putUrl(TA, { url: 'https://via-token.example.com' });
sjekk('administrator logget inn med platform-tokenet: PUT frontend-url 200', r.status === 200 && r.json?.frontend_url === 'https://via-token.example.com', { status: r.status, json: r.json });
r = await klargjor(TA, { frontend_url: 'https://via-token.example.com' });
sjekk('… klargjør 200', r.status === 200 && !!r.json?.kasse_secret, r.status);
let dh = await fetch(B + '/amendo-settings/v1/nettbutikk/deploy-hook', { headers: TA });
sjekk('… deploy-hook (GET) 200', dh.status === 200, dh.status);
r = await putUrl({ 'X-Amendo-Test-Login': 'tok-sm' }, { url: 'https://ny.example.com' });
sjekk('butikkansvarlig med platform-token: 403', r.status === 403 && r.json?.code === 'amendo_klargjor_tilgang', r.json);
r = await putUrl({ 'X-Amendo-Test-Login': 'ukjent-token' }, { url: 'https://ny.example.com' });
sjekk('ukjent token: 401', r.status === 401, r.status);
r = await putUrl({ 'X-Amendo-Test-Bruker': 'admin' }, { url: 'https://ny.example.com' });
sjekk('administrator innlogget UTEN token (som kapselen fra wp-admin): 403', r.status === 403 && r.json?.code === 'amendo_klargjor_applikasjonspassord', r.json);
dh = await fetch(B + '/amendo-settings/v1/nettbutikk/deploy-hook', { headers: { 'X-Amendo-Test-Bruker': 'admin' } });
sjekk('… også på deploy-hook: 403', dh.status === 403, dh.status);
await opt({ amendo_test_login_forskyv: 1 });
r = await putUrl(TA, { url: 'https://ny.example.com' });
sjekk('tokenet hører til en annen bruker enn den innloggede: 403', r.status === 403 && r.json?.code === 'amendo_klargjor_applikasjonspassord', r.json);
await opt({ amendo_test_login_forskyv: null, amendo_test_login_stub: null });
r = await putUrl({ 'X-Amendo-Test-Bruker': 'admin' }, { url: 'https://ny.example.com' });
sjekk('uten amendo-login (funksjonen finnes ikke): administrator uten applikasjonspassord 403', r.status === 403 && r.json?.code === 'amendo_klargjor_applikasjonspassord', r.json);
r = await putUrl(A, { url: 'https://etter-token.example.com' });
sjekk('applikasjonspassord virker fortsatt', r.status === 200, r.status);
s = await lagret();
sjekk('bare de godkjente kallene endret noe', s.frontend_url === 'https://etter-token.example.com', s.frontend_url);
await opt({ amendo_test_login_tokens: null });

// ── Kildekoden ──────────────────────────────────────────────────────────────
console.log('\nKildekoden');
const src = readFileSync(resolve(REPO, 'includes/klargjor.php'), 'utf8');
sjekk('ingen logging', !/error_log|wc_get_logger|amendo_tellix_logg|_logg\(/.test(src), null);
sjekk('ingen butikknavn', !/garcon|garçon|aanerud|emmk/i.test(src), null);
sjekk('applikasjonspassord og manage_options kreves', /rest_get_authenticated_app_password/.test(src) && /manage_options/.test(src), null);

// ── Nettsidemalen (1.4.57) ──────────────────────────────────────────────────
console.log('\nNettsidemalen: mal i klargjør og PUT nettbutikk/mal');
r = await klargjor(A, { frontend_url: 'https://mal.example.com', mal: 'retail' });
sjekk('klargjør med mal retail: 200, mal i svaret og lagret', r.status === 200 && r.json?.mal === 'retail' && (await lagret()).mal === 'retail' && !!r.json?.kasse_secret, { status: r.status, mal: r.json?.mal });
r = await klargjor(A, { frontend_url: 'https://mal.example.com' });
sjekk('klargjør uten mal: malen står (retail)', r.status === 200 && r.json?.mal === 'retail' && (await lagret()).mal === 'retail', r.json?.mal);
r = await klargjor(A, { frontend_url: 'https://mal.example.com', mal: null });
sjekk('klargjør med mal null: malen står', r.status === 200 && r.json?.mal === 'retail', r.json?.mal);
r = await klargjor(A, { frontend_url: 'https://mal.example.com', mal: 'bakeri' });
sjekk('klargjør med mal bakeri: byttet', r.status === 200 && r.json?.mal === 'bakeri' && (await lagret()).mal === 'bakeri', r.json?.mal);

const putMal = async (h, body, metode = 'PUT') => {
  const res = await fetch(B + '/amendo-settings/v1/nettbutikk/mal', { method: metode, headers: { 'content-type': 'application/json', ...h }, body: body === undefined ? undefined : JSON.stringify(body) });
  let json = null; try { json = await res.json(); } catch {}
  return { status: res.status, json, h: res.headers };
};
const forMal = await lagret();
r = await putMal({}, { mal: 'retail' });
sjekk('PUT mal uten innlogging: 401', r.status === 401 && r.json?.code === 'amendo_klargjor_innlogging', r.json);
const sm3 = await app('shop_manager');
r = await putMal(basic(sm3.login, sm3.passord), { mal: 'retail' });
sjekk('PUT mal som butikkansvarlig med applikasjonspassord: 403', r.status === 403 && r.json?.code === 'amendo_klargjor_tilgang', r.json);
const mk = await get('/amendo-test/v1/v1457-mal-kapsel');
sjekk('PUT mal som administrator med kapsel: 403', mk.status === 403 && mk.data?.code === 'amendo_klargjor_applikasjonspassord', mk);
for (const m of ['GET', 'POST']) {
  r = await putMal(A, m === 'GET' ? undefined : { mal: 'retail' }, m);
  sjekk(`${m} nettbutikk/mal finnes ikke (bare PUT)`, r.status === 404, r.status);
}
for (const [navn, body] of [['uten kropp', undefined], ['uten mal', {}], ['ukjent', { mal: 'tull' }], ['store bokstaver', { mal: 'Retail' }], ['liste', { mal: ['retail'] }], ['tall', { mal: 1 }]]) {
  r = await putMal(A, body);
  sjekk(`PUT mal ugyldig (${navn}): 400`, r.status === 400 && r.json?.code === 'amendo_klargjor_ugyldig_mal', { status: r.status, json: r.json });
}
sjekk('ingenting endret av avviste kall', JSON.stringify(await lagret()) === JSON.stringify(forMal));
r = await putMal(A, { mal: 'retail' });
s = await lagret();
sjekk('PUT mal retail: 200 { mal: "retail" }, no-store', r.status === 200 && JSON.stringify(r.json) === '{"mal":"retail"}' && /no-store/.test(r.h.get('cache-control') || ''), r.json);
sjekk('… bare malen endret (secrets og Frontend-URL urørt)', s.mal === 'retail' && s.kasse === forMal.kasse && s.revalidering === forMal.revalidering && s.test === forMal.test && s.frontend_url === forMal.frontend_url, s);
const side = await (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
sjekk('… «Nettsidemal» i admin viser Retail', /<option value="retail"\s+selected/.test(side));
r = await putMal(A, { mal: '' });
sjekk('PUT mal "": ikke valgt', r.status === 200 && r.json?.mal === '' && (await lagret()).mal === '', r.json);
r = await putMal(A, { mal: null });
sjekk('PUT mal null: ikke valgt', r.status === 200 && r.json?.mal === '', r.json);
await opt({ amendo_test_login_stub: '1', amendo_test_login_tokens: { 'tok-admin': 'admin' } });
r = await putMal({ 'X-Amendo-Test-Login': 'tok-admin' }, { mal: 'bakeri' });
sjekk('PUT mal med platform-tokenet (amendo-login): 200', r.status === 200 && r.json?.mal === 'bakeri', { status: r.status, json: r.json });
await opt({ amendo_test_login_stub: null, amendo_test_login_tokens: null });
r = await putMal({ 'X-Amendo-Kasse-Secret': 'hemmelig-test-123' }, { mal: 'retail' });
sjekk('kasse-secreten gir ingen tilgang: 401', r.status === 401, r.status);

// Rydd: den faste kasse-secreten tilbake for suitene etter.
await get('/amendo-test/v1/opt', { amendo_kasse_secret: 'hemmelig-test-123', amendo_kasse_test_secret: null, amendo_revalidate_secret: null, amendo_frontend_url: null, amendo_nettside_mal: null });
ferdig();
