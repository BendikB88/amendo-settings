// 1.4.60: egne blokker (includes/egne-blokker.php) — kontrakten med
// retail-malen (Bendik 31.12.2026): `egne_blokker` i /settings (sider uten
// html), GET /egen-side/<slug>, rensingen, tidsrommet til minuttet i butikkens
// tidssone, lagringen med markør og flagg, avvist lagring, jobbene ved
// fra/til, ingen bygg, kortet i Design og admin.js i jsdom.
//
// Rutene i mu/v1460-test.php (rensingen, tiden, jobbene, «nå»), lagringen og
// options fra mu/v1454-test.php, revalideringen fanget av mu/v1459-test.php,
// siden fra mu/v1414-test.php.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { JSDOM } from 'jsdom';
import { B, REPO, ADMIN_JS, JQUERY, get, sjekk, ferdig } from '../lib/felles.mjs';

const J = JSON.stringify;
const settings = async () => (await (await fetch(B + '/amendo-settings/v1/settings')).json()).egne_blokker;
const egenSide = async slug => { const r = await fetch(B + '/amendo-settings/v1/egen-side/' + slug); return { status: r.status, json: await r.json() }; };
const lagre = (post, rolle = 'admin') => get('/amendo-test/v1/v1454-lagre', { post, rolle });
const sett = options => get('/amendo-test/v1/v1454-sett', { options });
const raa = options => get('/amendo-test/v1/v1454-sett', { raa: options });
const les = async navn => (await get('/amendo-test/v1/v1460-les', { navn })).verdi;
const rens = async html => get('/amendo-test/v1/v1460-rens', { html });
const tid = async t => get('/amendo-test/v1/v1460-tid', { tid: t });
const jobber = (kjor = false) => get('/amendo-test/v1/v1460-jobber', { kjor });
const side = async (ekstra = '') => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin' + ekstra)).text();
const blokker = (liste, ekstra = {}) => lagre({ egne_blokker: { finnes: '1', blokker: liste }, ...ekstra });
const lagret = async () => JSON.parse((await les('amendo_egne_blokker')) || '[]');

const PLASSER = ['forside_over_hero', 'forside_under_hero', 'forside_under_kategorier', 'forside_over_footer', 'alle_toppstripe', 'alle_over_footer', 'produkt_under_galleri', 'produkt_over_kjopsknapp', 'produkt_under_beskrivelse', 'kategori_over_liste', 'side'];
const tzFor = await les('timezone_string');
await raa({ timezone_string: 'Europe/Oslo', amendo_egne_blokker: null, amendo_test_blokk_naa: null });

// ── Standard ────────────────────────────────────────────────────────────────
console.log('Standard: ingen blokker');
sjekk('/settings: egne_blokker = [] (alltid med)', J(await settings()) === '[]', await settings());
let es = await egenSide('kart');
sjekk('/egen-side/kart uten blokker: 404 amendo_egen_side_ukjent', es.status === 404 && es.json.code === 'amendo_egen_side_ukjent', es);
es = await egenSide('Kart');
sjekk('/egen-side/Kart (store bokstaver): 404, ruten tar bare a–z, 0–9 og bindestrek', es.status === 404, es.status);

