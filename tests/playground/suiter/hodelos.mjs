// 1.4.61: modulen «Hodeløs modus» (includes/moduler/hodelos.php). Oppsettet
// og e-postene i mu/v1461-test.php, e-post fanget av mu/v1429-test.php.
// Ekte sidevisninger mot Playground (node:http, så Host og Cookie kan settes).
import http from 'node:http';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { JSDOM } from 'jsdom';
import { URL_, B, REPO, ADMIN_JS, JQUERY, get, sjekk, ferdig } from '../lib/felles.mjs';

const FRONT = 'https://nettside1461.test';
const pg = new URL(URL_);
const WPVERT = pg.host;

/** En forespørsel uten å følge omdirigeringer. */
function be(sti, { metode = 'GET', vert = WPVERT, kake = null, body = null } = {}) {
  return new Promise((ok, nei) => {
    const headers = { host: vert };
    if (kake) headers.cookie = `${kake.navn}=${encodeURIComponent(kake.verdi)}`;
    if (body !== null) { headers['content-type'] = 'application/x-www-form-urlencoded'; headers['content-length'] = Buffer.byteLength(body); }
    const r = http.request({ hostname: pg.hostname, port: pg.port, path: sti, method: metode, headers }, res => {
      let data = '';
      res.on('data', d => { if (data.length < 400000) data += d; });
      res.on('end', () => ok({ status: res.statusCode, location: res.headers.location || null, robots: res.headers['x-robots-tag'] || null, av: res.headers['x-redirect-by'] || null, tekst: data }));
    });
    r.on('error', nei);
    r.setTimeout(120000, () => r.destroy(new Error('tidsavbrudd')));
    if (body !== null) r.write(body);
    r.end();
  });
}
const sett = b => get('/amendo-test/v1/v1461-sett', b);
const sti = u => { const x = new URL(u); return x.pathname + x.search; };

// ── Oppsett ─────────────────────────────────────────────────────────────────
console.log('Oppsett');
await sett({ moduler: [], frontend: FRONT });
const d = await get('/amendo-test/v1/v1461-data');
await sett({ flush: true });
sjekk('testdata: produkt, kategori, side og ventende ordre', d.produkt_id > 0 && d.kat_id > 0 && d.side_id > 0 && d.ordre_id > 0, d);
sjekk('kassen heter /kassen/ og betalingslenken har order-pay', /\/kassen\/order-pay\/\d+\/\?pay_for_order=true&key=/.test(d.betal), d.betal);

// ── Av ──────────────────────────────────────────────────────────────────────
console.log('\nModulen av');
let r = await be('/');
sjekk('av: forsiden svarer som før (ingen 301)', r.status === 200 && !r.location, [r.status, r.location]);
r = await be('/produkt/test-1461/');
sjekk('av: produktsiden som før', r.status === 200, r.status);
sjekk('av: ingen X-Robots-Tag fra oss', r.robots === null, r.robots);
let l = await get('/amendo-test/v1/v1461-lenker', d);
sjekk('av: produktlenkene har WordPress-verten', l.permalink.startsWith(`http://${WPVERT}/produkt/test-1461`) && l.kategori.startsWith(`http://${WPVERT}/produktkategori/kat-1461`), l);
let e = await get('/amendo-test/v1/v1461-epost', { type: 'customer_invoice', ordre_id: d.ordre_id });
sjekk('av: e-posten urørt (ingen lenke til nettsiden)', e.antall === 1 && !e.epost.includes(FRONT), e.antall);

// ── På ──────────────────────────────────────────────────────────────────────
const satt = await sett({ moduler: ['hodelos'], frontend: FRONT });
sjekk('modulen og Frontend-URL lagret', satt.moduler === '["hodelos"]' && satt.frontend === FRONT, satt);
const st = await get('/amendo-test/v1/v1461-status');
sjekk('modulen lastet og ser Frontend-URL', st.lastet === true && st.mal?.opphav === FRONT, st);
console.log('\nOmdirigering');
for (const [navn, s] of [['forsiden', '/'], ['produktsiden', '/produkt/test-1461/'], ['kategorien', '/produktkategori/kat-1461/'], ['en side med spørrestreng', '/om-oss-1461/?a=1&b=%C3%A6'], ['en sti som ikke finnes', '/finnes-ikke-1461/']]) {
  r = await be(s);
  sjekk(`${navn}: 301 til Frontend-URL med samme sti`, r.status === 301 && r.location === FRONT + s, [r.status, r.location]);
}
sjekk('X-Redirect-By: amendo-settings', r.av === 'amendo-settings', r.av);
r = await be('/produkt/test-1461/', { metode: 'HEAD' });
sjekk('HEAD: 301', r.status === 301 && r.location === FRONT + '/produkt/test-1461/', [r.status, r.location]);
r = await be('/', { metode: 'POST', body: 'a=1' });
sjekk('POST: ikke omdirigert', r.status !== 301, r.status);

