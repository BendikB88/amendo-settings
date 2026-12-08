// 1.4.48: innhold Garçon styrer fra Amendo-admin — «Om oss» (/side/om-oss,
// Amendo først felt for felt, bilder som URL, «Hent tekst fra WP-siden Om oss»), bestselgere og
// katalog i /settings, og sesongseksjoner med utvalgte produkter. Tomt = som
// før. Rutene i mu/v1448-test.php; ACF-stubben i mu/forside-test.php.
// Se includes/om-oss.php, includes/katalog.php og includes/sesong.php.
import { B, get, sjekk, ferdig } from '../lib/felles.mjs';

const opt = o => get('/amendo-test/v1/opt', o);
const sett = o => get('/amendo-test/v1/v1423-sett', o);
const lagre = post => get('/amendo-test/v1/v1448-lagre', { post });
const side = async () => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
const settings = async () => (await fetch(B + '/amendo-settings/v1/settings&x=' + Date.now())).json();
const omOss = async () => (await fetch(B + '/amendo-settings/v1/side/om-oss&x=' + Date.now())).json();
const wpSide = body => get('/amendo-test/v1/v1448-side', body);
const hent = (rolle = 'admin') => get('/amendo-test/v1/v1448-om-oss-hent&rolle=' + rolle, {});
const panel = (html, id) => { const i = html.indexOf('id="tab-' + id + '"'); return i < 0 ? '' : html.slice(i, html.indexOf('<div class="amendo-panel"', i + 10) > 0 ? html.indexOf('<div class="amendo-panel"', i + 10) : undefined); };
const J = x => JSON.stringify(x);

await get('/amendo-test/v1/setup');
await sett({ amendo_test_stille: '1', amendo_om_oss: null, amendo_bestselgere: null, amendo_katalog: null, amendo_sesongseksjoner: null, amendo_test_acf_stub: null, amendo_frontend_url: 'https://front.example.no', timezone_string: 'Europe/Oslo' });
await wpSide({ slett: true });
await get('/amendo-test/v1/v1448-forslag-slett');
const P = await get('/amendo-test/v1/v1448-produkter', {});

// ── Om oss: tomt = som før ──────────────────────────────────────────────────
console.log('Om oss: tomt');
let r = await omOss();
sjekk('uten side og uten innhold: {"fields":[]} som før', J(r) === '{"fields":[]}', r);
const sideId = (await wpSide({ tittel: 'Om Bakeriet', innhold: '<p>Vi baker <strong>hver dag</strong>.</p><p><img src="https://cdn.example.com/bakeri.jpg" alt=""></p>', utdrag: 'Et lite bakeri' })).id;
r = await omOss();
sjekk('med WP-siden og uten ACF: { id, slug, tittel, fields: [] } som før', r.id === sideId && r.slug === 'om-oss' && r.tittel === 'Om Bakeriet' && J(r.fields) === '[]', r);

// ── Admin ───────────────────────────────────────────────────────────────────
let html = await side();
let p = panel(html, 'om-oss');
sjekk('fanen Om oss: markør, flagg, knappen og repeaterne (verdikort, team) med roten om_oss', html.includes('data-tab="om-oss"') && p.includes('data-amendo-del="om_oss"') && p.includes('name="om_oss[finnes]"') && p.includes('name="amendo_endret[om_oss]" value=""') && p.includes('<button type="button" data-skjema="amendo-om-oss-hent"') && p.includes('data-repeter="verdier_kort" data-repeter-rot="om_oss"') && p.includes('data-repeter="team_medlemmer" data-repeter-rot="om_oss"') && html.includes('<form id="amendo-om-oss-hent"'), p.slice(0, 1200));
sjekk('mediefeltene for hero, historie og team; verdikortene har ikon, ikke bilde', ['om_oss[hero_bilde]', 'om_oss[historie_bilde]', 'om_oss[team_medlemmer][__i__][bilde]', 'om_oss[verdier_kort][__i__][ikon]'].every(n => p.includes('name="' + n + '"')) && !p.includes('om_oss[verdier_kort][__i__][bilde]'));