// ── Rensingen ───────────────────────────────────────────────────────────────
console.log('\nRensingen');
const ingenAv = (h, ord) => !ord.some(o => h.toLowerCase().includes(o));
let r = await rens('<script>alert(1)</script><p>Hei</p>');
sjekk('script fjernes med innholdet, og sies fra', r.html === '<p>Hei</p>' && r.fjernet.includes('script'), r);
r = await rens('<SCRIPT src="https://x.no/a.js"></SCRIPT><p>a</p><style>p{color:red}</style>');
sjekk('SCRIPT med store bokstaver og style-elementet fjernes', ingenAv(r.html, ['script', 'style', 'color:red']) && r.html.includes('<p>a</p>') && r.fjernet.includes('style'), r);
r = await rens('<p class="pl-ingress" style="color:red" onclick="x()" onmouseover="y()">Tekst</p>');
sjekk('class står; style og on*-attributter fjernes', r.html === '<p class="pl-ingress">Tekst</p>', r.html);
r = await rens('<img src="https://bilder.test/a.jpg" alt="A" class="pl-bilde" onerror="alert(1)" style="width:1px">');
sjekk('img med https: står med alt og class, uten onerror og style', r.html.includes('src="https://bilder.test/a.jpg"') && r.html.includes('class="pl-bilde"') && ingenAv(r.html, ['onerror', 'style']), r.html);
for (const [navn, h] of [['src=x onerror', '<img src=x onerror=alert(1)>'], ['http', '<img src="http://bilder.test/a.jpg">'], ['data:', '<img src="data:image/png;base64,AAAA">'], ['relativ', '<img src="/wp-content/a.jpg">'], ['//', '<img src="//bilder.test/a.jpg">']]) {
  r = await rens('<p>x</p>' + h);
  sjekk(`img ${navn}: fjernet («bilde uten https»)`, r.html === '<p>x</p>' && r.fjernet.includes('bilde uten https'), r);
}
r = await rens('<img src="https://bilder.test/a.jpg" srcset="http://evil.test/a.jpg 2x">');
sjekk('img: srcset fjernes (kunne pekt på http)', !r.html.includes('srcset') && r.html.includes('https://bilder.test/a.jpg'), r.html);
r = await rens('<a href="https://butikk.test/x">a</a> <a href="http://butikk.test">b</a> <a href="mailto:post@butikk.test">c</a> <a href="tel:+4712345678">d</a> <a href="/produkter?kategori=1">e</a> <a href="#topp">f</a>');
sjekk('lenker: https, http, mailto:, tel:, relativ og # står', ['https://butikk.test/x', 'http://butikk.test', 'mailto:post@butikk.test', 'tel:+4712345678', '/produkter?kategori=1', '#topp'].every(u => r.html.includes(`href="${u}"`)), r.html);
for (const [navn, h] of [['javascript:', '<a href="javascript:alert(1)">x</a>'], ['JaVaScRiPt: med tab', '<a href="java\tscript:alert(1)">x</a>'], ['data:', '<a href="data:text/html,<script>alert(1)</script>">x</a>'], ['vbscript:', '<a href="vbscript:x">x</a>']]) {
  r = await rens(h);
  sjekk(`lenke ${navn}: protokollen fjernes`, ingenAv(r.html, ['javascript', 'data:', 'vbscript', '<script']), r.html);
}
for (const [navn, h] of [['form og input', '<form action="https://x.test"><input name="kort"><button>Send</button></form>'], ['object og embed', '<object data="https://x.test/a.swf"></object><embed src="https://x.test/a.swf">'], ['svg med onload', '<svg onload="alert(1)"><circle r="1"/></svg>'], ['textarea og select', '<textarea>a</textarea><select><option>b</option></select>'], ['meta og link', '<meta http-equiv="refresh" content="0;url=https://x.test"><link rel="stylesheet" href="https://x.test/a.css">'], ['base', '<base href="https://x.test/">']]) {
  r = await rens(h + '<p>igjen</p>');
  sjekk(`${navn}: fjernet`, ingenAv(r.html, ['<form', '<input', '<button', '<object', '<embed', '<svg', 'onload', '<textarea', '<select', '<meta', '<link', '<base']) && r.html.endsWith('<p>igjen</p>'), r.html);
}
r = await rens('<p>for</p><svg viewBox="0 0 10 10"><text x="1">hemmelig</text><title>tittel</title><circle r="1"/></svg><p>igjen</p>');
sjekk('svg fjernes MED innholdet (som malen): ingen tekst fra svg igjen', r.html === '<p>for</p><p>igjen</p>' && (r.fjernet || []).join(' ').includes('svg'), r);
r = await rens('<SVG><text>hemmelig</text></SVG><p>igjen</p>');
sjekk('SVG med store bokstaver: også med innholdet', r.html === '<p>igjen</p>', r.html);
// iframe
const IFRAME_OK = [
  ['YouTube', 'https://www.youtube.com/embed/abc123'],
  ['YouTube uten informasjonskapsler', 'https://www.youtube-nocookie.com/embed/abc123'],
  ['Twitch-spiller (uten parent — malen legger det til)', 'https://player.twitch.tv/?channel=butikk'],
  ['Twitch-klipp', 'https://clips.twitch.tv/embed?clip=abc'],
  ['Instagram', 'https://www.instagram.com/p/ABC123/embed'],
  ['Vimeo', 'https://player.vimeo.com/video/123'],
  ['Google Maps', 'https://www.google.com/maps/embed?pb=!1m18!1m12'],
  ['vertsnavn med store bokstaver', 'https://WWW.YOUTUBE.COM/embed/abc123'],
];
for (const [navn, src] of IFRAME_OK) {
  r = await rens(`<iframe src="${src}" width="560" height="315" title="Video" allow="autoplay; fullscreen" allowfullscreen loading="lazy" referrerpolicy="strict-origin" frameborder="0"></iframe>`);
  sjekk(`iframe ${navn}: står med de tillatte attributtene`, r.html.startsWith('<iframe') && r.html.includes(`src="${src.replace(/&/g, '&amp;')}"`) && ['width="560"', 'height="315"', 'title="Video"', 'allow="autoplay; fullscreen"', 'allowfullscreen', 'loading="lazy"', 'referrerpolicy="strict-origin"', 'frameborder="0"'].every(a => r.html.includes(a)) && !r.fjernet.length, r);
}
r = await rens('<iframe src="https://www.youtube.com/embed/abc" srcdoc="<script>alert(1)</script>" onload="alert(1)" style="border:0" class="pl-video" name="x" sandbox=""></iframe>');
sjekk('iframe: srcdoc, onload, style og ukjente attributter (også class) fjernes', r.html === '<iframe src="https://www.youtube.com/embed/abc"></iframe>', r.html);
const IFRAME_NEI = [
  ['en vert som bare ligner', 'https://www.youtube.com.evil.test/embed/abc', 'iframe fra www.youtube.com.evil.test'],
  ['youtube.com uten www', 'https://youtube.com/embed/abc', 'iframe fra youtube.com'],
  ['http', 'http://www.youtube.com/embed/abc', 'iframe fra www.youtube.com'],
  ['uten skjema (//)', '//www.youtube.com/embed/abc', 'iframe'],
  ['javascript:', 'javascript:alert(1)', 'iframe'],
  ['data:', 'data:text/html,<script>alert(1)</script>', 'iframe'],
  ['brukernavn i adressen', 'https://x@www.youtube.com/embed/abc', 'iframe'],
  ['annen port', 'https://www.youtube.com:8443/embed/abc', 'iframe'],
  ['Google utenfor /maps/embed', 'https://www.google.com/search?q=x', 'iframe fra www.google.com'],
  ['Google /maps/embedx', 'https://www.google.com/maps/embedx?pb=1', 'iframe fra www.google.com'],
  ['Google /maps (ikke embed)', 'https://www.google.com/maps/place/x', 'iframe fra www.google.com'],
  ['maps.google.com', 'https://maps.google.com/maps?q=x&output=embed', 'iframe fra maps.google.com'],
  ['uten src', '', 'iframe'],
];
for (const [navn, src, grunn] of IFRAME_NEI) {
  r = await rens(`<p>a</p><iframe src="${src}">tekst inni</iframe><p>b</p>`);
  sjekk(`iframe ${navn}: fjernet med innholdet, og sagt fra`, r.html === '<p>a</p><p>b</p>' && r.fjernet.some(f => f.startsWith(grunn)), r);
}
r = await rens('<IFRAME SRC="https://evil.test/x"></IFRAME><iframe src="https://evil.test/y">');
sjekk('IFRAME med store bokstaver og uten slutttagg: fjernet', !/iframe/i.test(r.html), r.html);
r = await rens('Bare tekst, æøå & <b>fet</b>');
sjekk('vanlig tekst og formatering står (æøå, &, <b>)', r.html.includes('æøå') && r.html.includes('<b>fet</b>') && !r.fjernet.length, r);

