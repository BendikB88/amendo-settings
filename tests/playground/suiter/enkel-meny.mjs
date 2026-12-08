// 1.4.53: modulen «Amendo som hovedside» i WordPress selv — butikkrollene til
// Amendo etter innlogging, og den enkle venstremenyen og toppfeltet. Mot den
// EKTE wp-login.php og de ekte wp-admin-sidene (innlogging med kapsler), ikke
// testruter. Se includes/moduler/hovedside-meny.php.
//
// Brukerne og innstillingene fra mu/v1453-test.php, modulene med /v1414-klargjor.
import { JSDOM } from 'jsdom';
import { URL_, get, sjekk, ferdig } from '../lib/felles.mjs';

const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const innst = v => get('/amendo-test/v1/v1453-innst', { innst: v });
const opt = o => get('/amendo-test/v1/opt', o);
const bruker = b => get('/amendo-test/v1/v1453-bruker', b);
const PASS = 'Pass-1453-meny';

/** Innlogging gjennom wp-login.php. `redirect_to` utelatt = ikke sendt. */
async function logginn(login, redirect_to) {
  const felt = { log: login, pwd: PASS, 'wp-submit': 'Log In', testcookie: '1' };
  if (redirect_to !== undefined) felt.redirect_to = redirect_to;
  const r = await fetch(URL_ + '/wp-login.php', {
    method: 'POST', redirect: 'manual',
    headers: { 'content-type': 'application/x-www-form-urlencoded', cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
    body: new URLSearchParams(felt),
  });
  const kaker = r.headers.getSetCookie().map(c => c.split(';')[0]).filter(c => !/=(deleted)?$/.test(c)).join('; ');
  return { status: r.status, til: r.headers.get('location') || '', kaker };
}
// Det første besøket i wp-admin kan bli sendt videre én gang (WooCommerce sin
// veiviser etter aktivering, uten noe med modulen å gjøre): spør igjen da.
async function hent(sti, kaker) {
  let r, forste = null;
  for (let i = 0; i < 3; i++) {
    r = await fetch(URL_ + sti, { headers: { cookie: kaker }, redirect: 'manual' });
    if (!forste) forste = { status: r.status, til: r.headers.get('location') || '' };
    if (r.status < 300 || r.status >= 400) break;
    await r.text();
  }
  return { status: r.status, til: r.headers.get('location') || '', forste, html: await r.text() };
}
/** Venstremenyen: [{ id, href, tekst, aktiv }] og toppfeltets ID-er. */
function meny(html) {
  const d = new JSDOM(html).window.document;
  const punkter = [...d.querySelectorAll('#adminmenu > li:not(#collapse-menu)')].map(li => {
    const a = li.querySelector('a');
    return { id: li.id, sep: li.classList.contains('wp-menu-separator'), href: a ? a.getAttribute('href') : '', tekst: (li.querySelector('.wp-menu-name')?.textContent || '').trim(), aktiv: li.classList.contains('current') || li.classList.contains('wp-has-current-submenu') };
  });
  const topp = [...d.querySelectorAll('#wpadminbar li[id^="wp-admin-bar-"]')].map(li => li.id.replace('wp-admin-bar-', ''));
  return { punkter, topp, hrefs: punkter.filter(p => !p.sep).map(p => p.href) };
}
const slutt = (til, sti) => til.endsWith(sti);

await get('/amendo-test/v1/setup');
const id = {};
for (const [login, rolle] of [['butikk1', 'shop_manager'], ['red1', 'editor'], ['tek1', 'shop_manager'], ['adm1', 'administrator']]) {
  id[login] = (await bruker({ login, pass: PASS, rolle })).id;
}
sjekk('fire brukere: butikkansvarlig, redaktør, tekniker og administrator', Object.values(id).every(Boolean), id);

// ── Modulen av ──────────────────────────────────────────────────────────────
console.log('\nModulen av');
await klargjor({ moduler: [] });
await innst(null);
let li = await logginn('butikk1');
sjekk('butikkansvarlig logger inn til kontrollpanelet som før', li.status === 302 && slutt(li.til, '/wp-admin/') && li.kaker.includes('wordpress_logged_in'), [li.status, li.til]);
let h0 = await hent('/wp-admin/admin.php?page=amendo-settings', li.kaker);
// Hvorfor første besøk ga en side uten meny i kjøring 48137668802: skriv alltid ut svaret.
console.log('  Første wp-admin-side: status ' + h0.forste.status + (h0.forste.til ? ', sendt til ' + h0.forste.til : '') + '; etter nytt forsøk: ' + h0.status);
sjekk('første wp-admin-side: svaret er skrevet ut (over)', true);
let m = meny(h0.html);
sjekk('hele menyen som før (WooCommerce og Kontrollpanel med)', m.punkter.some(p => p.id === 'toplevel_page_woocommerce') && m.punkter.some(p => p.id === 'menu-dashboard'), [h0.status, h0.til, m.punkter.map(p => p.id)]);

// ── Modulen på, enkel meny av ───────────────────────────────────────────────
console.log('\nModulen på: innloggingen');
await klargjor({ moduler: ['hovedside'] });
li = await logginn('butikk1');
sjekk('butikkansvarlig → Amendo', li.status === 302 && slutt(li.til, '/wp-admin/admin.php?page=amendo-settings'), li.til);
li = await logginn('butikk1', URL_ + '/wp-admin/');
sjekk('… også når skjemaet sender redirect_to = kontrollpanelet (som nettleseren gjør)', slutt(li.til, '/wp-admin/admin.php?page=amendo-settings'), li.til);
li = await logginn('butikk1', URL_ + '/wp-admin/edit.php?post_type=product');
sjekk('bedt om en annen side (redirect_to): den', slutt(li.til, '/wp-admin/edit.php?post_type=product'), li.til);
li = await logginn('adm1');
sjekk('administrator: kontrollpanelet som før', slutt(li.til, '/wp-admin/'), li.til);
li = await logginn('red1');
sjekk('redaktør (ikke en butikkrolle): som før', slutt(li.til, '/wp-admin/'), li.til);
await innst({ enkel_meny: false, roller: ['shop_manager'], teknikere: [id.tek1] });
li = await logginn('tek1');
sjekk('tekniker: som før', slutt(li.til, '/wp-admin/'), li.til);
await innst({ enkel_meny: false, roller: ['shop_manager', 'editor'], teknikere: [] });
li = await logginn('red1');
sjekk('redaktør valgt som butikkrolle → Amendo', slutt(li.til, '/wp-admin/admin.php?page=amendo-settings'), li.til);
li = await logginn('butikk1');
m = meny((await hent('/wp-admin/admin.php?page=amendo-settings', li.kaker)).html);
sjekk('enkel meny av: hele menyen', m.punkter.some(p => p.id === 'toplevel_page_woocommerce') && m.topp.includes('wp-logo'), m.punkter.map(p => p.id));

// ── Enkel meny på ───────────────────────────────────────────────────────────
console.log('\nEnkel meny');
await innst({ enkel_meny: true, roller: ['shop_manager'], teknikere: [id.tek1] });
li = await logginn('butikk1');
let side = await hent('/wp-admin/admin.php?page=amendo-settings', li.kaker);
m = meny(side.html);
const navn = m.punkter.filter(p => !p.sep).map(p => p.tekst.replace(/\s*\d+$/, ''));
const ordreHref = m.hrefs[2] || '';
sjekk('rekkefølgen: Amendo, Produkter, Ordre, Kunder, så Sider, Media og Profil', navn[0] === 'Amendo' && /Produ[ck]t/i.test(navn[1]) && navn[2] === 'Ordre' && navn[3] === 'Kunder' && navn.length === 7 && navn[6] === 'Profil', navn);
sjekk('lenkene: Amendo, produktene, ordrelista, kundene, sidene, media, profilen', /page=amendo-settings$/.test(m.hrefs[0]) && /edit\.php\?post_type=product$/.test(m.hrefs[1]) && /(admin\.php\?page=wc-orders|edit\.php\?post_type=shop_order)$/.test(ordreHref) && /users\.php\?role=customer$/.test(m.hrefs[3]) && /edit\.php\?post_type=page$/.test(m.hrefs[4]) && /upload\.php$/.test(m.hrefs[5]) && /profile\.php$/.test(m.hrefs[6]), m.hrefs);
sjekk('én skillelinje, etter Kunder', m.punkter.filter(p => p.sep).length === 1 && m.punkter[4]?.sep, m.punkter.map(p => p.sep ? '—' : p.tekst));
sjekk('skjult: Kontrollpanel, WooCommerce, Innlegg, Verktøy, Brukere og resten', !m.punkter.some(p => ['menu-dashboard', 'toplevel_page_woocommerce', 'menu-posts', 'menu-tools', 'menu-users', 'menu-comments', 'menu-appearance', 'menu-plugins', 'menu-settings'].includes(p.id)), m.punkter.map(p => p.id));
sjekk('Amendo markert på Amendo-siden', m.punkter[0]?.aktiv, m.punkter[0]);
sjekk('toppfeltet: bare nettstedet, Amendo og kontoen', m.topp.includes('amendo') && m.topp.includes('my-account') && m.topp.includes('site-name') && !m.topp.includes('wp-logo') && !m.topp.includes('new-content') && !m.topp.includes('comments') && !m.topp.includes('updates'), m.topp);
sjekk('Amendo-siden laster sidemenyens JS og CSS (modulen på)', /assets\/hovedside\.js/.test(side.html) && /assets\/hovedside\.css/.test(side.html) && side.html.includes('amendo-sidemeny'));

let s = await hent('/wp-admin/' + ordreHref.replace(/^.*\/wp-admin\//, ''), li.kaker);
m = meny(s.html);
sjekk('ordrelista virker (tilgangen er urørt), og Ordre er markert', s.status === 200 && !/not allowed|ikke tilgang/i.test(s.html.slice(0, 20000)) && m.punkter[2]?.aktiv, [s.status, m.punkter[2]]);
s = await hent('/wp-admin/users.php?role=customer', li.kaker);
sjekk('kundelista virker, og Kunder er markert', s.status === 200 && meny(s.html).punkter[3]?.aktiv, s.status);
s = await hent('/wp-admin/index.php', li.kaker);
sjekk('kontrollpanelet virker fortsatt med adressen (skjult, ikke sperret)', s.status === 200 && s.html.includes('id="adminmenu"'), s.status);
s = await hent('/wp-admin/edit.php?post_type=shop_coupon', li.kaker);
sjekk('… også kupongene fra WooCommerce-menyen', s.status === 200, s.status);

li = await logginn('adm1');
m = meny((await hent('/wp-admin/admin.php?page=amendo-settings', li.kaker)).html);
sjekk('administrator: hele menyen og toppfeltet', m.punkter.some(p => p.id === 'toplevel_page_woocommerce') && m.punkter.some(p => p.id === 'menu-plugins') && m.topp.includes('wp-logo'), m.punkter.length);
li = await logginn('tek1');
m = meny((await hent('/wp-admin/admin.php?page=amendo-settings', li.kaker)).html);
sjekk('tekniker (butikkansvarlig, krysset av): hele menyen', m.punkter.some(p => p.id === 'toplevel_page_woocommerce') && m.topp.includes('wp-logo'), m.punkter.map(p => p.id));
li = await logginn('red1');
m = meny((await hent('/wp-admin/edit.php', li.kaker)).html);
sjekk('redaktør (ikke en butikkrolle): menyen som før', m.punkter.some(p => p.id === 'menu-posts'), m.punkter.map(p => p.id));

await innst({ enkel_meny: true, roller: ['shop_manager', 'editor'], teknikere: [] });
li = await logginn('red1');
m = meny((await hent('/wp-admin/edit.php?post_type=page', li.kaker)).html);
const redNavn = m.punkter.filter(p => !p.sep).map(p => p.tekst.replace(/\s*\d+$/, ''));
sjekk('redaktør som butikkrolle: bare punktene den har rettighet til (ingen produkter eller ordre)', !m.punkter.some(p => p.id === 'menu-posts') && redNavn.some(n => /^(Sider|Pages)$/.test(n)) && redNavn.includes('Media') && !redNavn.includes('Ordre') && !redNavn.some(n => /Produ[ck]t/i.test(n)), redNavn);

await opt({ amendo_test_enkel_ekstra: 'edit.php?post_type=shop_coupon,tools.php' });
li = await logginn('butikk1');
m = meny((await hent('/wp-admin/admin.php?page=amendo-settings', li.kaker)).html);
sjekk('filteret amendo_enkel_meny_tillatt: Verktøy sist (kuponger har ikke et eget toppunkt)', /tools\.php$/.test(m.hrefs.at(-1)), m.hrefs);
await opt({ amendo_test_enkel_ekstra: null });

s = await hent('/', li.kaker);
const forsideTopp = meny(s.html).topp;
sjekk('toppfeltet på nettstedet også (ingen WordPress-logo eller «Ny»)', forsideTopp.length === 0 || (!forsideTopp.includes('wp-logo') && !forsideTopp.includes('new-content')), forsideTopp);

// ── Modulen av igjen ────────────────────────────────────────────────────────
console.log('\nModulen av igjen');
await klargjor({ moduler: [] });
li = await logginn('butikk1');
m = meny((await hent('/wp-admin/admin.php?page=amendo-settings', li.kaker)).html);
sjekk('hele menyen tilbake og innlogging som før, innstillingene står', slutt(li.til, '/wp-admin/') && m.punkter.some(p => p.id === 'toplevel_page_woocommerce') && JSON.parse((await innst({ enkel_meny: true, roller: ['shop_manager', 'editor'], teknikere: [] })).lagret).enkel_meny === true);

await innst(null);
ferdig();