// ── Lagring og /side/om-oss ─────────────────────────────────────────────────
console.log('\nOm oss: lagring');
const OM = {
  finnes: '1',
  hero_tittel: 'Om <b>oss</b>', hero_undertekst: 'Håndverk siden 1997', hero_bilde: 'https://cdn.example.com/hero.jpg',
  historie_etikett: 'Historien', historie_tittel: 'Slik startet det', historie_tekst: '<p>Første <strong>avsnitt</strong></p><script>alert(1)</script><p>Andre</p>',
  historie_bilde: 'javascript:alert(1)', historie_stat_tall: '1997', historie_stat_tekst: 'Året vi startet',
  verdier_etikett: 'Verdier', verdier_tittel: 'Dette står vi for',
  verdier_kort: [{ ikon: '🌾', tittel: 'Råvarer', tekst: 'Norsk mel', bilde: 'https://cdn.example.com/mel.jpg' }, { ikon: '', tittel: '', tekst: '', bilde: '' }, { tittel: 'Tid', tekst: 'Lang heving', bilde: 'ftp://x' }],
  team_etikett: '', team_tittel: 'Folkene',
  team_medlemmer: [{ navn: 'Kari', rolle: 'Baker', bilde: 'https://cdn.example.com/kari.jpg' }, { navn: '', rolle: 'Ingen navn' }],
  cta_tittel: 'Stikk innom', cta_tekst: 'Vi har åpent', cta_knapp_tekst: 'Finn oss', cta_knapp_lenke: 'javascript:alert(1)',
};
let l = await lagre({ amendo_endret: { om_oss: '1' }, om_oss: OM });
let o = l.om_oss || {};
sjekk('lagret: tekst uten HTML, historie_tekst uten <script>, bare http(s)-bilder og trygge lenker', o.hero_tittel === 'Om oss' && /* WordPress 7.2 fjerner også innholdet i <script>, 7.1 bare taggen */ ['<p>Første <strong>avsnitt</strong></p>alert(1)<p>Andre</p>', '<p>Første <strong>avsnitt</strong></p><p>Andre</p>'].includes(o.historie_tekst) && o.historie_bilde === '' && o.cta_knapp_lenke === '' && o.hero_bilde === 'https://cdn.example.com/hero.jpg', o);
sjekk('lagret: tomme kort og team uten navn er borte; kortene er { ikon, tittel, tekst }', o.verdier_kort?.length === 2 && o.verdier_kort[1].tittel === 'Tid' && J(Object.keys(o.verdier_kort[1])) === J(['ikon', 'tittel', 'tekst']) && o.team_medlemmer?.length === 1 && o.team_medlemmer[0].navn === 'Kari', [o.verdier_kort, o.team_medlemmer]);
r = await omOss();
let f = r.fields || {};
sjekk('/side/om-oss: feltene med fronts nøkler', f.hero_tittel === 'Om oss' && f.hero_undertekst === 'Håndverk siden 1997' && f.historie_stat_tall === '1997' && f.cta_tittel === 'Stikk innom' && f.cta_knapp_tekst === 'Finn oss' && r.id === sideId, f);
sjekk('/side/om-oss: verdier_kort[] { ikon, tittel, tekst } og team_medlemmer[] { navn, rolle, bilde }', J(f.verdier_kort?.[0]) === J({ ikon: '🌾', tittel: 'Råvarer', tekst: 'Norsk mel' }) && J(f.team_medlemmer) === J([{ navn: 'Kari', rolle: 'Baker', bilde: 'https://cdn.example.com/kari.jpg' }]), [f.verdier_kort, f.team_medlemmer]);
sjekk('/side/om-oss: tomme felt er ikke med (fronten bruker sin standard)', !('team_etikett' in f) && !('historie_bilde' in f) && !('cta_knapp_lenke' in f), Object.keys(f));
await wpSide({ slett: true });
r = await omOss();
sjekk('uten WP-siden: { fields } med Amendo-feltene', !('id' in r) && r.fields?.hero_tittel === 'Om oss', r);
await wpSide({ tittel: 'Om Bakeriet', innhold: '<p>Vi baker <strong>hver dag</strong>.</p><p><img src="https://cdn.example.com/bakeri.jpg" alt=""></p>', utdrag: 'Et lite bakeri' });