// ── Lagring ─────────────────────────────────────────────────────────────────
console.log('\nLagring fra admin');
const KART = '<iframe src="https://www.google.com/maps/embed?pb=1" width="600" height="450"></iframe><p>SIDEINNHOLD-1460</p>';
let lr = await blokker([
  { plass: 'forside_over_hero', html: '<p class="pl-stripe">Julesalg</p><script>alert(1)</script>', navn: 'Julesalg' },
  { plass: 'side', slug: 'kart', tittel: 'Finn oss', beskrivelse: 'Kart over butikkene', html: KART },
  { plass: 'hemmelig', html: '<p>ukjent plass</p>' },
  { plass: '', html: '', slug: '' },
  { plass: 'alle_toppstripe', html: '<p>Fri frakt over 500 kr</p>' },
]);
let s = await settings();
sjekk('lagret (saved) og ukjent plass/tom rad ikke med', /saved=1/.test(lr.til || '') && s.length === 3, [lr.til, s]);
sjekk('vanlig blokk: feltene i rekkefølge { id, plass, html, fra, til }, renset, fra/til null', J(Object.keys(s[0])) === J(['id', 'plass', 'html', 'fra', 'til']) && s[0].plass === 'forside_over_hero' && s[0].html === '<p class="pl-stripe">Julesalg</p>' && s[0].fra === null && s[0].til === null, s[0]);
sjekk('side: { id, plass, slug, tittel, beskrivelse, fra, til } — INGEN html i /settings', J(Object.keys(s[1])) === J(['id', 'plass', 'slug', 'tittel', 'beskrivelse', 'fra', 'til']) && s[1].slug === 'kart' && s[1].tittel === 'Finn oss' && s[1].beskrivelse === 'Kart over butikkene', s[1]);
sjekk('sideinnholdet står ikke noe sted i /settings', !J(await (await fetch(B + '/amendo-settings/v1/settings')).json()).includes('SIDEINNHOLD-1460'));
sjekk('rekkefølgen fra admin og ID-ene blokk-1, blokk-2, blokk-3', J(s.map(b => b.id)) === J(['blokk-1', 'blokk-2', 'blokk-3']) && s[2].plass === 'alle_toppstripe', s.map(b => [b.id, b.plass]));
es = await egenSide('kart');
sjekk('/egen-side/kart: 200 { slug, tittel, beskrivelse, html, fra, til } med kartet', es.status === 200 && J(Object.keys(es.json)) === J(['slug', 'tittel', 'beskrivelse', 'html', 'fra', 'til']) && es.json.html.includes('https://www.google.com/maps/embed?pb=1') && es.json.html.includes('SIDEINNHOLD-1460') && es.json.tittel === 'Finn oss', es);
sjekk('/egen-side/ukjent: 404 som uten blokker', (await egenSide('ukjent')).status === 404);
const html = await side();
sjekk('admin etter lagringen: «Noe ble fjernet» med blokk 1 og script', html.includes('Noe ble fjernet fra HTML-en') && /blokk 1: script/.test(html), html.match(/Noe ble fjernet[^<]*/)?.[0]);
sjekk('admin neste gang: beskjeden er borte', !(await side()).includes('Noe ble fjernet fra HTML-en'));