console.log('\nUnntak');
for (const [navn, s] of [
  ['betal ordre (/kassen/order-pay/)', sti(d.betal)],
  ['kvitteringen (/kassen/order-received/)', sti(d.kvittering)],
  ['nytt passord (lost-password)', sti(d.passord)],
  ['wp-login.php?action=rp', '/wp-login.php?action=rp&key=abc&login=x'],
  ['wp-login.php', '/wp-login.php'],
  ['/.well-known/', '/.well-known/apple-developer-merchantid-domain-association'],
  ['robots.txt', '/robots.txt'],
  ['forhåndsvisning', `/?p=${d.produkt_id}&preview=true`],
  ['wp-sitemap.xml', '/wp-sitemap.xml'],
  ['sitemap_index.xml (Rank Math)', '/sitemap_index.xml'],
  ['wc-api', '/?wc-api=test1461'],
  ['wc-ajax', '/?wc-ajax=get_refreshed_fragments'],
  ['REST', '/?rest_route=/amendo-settings/v1/settings'],
  ['wp-admin', '/wp-admin/'],
  ['admin-ajax', '/wp-admin/admin-ajax.php'],
  ['wp-cron', '/wp-cron.php'],
]) {
  r = await be(s);
  sjekk(`${navn}: ikke til nettsiden`, !(r.location || '').startsWith(FRONT), [r.status, r.location]);
}
r = await be('/kassen/order-pay/' + d.ordre_id + '/?pay_for_order=true&key=feil');
sjekk('order-pay med feil nøkkel: fortsatt WordPress sin side', !(r.location || '').startsWith(FRONT), [r.status, r.location]);