// ── Amendo først, ACF som før der Amendo er tomt ───────────────────────────
console.log('\nAmendo først, felt for felt');
// Som pluginens egen ACF-gruppe på garcon.no: hero_tittel med standardverdien.
await opt({ amendo_test_acf_stub: J({ hero_tittel: 'Vår historie', team_etikett: 'Fra ACF', verdier_kort: [{ ikon: '⭐', tittel: 'ACF-kort', tekst: 'x' }], historie_bilde: { url: 'https://cdn.example.com/acf.jpg', id: 5 }, team_medlemmer: [], annet_felt: 'urørt' }) });
r = await omOss();
f = r.fields || {};
sjekk('Amendo-felt med innhold vinner over ACF (hero_tittel, verdier_kort)', f.hero_tittel === 'Om oss' && f.verdier_kort?.length === 2 && f.verdier_kort[0].tittel === 'Råvarer', [f.hero_tittel, f.verdier_kort]);
sjekk('tomt Amendo-felt: ACF som før (team_etikett)', f.team_etikett === 'Fra ACF', f.team_etikett);
sjekk('ACF-bilde som objekt blir en ferdig URL (historie_bilde)', f.historie_bilde === 'https://cdn.example.com/acf.jpg', f.historie_bilde);
sjekk('ACF-felter Amendo ikke eier, står; team fra Amendo', f.annet_felt === 'urørt' && f.team_medlemmer?.[0]?.bilde === 'https://cdn.example.com/kari.jpg', f);
sjekk('alle bildene i svaret er tekst (URL), aldri ID eller objekt', ['hero_bilde', 'historie_bilde'].every(k => !(k in f) || typeof f[k] === 'string') && (f.team_medlemmer || []).every(m => typeof m.bilde === 'string'), f);
await opt({ amendo_test_acf_stub: null });

// ── «Hent tekst fra WP-siden Om oss» ────────────────────────────────────────
console.log('\nHent tekst fra WP-siden');
const lagretFør = o;
r = await hent('customer');
sjekk('kunde-rolle: stoppet, ingen forslag', r.stoppet === true && !r.forslag, r);
r = await hent();
const fs = r.forslag?.felter || {};
sjekk('hentet: omdirigering med om_oss=hentet og sidens ID', /om_oss=hentet/.test(r.til || '') && r.forslag?.id > 0, r.til);
sjekk('tittel → hero_tittel, utdrag → hero_undertekst, innholdet → historie_tekst, første bilde → historie_bilde', fs.hero_tittel === 'Om Bakeriet' && fs.hero_undertekst === 'Et lite bakeri' && /Vi baker <strong>hver dag<\/strong>/.test(fs.historie_tekst || '') && fs.historie_bilde === 'https://cdn.example.com/bakeri.jpg', fs);
sjekk('feltene siden ikke har, står som lagret (verdikort, team, CTA)', fs.verdier_kort?.length === 2 && fs.team_medlemmer?.[0]?.navn === 'Kari' && fs.cta_tittel === 'Stikk innom' && J(r.forslag?.fylt?.sort()) === J(['hero_tittel', 'hero_undertekst', 'historie_bilde', 'historie_tekst']), [fs.verdier_kort?.length, r.forslag?.fylt]);
sjekk('ingenting lagret ennå', J(JSON.parse(r.lagret || 'null')) === J(lagretFør), r.lagret);
html = await side();
p = panel(html, 'om-oss');
sjekk('skjemaet viser forslaget, beskjeden og flagget satt (Lagre lagrer det)', p.includes('id="om-oss-hentet"') && p.includes('value="Om Bakeriet"') && p.includes('name="amendo_endret[om_oss]" value="1"'), p.slice(0, 1500));
l = await lagre({ amendo_endret: { om_oss: '1' }, om_oss: { ...OM, hero_tittel: fs.hero_tittel } });
html = await side();
sjekk('etter lagring: forslaget er borte', !panel(html, 'om-oss').includes('id="om-oss-hentet"') && l.om_oss?.hero_tittel === 'Om Bakeriet');
await wpSide({ slett: true });
r = await hent();
sjekk('uten WP-siden: om_oss=ingen_side, ingen forslag', /om_oss=ingen_side/.test(r.til || '') && !r.forslag, r);