// Uendret uten markør og med tomt flagg
const for1 = await les('amendo_egne_blokker');
await lagre({ butikk_slagord: 'Slagord 1460' });
sjekk('lagring uten markøren egne_blokker[finnes]: urørt', (await les('amendo_egne_blokker')) === for1);
await blokker([], { amendo_endret: { egne_blokker: '' } });
sjekk('lagring med flagget amendo_endret[egne_blokker] tomt (en annen fane): urørt', (await les('amendo_egne_blokker')) === for1);

// Stabile ID-er
let l = await lagret();
await blokker([{ ...l[2] }, { ...l[0] }, { plass: 'kategori_over_liste', html: '<p>Ny</p>' }, { ...l[1] }]);
s = await settings();
sjekk('flyttet: ID-ene følger blokkene, den nye får blokk-4 (ingen gjenbruk)', J(s.map(b => b.id)) === J(['blokk-3', 'blokk-1', 'blokk-4', 'blokk-2']) && s[2].plass === 'kategori_over_liste', s.map(b => b.id));
await blokker([{ id: 'blokk-1', plass: 'alle_over_footer', html: '<p>a</p>' }, { id: 'blokk-1', plass: 'alle_over_footer', html: '<p>b</p>' }, { id: '<script>', plass: 'alle_over_footer', html: '<p>c</p>' }]);
s = await settings();
sjekk('samme ID to ganger og en ugyldig ID: unike blokk-N', new Set(s.map(b => b.id)).size === 3 && s.every(b => /^blokk-\d+$/.test(b.id)), s.map(b => b.id));
await blokker([{ plass: 'alle_over_footer', html: '<script>alert(1)</script>' }, { plass: 'alle_over_footer', html: '<p>står</p>' }]);
s = await settings();
sjekk('en blokk som blir tom av rensingen, lagres ikke', s.length === 1 && s[0].html === '<p>står</p>', s);