console.log('\nInnloggede');
const redaktor = await get('/amendo-test/v1/v1461-kake', { rolle: 'editor' });
const butikk = await get('/amendo-test/v1/v1461-kake', { rolle: 'shop_manager' });
const kunde = await get('/amendo-test/v1/v1461-kake', { rolle: 'customer' });
sjekk('rollene: redaktør og butikkansvarlig kan redigere, kunden ikke', redaktor.kan_redigere && butikk.kan_redigere && !kunde.kan_redigere, [redaktor.kan_redigere, butikk.kan_redigere, kunde.kan_redigere]);
r = await be('/produkt/test-1461/', { kake: redaktor });
sjekk('redaktør: ser WordPress-siden (200)', r.status === 200 && !r.location, [r.status, r.location]);
sjekk('redaktør: siden har noindex', /<meta name=['"]robots['"] content=['"][^'"]*noindex/.test(r.tekst) && /noindex/.test(r.robots || ''), r.robots);
r = await be('/', { kake: butikk });
sjekk('butikkansvarlig: ikke omdirigert', r.status === 200, r.status);
r = await be('/', { kake: kunde });
sjekk('innlogget kunde: omdirigert som alle andre', r.status === 301 && r.location === FRONT + '/', [r.status, r.location]);

console.log('\nIngen løkke');
r = await be('/produkt/test-1461/', { vert: 'nettside1461.test' });
// (WordPress sin egen kanoniske omdirigering til home_url kan komme — den er ikke vår.)
sjekk('verten er Frontend-URL sin: ikke omdirigert til nettsiden', !(r.location || '').startsWith(FRONT) && r.av !== 'amendo-settings', [r.status, r.location, r.av]);
r = await be('/', { vert: 'NETTSIDE1461.TEST' });
sjekk('også med store bokstaver', !(r.location || '').toLowerCase().startsWith(FRONT) && r.av !== 'amendo-settings', [r.status, r.location, r.av]);

console.log('\nnoindex');
r = await be('/?rest_route=/amendo-settings/v1/settings');
sjekk('REST: X-Robots-Tag noindex, nofollow', r.robots === 'noindex, nofollow', r.robots);
r = await be('/wp-login.php');
sjekk('wp-login.php: X-Robots-Tag noindex', /noindex/.test(r.robots || ''), r.robots);
r = await be('/robots.txt');
sjekk('robots.txt: ingen Disallow: / fra oss', !/Disallow:\s*\/\s*$/m.test(r.tekst) || r.status !== 200, r.tekst.slice(0, 200));

console.log('\nProduktlenker (produktstrømmene)');
l = await get('/amendo-test/v1/v1461-lenker', d);
sjekk('get_permalink(): Frontend-URL + /produkt/<slug>/ (Google for WooCommerce, Facebook)', l.permalink === FRONT + '/produkt/test-1461/', l.permalink);
sjekk('WC_Product::get_permalink(): det samme', l.wc_permalink === FRONT + '/produkt/test-1461/', l.wc_permalink);
sjekk('som en jobb (WP-cron/Action Scheduler): det samme', l.cron_permalink === FRONT + '/produkt/test-1461/', l.cron_permalink);
sjekk('kategorien: Frontend-URL + /produktkategori/<sti>/', l.kategori === FRONT + '/produktkategori/kat-1461/', l.kategori);
sjekk('en WordPress-side: urørt', l.side.startsWith(`http://${WPVERT}/`), l.side);
sjekk('forhåndsvisning: WordPress-verten', l.forhandsvis.startsWith(`http://${WPVERT}/`) && /preview=true/.test(l.forhandsvis), l.forhandsvis);
sjekk('home_url urørt', l.hjem === `http://${WPVERT}/`, l.hjem);
const store = await (await fetch(`${URL_}/?rest_route=/wc/store/v1/products/${d.produkt_id}`)).json();
sjekk('Store API (wc/store): permalink som før', String(store.permalink || '').startsWith(`http://${WPVERT}/produkt/test-1461`), store.permalink);
const term = await (await fetch(`${URL_}/?rest_route=/wp/v2/product_cat/${d.kat_id}`)).json();
sjekk('wp/v2/product_cat: link som før', String(term.link || '').startsWith(`http://${WPVERT}/produktkategori/kat-1461`), term.link);

console.log('\nE-post');
const lenker = html => [...html.matchAll(/href=["']([^"']+)["']/g)].map(m => m[1].replace(/&amp;/g, '&'));
e = await get('/amendo-test/v1/v1461-epost', { type: 'customer_invoice', ordre_id: d.ordre_id });
let ls = lenker(e.epost || '');
sjekk('faktura-e-posten sendt', e.antall === 1, e.antall);
sjekk('«betal ordre» beholder WordPress-verten', ls.some(u => u.startsWith(`http://${WPVERT}/kassen/order-pay/`)) && !ls.some(u => u.startsWith(FRONT + '/kassen/order-pay')), ls);
sjekk('andre lenker (forsiden, en side) får Frontend-URL', ls.includes(FRONT + '/') && ls.includes(FRONT + '/om-oss-1461/'), ls);
sjekk('URL skrevet som tekst får også Frontend-URL', (e.epost || '').includes('>Om oss</a> ' + FRONT + '/om-oss-1461/'), (e.epost || '').slice(-600));
sjekk('ingen lenke til WordPress-verten utenom betaling', ls.filter(u => u.includes(WPVERT)).every(u => /\/kassen\/order-pay\//.test(u)), ls.filter(u => u.includes(WPVERT)));
sjekk('bilder (src) urørt', !/src=["']https:\/\/nettside1461\.test/.test(e.epost || ''));
e = await get('/amendo-test/v1/v1461-epost', { type: 'customer_invoice', ordre_id: d.ordre_id, plain: true });
sjekk('ren tekst: betalingslenken med WordPress-verten, sidelenken med Frontend-URL', (e.epost || '').includes(`http://${WPVERT}/kassen/order-pay/`) && (e.epost || '').includes(FRONT + '/om-oss-1461/'), (e.epost || '').slice(0, 800));
e = await get('/amendo-test/v1/v1461-epost', { type: 'customer_reset_password' });
ls = lenker(e.epost || '');
sjekk('«nytt passord»: lenken beholder WordPress-verten', ls.some(u => u.startsWith(`http://${WPVERT}/`) && /lost-password|wp-login\.php/.test(u) && /key=nokkel1461/.test(u)), ls);
sjekk('«nytt passord»: andre lenker får Frontend-URL', ls.includes(FRONT + '/om-oss-1461/'), ls);
e = await get('/amendo-test/v1/v1461-epost', { type: 'new_order', ordre_id: d.ordre_id });
ls = lenker(e.epost || '');
sjekk('«Ny ordre» til butikken: lenken til ordren i wp-admin står', ls.some(u => u.startsWith(`http://${WPVERT}/wp-admin/`)), ls);

console.log('\nUten https-adresse');
await sett({ frontend: 'http://nettside1461.test' });
r = await be('/');
sjekk('Frontend-URL med http: ingen omdirigering', r.status === 200, [r.status, r.location]);
l = await get('/amendo-test/v1/v1461-lenker', d);
sjekk('… og produktlenkene som før', l.permalink.startsWith(`http://${WPVERT}/`), l.permalink);
await sett({ frontend: null });
r = await be('/');
sjekk('uten Frontend-URL: ingen omdirigering', r.status === 200, [r.status, r.location]);
const side0 = await (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
sjekk('Moduler: «Gjør ingenting nå» når modulen er på uten https-adresse', side0.includes('id="hodelos-uten-url"'));
await sett({ frontend: FRONT });

console.log('\nAdmin');
const side = await (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
sjekk('bryteren i Moduler med advarselen', side.includes('name="moduler[paa][hodelos]"') && side.includes('data-advarsel="Alle besøkende på denne adressen sendes til Frontend-URL. Slå bare på etter at domenet peker til nettsiden."'));
sjekk('advarselen står under bryteren', side.includes('⚠ Alle besøkende på denne adressen sendes til Frontend-URL. Slå bare på etter at domenet peker til nettsiden.'));
sjekk('med https-adresse: ingen «Gjør ingenting nå»', !side.includes('id="hodelos-uten-url"'));
const dom = new JSDOM(`<!doctype html><body>${side}</body>`, { runScripts: 'outside-only' });
const w = dom.window;
const jsfeil = [];
w.addEventListener('error', ev => jsfeil.push(String(ev.message)));
w.eval(readFileSync(JQUERY, 'utf8')); w.eval('window.jQuery = jQuery.noConflict(true);');
w.eval(readFileSync(ADMIN_JS, 'utf8'));
await new Promise(res => w.jQuery(res));
const boks = w.document.querySelector('#modul_hodelos');
let spurt = null;
w.confirm = t => { spurt = t; return false; };
boks.checked = false;
boks.checked = true; boks.dispatchEvent(new w.Event('change', { bubbles: true }));
sjekk('slås på: spør med advarselen; Avbryt = av igjen', spurt === 'Alle besøkende på denne adressen sendes til Frontend-URL. Slå bare på etter at domenet peker til nettsiden.' && boks.checked === false, [spurt, boks.checked]);
w.confirm = () => true;
boks.checked = true; boks.dispatchEvent(new w.Event('change', { bubbles: true }));
sjekk('OK = på', boks.checked === true);
spurt = null; w.confirm = t => { spurt = t; return true; };
boks.checked = false; boks.dispatchEvent(new w.Event('change', { bubbles: true }));
sjekk('slås av: spør ikke', spurt === null && boks.checked === false);
const annen = w.document.querySelector('#modul_hovedside');
spurt = null; annen.checked = !annen.checked; annen.dispatchEvent(new w.Event('change', { bubbles: true }));
sjekk('andre moduler: spør ikke', spurt === null);
sjekk('ingen JS-feil', jsfeil.length === 0, jsfeil);

console.log('\nAv igjen');
await sett({ moduler: [] });
r = await be('/produkt/test-1461/');
sjekk('modulen av: produktsiden som før', r.status === 200 && r.robots === null, [r.status, r.robots]);
l = await get('/amendo-test/v1/v1461-lenker', d);
sjekk('modulen av: produktlenkene som før', l.permalink.startsWith(`http://${WPVERT}/produkt/`), l.permalink);
const s = await (await fetch(B + '/amendo-settings/v1/settings')).json();
sjekk('/settings: moduler uten hodelos, moduler_kjente med', !s.moduler.includes('hodelos') && s.moduler_kjente.includes('hodelos'));

console.log('\nKildekoden');
const kilde = readFileSync(resolve(REPO, 'includes/moduler/hodelos.php'), 'utf8');
sjekk('ingen if (amendo_modul_aktiv(...)) i modulen', !/amendo_modul_aktiv\s*\(/.test(kilde));
sjekk('ingen logging', !/error_log|wc_get_logger|amendo_logg/.test(kilde));
sjekk('ingen butikknavn', !/lille ?lone|emmk|garçon|garcon|aanerud|playlot/i.test(kilde));
sjekk('home_url/siteurl endres ikke', !/update_option\(\s*['"](home|siteurl)['"]/.test(kilde) && !/add_filter\(\s*['"](home_url|site_url|option_home|option_siteurl)['"]/.test(kilde));

ferdig();