// ── Lagringsreglene ─────────────────────────────────────────────────────────
l = await lagre({ butikk_navn: 'Annen fane' });
sjekk('lagring uten om_oss[finnes]: urørt', l.om_oss?.hero_tittel === 'Om Bakeriet');
l = await lagre({ amendo_endret: { om_oss: '' }, om_oss: { finnes: '1' } });
sjekk('flagget tomt: urørt', l.om_oss?.hero_tittel === 'Om Bakeriet');
l = await lagre({ amendo_endret: { om_oss: '1' }, om_oss: { finnes: '1' } });
r = await omOss();
sjekk('alt tømt: {"fields":[]} igjen', J(r) === '{"fields":[]}', r);

// ── Bestselgere og katalog ──────────────────────────────────────────────────
console.log('\nBestselgere og katalog');
let s = await settings();
sjekk('aldri lagret: bestselgere med tomme verdier, i formatet', J(s.bestselgere) === J({ aktiv: false, tittel: '', kilde: null, produkt_ider: [], antall: null, vis_forside: false, vis_meny: false }), s.bestselgere);
sjekk('aldri lagret: katalog { sortering: null, grupper_etter_kategori: false }', J(s.katalog) === J({ sortering: null, grupper_etter_kategori: false }), s.katalog);
html = await side();
p = panel(html, 'produktvisning');
sjekk('fanen Produktvisning: begge kortene med markør, flagg og produktsøket', html.includes('data-tab="produktvisning"') && p.includes('data-amendo-del="bestselgere"') && p.includes('data-amendo-del="katalog"') && p.includes('name="bestselgere[finnes]"') && p.includes('name="katalog[finnes]"') && /class="wc-product-search amendo-produktvelger" multiple="multiple" name="bestselgere\[produkt_ider\]\[\]"/.test(p), p.slice(0, 800));
l = await lagre({ amendo_endret: { bestselgere: '1' }, bestselgere: { finnes: '1', aktiv: '1', tittel: 'Mest <i>populære</i>', kilde: 'manuell', produkt_ider: [P.c, P.a, P.utkast, P.variant, 'x', P.a, 999999], antall: '50', vis_forside: '1' } });
sjekk('lagret: ID-ene unike i rekkefølge (også ikke-publiserte), antall høyst 24', J(l.bestselgere?.produkt_ider) === J([P.c, P.a, P.utkast, P.variant, 999999]) && l.bestselgere?.antall === 24 && l.bestselgere?.tittel === 'Mest populære', l.bestselgere);
s = await settings();
sjekk('/settings: manuell med bare publiserte produkter (utkast, variant og slettet ute)', J(s.bestselgere) === J({ aktiv: true, tittel: 'Mest populære', kilde: 'manuell', produkt_ider: [P.c, P.a], antall: 24, vis_forside: true, vis_meny: false }), s.bestselgere);
await get('/amendo-test/v1/v1448-avpubliser&id=' + P.a);
s = await settings();
sjekk('avpublisert etter lagring: ute av /settings med en gang', J(s.bestselgere.produkt_ider) === J([P.c]), s.bestselgere.produkt_ider);
html = await side();
sjekk('admin viser det avpubliserte produktet merket', panel(html, 'produktvisning').includes('Produkt A 1448 (ikke publisert)') || /Produkt A 1448[^<]*\(ikke publisert\)/.test(panel(html, 'produktvisning')));
await get('/amendo-test/v1/v1448-avpubliser&id=' + P.a + '&status=publish');
l = await lagre({ amendo_endret: { bestselgere: '1' }, bestselgere: { finnes: '1', aktiv: '1', kilde: 'salg', produkt_ider: [P.a], antall: '6', vis_meny: '1' } });
s = await settings();
sjekk('salg: kilde "salg", produkt_ider [] (fronten bruker popularity), antall', s.bestselgere.kilde === 'salg' && J(s.bestselgere.produkt_ider) === '[]' && s.bestselgere.antall === 6 && s.bestselgere.vis_meny === true && s.bestselgere.vis_forside === false, s.bestselgere);
l = await lagre({ amendo_endret: { bestselgere: '1' }, bestselgere: { finnes: '1', kilde: 'tull', antall: '0' } });
s = await settings();
sjekk('ukjent kilde = salg, antall 0 = 8, avkrysninger av = false', s.bestselgere.kilde === 'salg' && s.bestselgere.antall === 8 && s.bestselgere.aktiv === false, s.bestselgere);
for (const v of ['nyeste', 'popularitet', 'navn', 'pris', 'meny']) {
  await lagre({ amendo_endret: { katalog: '1' }, katalog: { finnes: '1', sortering: v, grupper_etter_kategori: '1' } });
  s = await settings();
  sjekk('katalog: sortering ' + v + ', grupper_etter_kategori true', J(s.katalog) === J({ sortering: v, grupper_etter_kategori: true }), s.katalog);
}
await lagre({ amendo_endret: { katalog: '1' }, katalog: { finnes: '1', sortering: 'tull' } });
s = await settings();
sjekk('katalog: ukjent sortering = null (som i dag), uten avkrysning = false', J(s.katalog) === J({ sortering: null, grupper_etter_kategori: false }), s.katalog);
await lagre({ amendo_endret: { katalog: '1' }, katalog: { finnes: '1', sortering: 'pris' } });
l = await lagre({ butikk_navn: 'Annen fane' });
sjekk('lagring uten markørene: bestselgere og katalog urørt', l.katalog?.sortering === 'pris' && l.bestselgere?.kilde === 'salg');