// Avvist lagring
console.log('\nAvvist lagring (hele lagringen, ingenting lagret)');
const godkjent = [{ plass: 'side', slug: 'kart', tittel: 'Kart', html: '<p>k</p>' }];
await blokker(godkjent);
const for2 = await les('amendo_egne_blokker');
const AVVIST = [
  ['to sider med samme adresse', [{ plass: 'side', slug: 'kart', tittel: 'A', html: '' }, { plass: 'side', slug: 'kart', tittel: 'B', html: '' }], '/kart er brukt av blokk 1'],
  ['adresse med store bokstaver og mellomrom', [{ plass: 'side', slug: 'Kart Side', tittel: 'A' }], 'adressen kan bare ha'],
  ['adresse med æøå', [{ plass: 'side', slug: 'kjøp', tittel: 'A' }], 'adressen kan bare ha'],
  ['adresse på 61 tegn', [{ plass: 'side', slug: 'a'.repeat(61), tittel: 'A' }], 'adressen kan bare ha'],
  ['side uten adresse', [{ plass: 'side', slug: '', tittel: 'A' }], 'adressen kan bare ha'],
  ['side uten tittel', [{ plass: 'side', slug: 'kart', tittel: '  ' }], 'siden mangler tittel'],
  ['HTML på 50 001 tegn', [{ plass: 'alle_over_footer', html: 'a'.repeat(50001) }], 'over 50 000 tegn'],
  ['51 blokker', Array.from({ length: 51 }, (_, i) => ({ plass: 'alle_over_footer', html: `<p>${i}</p>` })), 'over 50 blokker (51)'],
];
for (const [navn, liste, tekst] of AVVIST) {
  lr = await blokker(liste);
  const sidetekst = await side('&blokker_feil=1');
  sjekk(`${navn}: avvist (blokker_feil), ingenting lagret, beskjeden sier hvorfor`, /blokker_feil=1/.test(lr.til || '') && !/saved=1/.test(lr.til || '') && (await les('amendo_egne_blokker')) === for2 && sidetekst.includes('Ikke lagret: Egne blokker') && sidetekst.includes(tekst), [lr.til, sidetekst.match(/Ikke lagret: Egne blokker[^<]*/)?.[0]]);
}
lr = await blokker(godkjent.concat([{ plass: 'side', slug: 'kart', tittel: 'B' }]), { butikk_slagord: 'Skal ikke lagres 1460' });
sjekk('avvist: heller ikke de andre feltene i samme lagring', /blokker_feil=1/.test(lr.til || '') && (await les('amendo_butikk_slagord')) !== 'Skal ikke lagres 1460', await les('amendo_butikk_slagord'));
lr = await blokker([{ plass: 'alle_over_footer', html: 'a'.repeat(50000) }, ...Array.from({ length: 49 }, (_, i) => ({ plass: 'side', slug: 'side-' + i, tittel: 'S' + i }))]);
s = await settings();
sjekk('akkurat 50 blokker og 50 000 tegn: lagret', /saved=1/.test(lr.til || '') && s.length === 50 && s[0].html.length === 50000, [lr.til, s.length]);
lr = await blokker([{ plass: 'side', slug: 'kart', tittel: 'Kart', beskrivelse: 'x'.repeat(200) }]);
s = await settings();
sjekk('beskrivelse over 160 tegn: kuttet til 160 (ikke avvist)', /saved=1/.test(lr.til || '') && s[0].beskrivelse.length === 160, s[0]?.beskrivelse?.length);

// Rensing ved utlevering
console.log('\nRensing også ved utlevering');
await raa({ amendo_egne_blokker: J([{ id: 'blokk-1', plass: 'alle_toppstripe', html: '<p onclick="x()">a</p><script>alert(1)</script>' }, { id: 'blokk-2', plass: 'side', slug: 'rett-i-db', tittel: 'T', html: '<iframe src="https://evil.test/x"></iframe><p>ok</p>' }, { id: 'blokk-3', plass: 'side', slug: 'rett-i-db', tittel: 'Dobbel', html: '<p>nei</p>' }]) });
s = await settings();
es = await egenSide('rett-i-db');
sjekk('skrevet rett i databasen: /settings renser (ingen onclick/script)', s[0].html === '<p>a</p>', s[0]);
sjekk('skrevet rett i databasen: /egen-side renser (ingen iframe fra evil.test), og den første med adressen vinner', es.status === 200 && es.json.html === '<p>ok</p>' && es.json.tittel === 'T' && s.length === 2, [es, s.length]);
await raa({ amendo_egne_blokker: 'ikke json' });
sjekk('ødelagt option: [] og 404', J(await settings()) === '[]' && (await egenSide('rett-i-db')).status === 404);

// ── Tidsrommet ──────────────────────────────────────────────────────────────
console.log('\nTidsrommet (Europe/Oslo, til minuttet)');
let t = await tid('2027-06-15T12:00');
const NAA = t.ts;
sjekk('sommertid: ISO med +02:00', t.iso === '2027-06-15T12:00:00+02:00' && t.tz === 'Europe/Oslo', t);
t = await tid('2027-01-15T12:00');
sjekk('vintertid: ISO med +01:00', t.iso === '2027-01-15T12:00:00+01:00', t);
const [f, e] = [await tid('2027-03-28T01:30'), await tid('2027-03-28T03:30')];
sjekk('over overgangen til sommertid: 01:30 → 03:30 er én time', e.ts - f.ts === 3600 && f.iso.endsWith('+01:00') && e.iso.endsWith('+02:00'), [f, e]);
for (const v of ['2027-02-30T10:00', '2027-06-15T25:00', '2027-06-15T12:60', 'i morgen', '2027-06-15', '<script>']) sjekk(`ugyldig tid «${v}»: tom (= ingen grense)`, (await tid(v)).lagret === '', v);
sjekk('«2027-06-15 12:00» (mellomrom) og sekunder godtas', (await tid('2027-06-15 12:00')).lagret === '2027-06-15T12:00' && (await tid('2027-06-15T12:00:59')).lagret === '2027-06-15T12:00');

await raa({ amendo_test_blokk_naa: String(NAA) });
await blokker([
  { plass: 'alle_toppstripe', html: '<p>A starter nå</p>', fra: '2027-06-15T12:00' },
  { plass: 'alle_toppstripe', html: '<p>B slutter nå</p>', til: '2027-06-15T12:00' },
  { plass: 'alle_toppstripe', html: '<p>C om ett minutt</p>', fra: '2027-06-15T12:01', til: '2027-06-20T00:00' },
  { plass: 'alle_toppstripe', html: '<p>D til før fra</p>', fra: '2027-06-16T12:00', til: '2027-06-16T11:00' },
  { plass: 'alle_toppstripe', html: '<p>E til = fra</p>', fra: '2027-06-16T12:00', til: '2027-06-16T12:00' },
  { plass: 'alle_toppstripe', html: '<p>F slutter om ett minutt</p>', til: '2027-06-15T12:01' },
  { plass: 'side', slug: 'kommer', tittel: 'Kommer', html: '<p>k</p>', fra: '2027-07-01T00:00' },
  { plass: 'side', slug: 'utlopt', tittel: 'Utløpt', html: '<p>u</p>', til: '2027-06-01T00:00' },
  { plass: 'side', slug: 'na', tittel: 'Nå', html: '<p>n</p>', fra: '2027-06-01T00:00', til: '2027-07-01T00:00' },
]);
s = await settings();
const tekster = s.map(b => b.html || b.slug);
sjekk('/settings: aktive og planlagte, ikke utløpte eller «til ≤ fra»', J(tekster) === J(['<p>A starter nå</p>', '<p>C om ett minutt</p>', '<p>F slutter om ett minutt</p>', 'kommer', 'na']), tekster);
sjekk('fra/til i /settings som ISO med offset', s[1].fra === '2027-06-15T12:01:00+02:00' && s[1].til === '2027-06-20T00:00:00+02:00' && s[0].til === null, [s[1].fra, s[1].til]);
sjekk('/egen-side: planlagt = 404, utløpt = 404, nå = 200', (await egenSide('kommer')).status === 404 && (await egenSide('utlopt')).status === 404 && (await egenSide('na')).status === 200);
await raa({ amendo_test_blokk_naa: String(NAA + 60) });
s = await settings();
sjekk('ett minutt senere: F er ute (til er ikke med), C er med', J(s.map(b => b.html || b.slug)) === J(['<p>A starter nå</p>', '<p>C om ett minutt</p>', 'kommer', 'na']), s.map(b => b.html || b.slug));
await raa({ amendo_test_blokk_naa: String(NAA - 60) });
sjekk('ett minutt før: A er planlagt (med i /settings), og siden «na» gjelder', (await settings()).some(b => b.html === '<p>A starter nå</p>') && (await egenSide('na')).status === 200);
const adminTid = await side();
sjekk('admin: statusene Vises nå, Vises fra …, Utløpt og «vises aldri»', ['Vises nå', 'Vises fra 15.6.2027 12:01', 'Utløpt', 'vises aldri'].every(x => adminTid.includes(x)), ['Vises nå', 'Vises fra 15.6.2027 12:01', 'Utløpt', 'vises aldri'].filter(x => !adminTid.includes(x)));
await raa({ amendo_test_blokk_naa: null });