// ── Sesong med utvalgte produkter ───────────────────────────────────────────
console.log('\nSesong: utvalgte produkter');
const T = await get('/amendo-test/v1/v1434-termer');
l = await lagre({ amendo_endret: { sesong: '1' }, sesong: { finnes: '1', seksjoner: [
  { overskrift: 'Utvalgt', kilde: 'produkter', produkt_ider: [P.b, P.utkast, P.c, P.b], kategori: T.jul, sortering: '1' },
  { overskrift: 'Bare utkast', kilde: 'produkter', produkt_ider: [P.utkast], sortering: '2' },
  { overskrift: 'Kategori', kilde: 'kategori', kategori: T.jul, produkt_ider: [P.a], sortering: '3' },
] } });
sjekk('lagret: produkt_ider bare for kilden produkter, unike; kategori nullstilt', J(l.sesong?.[0]?.produkt_ider) === J([P.b, P.utkast, P.c]) && l.sesong?.[0]?.kategori === 0 && J(l.sesong?.[2]?.produkt_ider) === '[]', l.sesong);
s = await settings();
const ss = s.sesongseksjoner || [];
sjekk('/settings: kilde produkter med de publiserte i rekkefølge, kategori og etikett null', J(ss.find(x => x.overskrift === 'Utvalgt')) === J({ id: 'sesong-1', overskrift: 'Utvalgt', tekst: '', kilde: 'produkter', kategori: null, etikett: null, antall: 8, sortering: 1, vis_fra: '', vis_til: '', produkt_ider: [P.b, P.c] }), ss.find(x => x.overskrift === 'Utvalgt'));
sjekk('/settings: seksjon der ingen produkter er publisert, er ute', !ss.some(x => x.overskrift === 'Bare utkast'), ss.map(x => x.overskrift));
sjekk('/settings: kategori-seksjonen har produkt_ider []', J(ss.find(x => x.overskrift === 'Kategori')?.produkt_ider) === '[]');
html = await side();
p = panel(html, 'sesong');
sjekk('admin: kilden «Utvalgte produkter», produktvelgeren og «innen 5 minutter»', /value="produkter"\s+selected/.test(p) && p.includes('name="sesong[seksjoner][0][produkt_ider][]"') && p.includes('Endringer vises på nettsiden innen 5 minutter') && !p.includes('i løpet av et minutt'), p.slice(0, 1500));

await sett({ amendo_om_oss: null, amendo_bestselgere: null, amendo_katalog: null, amendo_sesongseksjoner: null, amendo_test_acf_stub: null, amendo_test_stille: null });
ferdig();