// ── Jobbene ved fra/til og revalideringen ───────────────────────────────────
console.log('\nRevalidering og jobbene');
await raa({ amendo_frontend_url: 'https://butikk.test', amendo_revalidate_secret: 'rev-1460', amendo_test_reval_fang: '1', amendo_test_reval: null, amendo_deploy_hook: 'https://api.vercel.com/v1/integrations/deploy/prj_1460/abc' });
await get('/amendo-test/v1/v1454-bygg', { nullstill: true });
await blokker([
  { plass: 'alle_toppstripe', html: '<p>1</p>', fra: '2030-05-01T10:00', til: '2030-05-02T10:00' },
  { plass: 'side', slug: 'jul', tittel: 'Jul', fra: '2030-05-01T10:00', til: '2030-12-24T18:30' },
  { plass: 'alle_toppstripe', html: '<p>gammel</p>', fra: '2020-01-01T00:00', til: '2020-01-02T00:00' },
]);
const tsr = async v => (await tid(v)).ts;
let jb = await jobber();
const forventet = [await tsr('2030-05-01T10:00'), await tsr('2030-05-02T10:00'), await tsr('2030-12-24T18:30')];
sjekk('én jobb per framtidig fra/til (felles tid = én), sekundet etter, i rekkefølge; ingen for fortiden', J(jb.jobber.map(x => [x.ts, x.args[0]])) === J(forventet.map(x => [x + 1, x])), [jb.jobber, forventet]);
let rev = (await les('amendo_test_reval')) || [];
sjekk('lagringen varslet nettsiden med innstillinger og side (som alle lagringer)', rev.length >= 1 && rev[0].includes('innstillinger') && rev[0].includes('side'), rev);
sjekk('ingen nytt bygg (deploy hook satt): egne blokker står ikke på bygglista', jb.bygg === null, jb.bygg);
await raa({ amendo_test_reval: null });
jb = await jobber(true);
rev = (await les('amendo_test_reval')) || [];
sjekk('jobben: ett kall med ["innstillinger", "side"], ingen bygg', rev.length === 1 && J([...rev[0]].sort()) === J(['innstillinger', 'side']) && (await jobber()).bygg === null, rev);
sjekk('jobben er borte etter kjøringen, de andre står', (await jobber()).jobber.length === 2);
await blokker([{ plass: 'alle_toppstripe', html: '<p>2</p>', fra: '2031-01-01T00:00' }]);
jb = await jobber();
sjekk('ny lagring: de gamle jobbene borte, bare de nye', jb.jobber.length === 1 && jb.jobber[0].args[0] === await tsr('2031-01-01T00:00'), jb.jobber);
await blokker([]);
sjekk('alle slettet: ingen jobber og [] i /settings', (await jobber()).jobber.length === 0 && J(await settings()) === '[]');
await raa({ amendo_test_reval_fang: null, amendo_test_reval: null, amendo_frontend_url: null, amendo_revalidate_secret: null, amendo_deploy_hook: null });

// ── Admin ───────────────────────────────────────────────────────────────────
console.log('\nAdmin');
await blokker([{ plass: 'forside_under_hero', html: '<p>Rad 1</p>', navn: 'Første' }, { plass: 'side', slug: 'kart', tittel: 'Kart', html: '<p>k</p>' }]);
const adm = await side();
const dom = new JSDOM(adm, { url: 'http://localhost/wp-admin/admin.php?page=amendo-settings#design', runScripts: 'outside-only' });
const w = dom.window;
const d = w.document;
const kort = d.querySelector('#tab-design #egne-blokker');
sjekk('kortet «Egne blokker» står i fanen Design, med lagringsdel og markør', !!kort && kort.getAttribute('data-amendo-del') === 'egne_blokker' && !!kort.querySelector(':scope > input.amendo-endret[name="amendo_endret[egne_blokker]"]') && !!kort.querySelector('input[name="egne_blokker[finnes]"][value="1"]'));
const valg = [...kort.querySelectorAll('.blokk-rad select.blokk-plass')[0].options].map(o => o.value).filter(Boolean);
sjekk('plassene i nedtrekkslista: nøyaktig de elleve avtalte (forside_under_kategorier fra 1.4.61), i rekkefølge', J(valg) === J(PLASSER), valg);
sjekk('radene: navnet i overskriften, sidefeltene skjult for en vanlig blokk og vist for en side', kort.querySelector('.blokk-tittel').textContent === 'Første' && kort.querySelectorAll('.blokk-rad')[0].querySelector('.blokk-bare-side').hidden && !kort.querySelectorAll('.blokk-rad')[1].querySelector('.blokk-bare-side').hidden);
sjekk('malen til nye rader ligger i <template> (ikke i skjemaet)', !!kort.querySelector('template#blokk-mal') && d.querySelectorAll('#blokk-liste .blokk-rad').length === 2);
sjekk('feltene: HTML (maxlength 50000), Vis fra/Vis til som datetime-local', !!kort.querySelector('textarea[name="egne_blokker[blokker][0][html]"][maxlength="50000"]') && kort.querySelectorAll('#blokk-liste input[type="datetime-local"]').length === 4);
const feilJs = [];
w.addEventListener('error', e => feilJs.push(e.message));
w.confirm = () => true;
w.eval(readFileSync(JQUERY, 'utf8'));
w.eval('window.jQuery = jQuery.noConflict(true);');
w.eval(readFileSync(ADMIN_JS, 'utf8'));
await new Promise(res => w.jQuery(res));
const flagg = () => kort.querySelector(':scope > input.amendo-endret').value;
sjekk('jsdom: ingen endring = flagget tomt', flagg() === '');
d.querySelector('#blokk-legg-til').click();
const rader = () => [...d.querySelectorAll('#blokk-liste .blokk-rad')];
const nyttNavn = rader()[2]?.querySelector('select.blokk-plass')?.name || '';
sjekk('jsdom: «Legg til blokk» gir en ny rad med et nummer ingen andre har, og merker delen endret', rader().length === 3 && /^egne_blokker\[blokker\]\[\d+\]\[plass\]$/.test(nyttNavn) && !['egne_blokker[blokker][0][plass]', 'egne_blokker[blokker][1][plass]'].includes(nyttNavn) && flagg() === '1', [nyttNavn, flagg()]);
const ny = rader()[2];
const plass = ny.querySelector('select.blokk-plass');
plass.value = 'side';
plass.dispatchEvent(new w.Event('change', { bubbles: true }));
sjekk('jsdom: plass «Egen side» viser adresse, tittel og beskrivelse', !ny.querySelector('.blokk-bare-side').hidden);
plass.value = 'alle_toppstripe';
plass.dispatchEvent(new w.Event('change', { bubbles: true }));
sjekk('jsdom: en annen plass skjuler dem igjen', ny.querySelector('.blokk-bare-side').hidden);
ny.querySelector('.blokk-opp').click();
sjekk('jsdom: ↑ flytter raden opp', rader()[1] === ny);
ny.querySelector('.blokk-opp').click();
ny.querySelector('.blokk-opp').click();
sjekk('jsdom: ↑ øverst gjør ingenting', rader()[0] === ny);
ny.querySelector('.blokk-ned').click();
sjekk('jsdom: ↓ flytter raden ned', rader()[1] === ny);
ny.querySelector('.blokk-slett').click();
sjekk('jsdom: Slett fjerner raden', rader().length === 2 && !rader().includes(ny));
sjekk('jsdom: ingen JS-feil', feilJs.length === 0, feilJs);
await blokker([]);

// ── Malene og kildekoden ────────────────────────────────────────────────────
console.log('\nMalene og kildekoden');
const malKilde = readFileSync(resolve(REPO, 'includes/nettside-mal.php'), 'utf8');
const bakeri = malKilde.slice(malKilde.indexOf("'bakeri' => ["), malKilde.indexOf("'retail' => ["));
const retail = malKilde.slice(malKilde.indexOf("'retail' => [")).split('\n];')[0];
sjekk('bakeri-malen skjuler kortet (#egne-blokker), retail-malen ikke', bakeri.includes("'#egne-blokker'") && !retail.includes('egne-blokker'));
const kilde = readFileSync(resolve(REPO, 'includes/egne-blokker.php'), 'utf8').replace(/\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, '');
sjekk('kildekoden: ingen logging, ingen wp_remote_*, ingen bygg', !/error_log|wc_get_logger|wp_remote_|amendo_bygg_/.test(kilde));
const bygg = readFileSync(resolve(REPO, 'includes/bygg.php'), 'utf8');
sjekk('bygglista nevner ikke egne blokker', !/egne_blokker|egne-blokker/.test(bygg));

await raa({ timezone_string: tzFor ?? '', amendo_egne_blokker: null, amendo_test_blokk_naa: null });
ferdig();
