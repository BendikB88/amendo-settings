// 1.4.53: modulen «Amendo som hovedside» — sidemenyen med grupper, søket,
// Versjon og logg, og innstillingene i Moduler. Og kjernen (også med modulen
// av): fane-lenkene ?tab= og hel #hash, og lagring tilbake til samme fane.
// Se includes/moduler/hovedside.php, assets/hovedside.js og admin.js.
//
// Siden fra mu/v1414-test.php (/v1414-side), lagringen og loggen fra
// mu/v1453-test.php, modulene med /v1414-klargjor.
// ⚠ Moduler lastes når pluginen lastes: tilstanden settes i ett kall og
// sjekkes i det neste.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { JSDOM, VirtualConsole } from 'jsdom';
import { B, REPO, ADMIN_JS, JQUERY, get, sjekk, ferdig } from '../lib/felles.mjs';

const HOVEDSIDE_JS = resolve(REPO, 'assets/hovedside.js');
const HOVEDSIDE_CSS = resolve(REPO, 'assets/hovedside.css');
const VERSJON = readFileSync(resolve(REPO, 'amendo-settings.php'), 'utf8').match(/define\(\s*'AMENDO_SETTINGS_VERSION'\s*,\s*'([^']+)'/)[1];
const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const lagre = (post, rolle = 'admin') => get('/amendo-test/v1/v1453-lagre', { post, rolle });
const innst = v => get('/amendo-test/v1/v1453-innst', { innst: v });
const logg = linjer => get('/amendo-test/v1/v1453-logg', { linjer });
const bruker = b => get('/amendo-test/v1/v1453-bruker', b);
const side = async (rolle = 'admin') => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=' + rolle)).text();
const rest = async sti => (await fetch(B + '/amendo-settings/v1/' + sti)).json();
const vent = () => new Promise(r => setTimeout(r, 10));
const faneliste = html => [...html.matchAll(/class="amendo-tab[^"]*" data-tab="([^"]+)"/g)].map(m => m[1]);

/** Siden i jsdom med jQuery, admin.js og (med modulen) hovedside.js. */
async function dom(html, url, { hovedside = true } = {}) {
  const vc = new VirtualConsole();
  const jsfeil = [];
  vc.on('jsdomError', e => { if (!/navigation|Not implemented/i.test(e.message)) jsfeil.push(e.message); });
  const d = new JSDOM(html, { url, runScripts: 'outside-only', virtualConsole: vc });
  const w = d.window;
  w.eval(readFileSync(JQUERY, 'utf8'));
  w.eval('window.jQuery = jQuery.noConflict(true);');
  w.confirm = () => true;
  w.eval(readFileSync(ADMIN_JS, 'utf8'));
  if (hovedside) w.eval(readFileSync(HOVEDSIDE_JS, 'utf8'));
  await new Promise(r => w.jQuery(r));
  await vent();
  w.addEventListener('submit', e => e.preventDefault());
  return { w, d: w.document, jsfeil, q: s => w.document.querySelector(s), qa: s => [...w.document.querySelectorAll(s)] };
}
const aktiv = x => x.q('.amendo-tab.active')?.getAttribute('data-tab');
const fane = x => x.q('input[name="amendo_fane"]')?.value;

await get('/amendo-test/v1/setup');
// 1.4.54: varianten `hovedside-hpos` kjører hele suiten med HPOS (garcon.no).
const HPOS = process.env.AMENDO_HPOS === '1';
{
  await get('/amendo-test/v1/v1454-hpos', { paa: HPOS });
  const m = await get('/amendo-test/v1/v1454-modus');
  sjekk(`ordrelagringen er ${HPOS ? 'HPOS' : 'innlegg'}`, m.hpos === HPOS, m);
}
const AVDELING = [{ navn: 'Sentrum', telefon: '1', adresse: 'Gata 1', åpningstider: {}, bestillingsvindu_dager: 60 }];

// ── Modulen av: kjernen ─────────────────────────────────────────────────────
console.log('Modulen av (kjernen)');
await klargjor({ moduler: [], avdelinger: AVDELING });
await innst(null);
let html = await side();
const FANER_AV = ['butikk', 'design', 'kontakt', 'sosiale', 'forside', 'meny', 'avdelinger', 'levering', 'sesong', 'om-oss', 'produktvisning', 'moduler'];
sjekk('ingen sidemeny, ingen hovedside-klasse, ingen System-fane', !html.includes('amendo-sidemeny') && html.includes('<div class="amendo-wrap">') && !html.includes('data-tab="system"') && !html.includes('amendo-hovedside-kort'));
sjekk('fanene på rad som før', JSON.stringify(faneliste(html)) === JSON.stringify(FANER_AV), faneliste(html));
sjekk('feltet amendo_fane i hovedskjemaet, tomt', /<input type="hidden" name="amendo_fane" value="">/.test(html));
sjekk('Moduler har bryteren for «Amendo som hovedside»', html.includes('name="moduler[paa][hovedside]"'));

let x = await dom(html, 'http://localhost/wp-admin/admin.php?page=amendo-settings&tab=levering', { hovedside: false });
sjekk('?tab=levering åpner Levering & Henting', aktiv(x) === 'levering' && x.q('#tab-levering').classList.contains('active'), aktiv(x));
sjekk('… og amendo_fane = levering', fane(x) === 'levering', fane(x));
x = await dom(html, 'http://localhost/wp-admin/admin.php?page=amendo-settings#om-oss', { hovedside: false });
sjekk('#om-oss åpner Om oss (før 1.4.53: ingenting, fordi «om-oss» ble delt på bindestreken)', aktiv(x) === 'om-oss', aktiv(x));
x = await dom(html, 'http://localhost/wp-admin/admin.php?page=amendo-settings&tab=meny#avdelinger', { hovedside: false });
sjekk('#hash går foran ?tab=', aktiv(x) === 'avdelinger', aktiv(x));
x = await dom(html, 'http://localhost/wp-admin/admin.php?page=amendo-settings&tab=finnes-ikke', { hovedside: false });
sjekk('ukjent fane: Butikk som før', aktiv(x) === 'butikk' && fane(x) === '', [aktiv(x), fane(x)]);
x = await dom(html, 'http://localhost/wp-admin/admin.php?page=amendo-settings&tab=%22%3E%3Cscript%3E', { hovedside: false });
sjekk('?tab med tegn som ikke er en fanenøkkel: ignoreres', aktiv(x) === 'butikk', aktiv(x));
x.q('.amendo-tab[data-tab="sesong"]').click();
await vent();
sjekk('klikk på en fane: amendo_fane og #fane i adressen', fane(x) === 'sesong' && x.w.location.hash === '#sesong', [fane(x), x.w.location.hash]);
sjekk('ingen JS-feil', x.jsfeil.length === 0, x.jsfeil);

let l = await lagre({ amendo_fane: 'levering', butikk_navn: 'Testbutikk' });
sjekk('lagring tilbake til fanen: &tab=levering', /page=amendo-settings&saved=1(&oppdateres=1)?&tab=levering$/.test(l.til), l.til);
l = await lagre({ amendo_fane: 'b2b-kundesjekk' });
sjekk('… også med underfane (&tab=b2b-kundesjekk)', /&tab=b2b-kundesjekk$/.test(l.til), l.til);
l = await lagre({ butikk_navn: 'Testbutikk' });
sjekk('uten amendo_fane (eldre side, annen klient): som før', /page=amendo-settings&saved=1(&oppdateres=1)?$/.test(l.til), l.til);
l = await lagre({ amendo_fane: '"><script>' });
sjekk('amendo_fane som ikke er en fanenøkkel: ingen &tab', !/tab=/.test(l.til) && !/script/.test(l.til), l.til);
l = await lagre({ amendo_fane: ['levering'] });
sjekk('amendo_fane som liste: ingen &tab', !/tab=/.test(l.til), l.til);

// ── Modulen på ──────────────────────────────────────────────────────────────
// Grunnlinjen for «REST uendret» under: de samme modulene, bare uten hovedside
// (B2B legger til egne felter i /settings).
await klargjor({ moduler: ['b2b'] });
const settingsFør = await rest('settings');
const reglerFør = await rest('leveringsregler');

console.log('\nModulen på (B2B på, Wolt og Bedriftspakker av)');
await klargjor({ moduler: ['b2b', 'hovedside'] });
html = await side();
sjekk('sidemenyen, søket og gruppene som JSON', html.includes('<nav class="amendo-sidemeny"') && html.includes('id="amendo-sok"') && html.includes('id="amendo-hovedside-grupper"'));
sjekk('hovedside-klassen på siden og fanen Versjon og logg', html.includes('class="amendo-wrap amendo-hovedside"') && html.includes('data-tab="system"') && html.includes('id="tab-system"'));
const FANER_PÅ = faneliste(html);
sjekk('alle fanene er der, Oversikt og B2B med (og ikke Wolt eller Bedriftspakker)', ['oversikt', 'b2b', 'system', ...FANER_AV].every(f => FANER_PÅ.includes(f)) && !FANER_PÅ.includes('wolt') && !FANER_PÅ.includes('bedriftspakker'), FANER_PÅ);

// En fane ingen gruppe kjenner (en ny modul), skal ikke forsvinne.
const medUkjent = html.replace('<div class="amendo-tabs">', '<div class="amendo-tabs"><button type="button" class="amendo-tab" data-tab="ukjent">Ukjent</button>');
x = await dom(medUkjent, 'http://localhost/wp-admin/admin.php?page=amendo-settings');
const grupper = x.qa('.amendo-sidemeny .amendo-gruppe').map(g => [g.getAttribute('data-gruppe'), [...g.querySelectorAll('.amendo-tab')].map(b => b.getAttribute('data-tab'))]);
sjekk('gruppene i rekkefølge, med fanene i rekkefølge (Oversikt øverst fra 1.4.54)', JSON.stringify(grupper) === JSON.stringify([
  ['oversikt', ['oversikt']],
  ['butikk', ['butikk', 'kontakt', 'sosiale', 'om-oss']],
  ['utseende', ['design', 'forside', 'meny', 'sesong', 'produktvisning']],
  ['bestilling', ['avdelinger', 'levering']],
  ['bedrift', ['b2b']],
  ['system', ['moduler', 'system']],
  ['annet', ['ukjent']],
]), grupper);
sjekk('gruppenavnene', JSON.stringify(x.qa('.amendo-gruppe-navn').map(n => n.textContent)) === JSON.stringify(['Oversikt', 'Butikk', 'Utseende', 'Bestilling og levering', 'Bedrift', 'System', 'Annet']));
sjekk('Wolt av: ikke i menyen; Nettbutikk (ingen faner ennå) vises ikke', !x.q('.amendo-tab[data-tab="wolt"]') && !x.q('.amendo-gruppe[data-gruppe="nettbutikk"]'));
sjekk('hver fane nøyaktig én gang, ingen igjen i raden (skjult)', x.qa('.amendo-tab').length === FANER_PÅ.length + 1 && x.q('.amendo-tabs').children.length === 0 && x.q('.amendo-tabs').classList.contains('amendo-tabs-tom'));
sjekk('Oversikt aktiv som standard (1.4.54; uten #fane eller ?tab= i adressen)', aktiv(x) === 'oversikt' && x.q('#tab-oversikt').classList.contains('active'), aktiv(x));
x.q('.amendo-sidemeny .amendo-tab[data-tab="levering"]').click();
await vent();
sjekk('klikk i sidemenyen: panelet og amendo_fane', aktiv(x) === 'levering' && x.q('#tab-levering').classList.contains('active') && !x.q('#tab-butikk').classList.contains('active') && fane(x) === 'levering');
const velg = x.q('.amendo-sidemeny-velg');
sjekk('mobil: nedtrekkslisten har gruppene og alle fanene, og følger aktiv fane', velg.querySelectorAll('optgroup').length === 7 && velg.querySelectorAll('option').length === FANER_PÅ.length + 1 && velg.value === 'levering', [velg.querySelectorAll('option').length, velg.value]);
velg.value = 'avdelinger';
velg.dispatchEvent(new x.w.Event('change', { bubbles: true }));
await vent();
sjekk('mobil: valg i lista bytter fane', aktiv(x) === 'avdelinger', aktiv(x));
const css = readFileSync(HOVEDSIDE_CSS, 'utf8');
sjekk('mobil: under 782 px skjules gruppene og lista vises', /@media \(max-width: 782px\)[\s\S]*\.amendo-sidemeny-grupper \{ display: none; \}[\s\S]*\.amendo-sidemeny-velg \{ display: block;/.test(css));

// Søk
const sok = async t => { const f = x.q('#amendo-sok'); f.value = t; f.dispatchEvent(new x.w.Event('input', { bubbles: true })); await vent(); return x.qa('.amendo-sok-treff-rad').map(r => r.textContent); };
let treff = await sok('bestilles');
sjekk('søk «bestilles»: «Kan bestilles inntil» i Avdelinger', treff.some(t => /Kan bestilles inntil/.test(t) && /Avdelinger/.test(t)), treff);
x.q('.amendo-sok-treff-rad').click();
await vent();
sjekk('treffet åpner fanen og markerer feltet', aktiv(x) === 'avdelinger' && !!x.q('.amendo-sok-markert') && x.q('#amendo-sok').value === '' && x.q('.amendo-sok-treff').hidden, [aktiv(x)]);
treff = await sok('kundesjekk');
sjekk('søk «kundesjekk»: underfanen i B2B', treff.some(t => /Kundesjekk/.test(t) && /underfane/.test(t)), treff);
x.qa('.amendo-sok-treff-rad').find(r => /underfane/.test(r.textContent)).click();
await vent();
sjekk('… åpner B2B og underfanen; amendo_fane = b2b-kundesjekk', aktiv(x) === 'b2b' && x.q('#tab-b2b .amendo-underpanel.active')?.getAttribute('data-under-panel') === 'kundesjekk' && fane(x) === 'b2b-kundesjekk', [aktiv(x), fane(x)]);
treff = await sok('slagord');
sjekk('søk på et felt i Butikk (to ord og store bokstaver: «SLAGORD»)', (await sok('SLAGORD')).some(t => /Slagord/.test(t)), treff);
treff = await sok('sosiale');
sjekk('søk på et fanenavn: fanen', treff.some(t => t === 'Sosiale medier' || /^📱 Sosiale medier$/.test(t)), treff);
treff = await sok('zzqx');
sjekk('ingen treff: «Ingen treff»', treff.length === 0 && /Ingen treff/.test(x.q('.amendo-sok-treff').textContent));
await sok('primær');
const enter = new x.w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
x.q('#amendo-sok').dispatchEvent(enter);
await vent();
sjekk('Enter: første treff, og skjemaet sendes ikke', aktiv(x) === 'design' && enter.defaultPrevented, aktiv(x));
await sok('levering');
x.q('#amendo-sok').dispatchEvent(new x.w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
await vent();
sjekk('Escape tømmer søket', x.q('#amendo-sok').value === '' && x.q('.amendo-sok-treff').hidden);
sjekk('søkefeltet og lista har ikke name (sendes ikke med skjemaet)', !x.q('#amendo-sok').name && !x.q('.amendo-sidemeny-velg').name);
sjekk('ingen JS-feil', x.jsfeil.length === 0, x.jsfeil);

// Fane-lenker med modulen
x = await dom(html, 'http://localhost/wp-admin/admin.php?page=amendo-settings&tab=b2b-kundesjekk');
sjekk('?tab=b2b-kundesjekk: B2B og underfanen', aktiv(x) === 'b2b' && x.q('#tab-b2b .amendo-underpanel.active')?.getAttribute('data-under-panel') === 'kundesjekk');
x = await dom(html, 'http://localhost/wp-admin/admin.php?page=amendo-settings#om-oss');
sjekk('#om-oss: Om oss, og sidemenyen viser den aktiv', aktiv(x) === 'om-oss' && x.q('.amendo-sidemeny .amendo-tab.active')?.getAttribute('data-tab') === 'om-oss');

// Lagre-knappene og varselet om ulagrede endringer som før (1.4.51)
const bryter = x.q('input[name="b2b_bryter_auto"]');
if (bryter) {
  x.q('.amendo-tab[data-tab="b2b"]').click();
  bryter.checked = !bryter.checked;
  bryter.dispatchEvent(new x.w.Event('change', { bubbles: true }));
  await vent();
  sjekk('B2B-kort: «Du har ulagrede endringer» som før', !!x.q('.b2b-ulagret'));
} else sjekk('B2B-kort: «Du har ulagrede endringer» som før (kortet uten Tellix: hoppet over)', true);

// ── Versjon og logg ─────────────────────────────────────────────────────────
console.log('\nVersjon og logg');
await logg(['2026-12-08T10:00:00+00:00 INFO B2B: 2 brukere godkjent', '2026-12-08T10:05:00+00:00 INFO <b>tagg</b>']);
html = await side();
const system = html.slice(html.indexOf('id="tab-system"'), html.indexOf('id="tab-system"') + 3000);
sjekk('versjonen, WordPress, WooCommerce, PHP og modulene', system.includes(`<td>${VERSJON}</td>`) && /WordPress<\/th><td>\d/.test(system) && /WooCommerce<\/th><td>\d/.test(system) && system.includes('B2B, Amendo som hovedside'), system.slice(0, 900));
sjekk('loggen: de siste linjene, escapet', system.includes('B2B: 2 brukere godkjent') && system.includes('&lt;b&gt;tagg&lt;/b&gt;') && system.includes('amendo-test-2026-12-08-abc.log'));
const smSide = await side('shop_manager');
const smSystem = smSide.slice(smSide.indexOf('id="tab-system"'), smSide.indexOf('id="tab-system"') + 2500);
sjekk('butikkansvarlig: versjonen, men ikke loggen', smSystem.includes(`<td>${VERSJON}</td>`) && smSystem.includes('bare for administratorer') && !smSystem.includes('brukere godkjent'));
await logg(null);
html = await side();
sjekk('uten loggfil: beskjed, ingen feil', html.includes('Ingen Amendo-logg som fil'));

// ── Innstillingene i Moduler ────────────────────────────────────────────────
console.log('\nInnstillingene (fanen Moduler)');
const kort = html.slice(html.indexOf('id="amendo-hovedside-kort"'), html.indexOf('id="amendo-hovedside-kort"') + 4000);
sjekk('kortet i Moduler: bryteren av, Butikkansvarlig valgt som standard, ikke administrator', kort.includes('name="hovedside[finnes]"') && /name="hovedside\[enkel_meny\]" value="1"\s*>/.test(kort) && /value="shop_manager"\s+checked/.test(kort) && !kort.includes('value="administrator"'), kort.slice(0, 1500));
sjekk('butikkansvarlig ser kortet, men kan ikke endre', smSide.includes('id="amendo-hovedside-kort"') && !smSide.includes('name="hovedside[finnes]"') && smSide.includes('Bare en administrator kan endre dette'));
const tek = (await bruker({ login: 'tekniker1', pass: 'Pass-1453-x', rolle: 'shop_manager' })).id;
l = await lagre({ hovedside: { finnes: '1', enkel_meny: '1', roller: ['shop_manager', 'editor', 'administrator', 'finnes-ikke'], teknikere: [String(tek), 'x', '0'] } });
let lagret = JSON.parse(l.hovedside || 'null');
sjekk('lagring: bryteren, gyldige roller (ikke administrator, ikke ukjente), teknikerne som tall', lagret?.enkel_meny === true && JSON.stringify(lagret.roller) === '["editor","shop_manager"]', lagret);
sjekk('… teknikeren', JSON.stringify(lagret?.teknikere) === JSON.stringify([tek]), lagret);
const førSm = l.hovedside;
l = await lagre({ hovedside: { finnes: '1', roller: [] } }, 'shop_manager');
sjekk('butikkansvarlig kan ikke endre (urørt)', l.hovedside === førSm, l.hovedside);
l = await lagre({ butikk_navn: 'Testbutikk' });
sjekk('lagring uten markøren: urørt', JSON.parse(l.hovedside)?.enkel_meny === true);
l = await lagre({ hovedside: { finnes: '1' } });
sjekk('markør uten bryter og roller: av og ingen roller', JSON.stringify(JSON.parse(l.hovedside)) === JSON.stringify({ enkel_meny: false, roller: [], teknikere: [] }), l.hovedside);
html = await side();
sjekk('kortet viser teknikeren som kan velges', html.includes('tekniker1@example.com'));

// ── Ingen lagrede verdier endres, REST uendret ──────────────────────────────
console.log('\nREST uendret');
await innst(null);
const settingsPå = await rest('settings');
const reglerPå = await rest('leveringsregler');
const uten = s => { const k = { ...s }; delete k.moduler; return JSON.stringify(k); };
sjekk('/settings likt med og uten modulen (bortsett fra «moduler»)', uten(settingsFør) === uten(settingsPå), [...new Set([...Object.keys(settingsFør), ...Object.keys(settingsPå)])].filter(k => k !== 'moduler' && JSON.stringify(settingsFør[k]) !== JSON.stringify(settingsPå[k])));
// 1.4.61: hodelos kom etter hovedside, så nøkkelen står ikke lenger sist.
sjekk('«moduler» har hovedside, og moduler_kjente har nøkkelen etter henteblokk', settingsPå.moduler.includes('hovedside') && settingsPå.moduler_kjente.indexOf('hovedside') === settingsPå.moduler_kjente.indexOf('henteblokk') + 1, settingsPå.moduler_kjente);
sjekk('/leveringsregler likt', JSON.stringify(reglerFør) === JSON.stringify(reglerPå), Object.keys(reglerFør).filter(k => JSON.stringify(reglerFør[k]) !== JSON.stringify(reglerPå[k])));

// ── Kildekoden ──────────────────────────────────────────────────────────────
const kilde = ['includes/moduler/hovedside.php', 'includes/moduler/hovedside-meny.php', 'includes/moduler/hovedside-oversikt.php', 'assets/hovedside.js'].map(f => readFileSync(resolve(REPO, f), 'utf8')).join('\n');
sjekk('ingen butikknavn, ingen $.trim (jQuery 4), ingen error_log, ingen register_rest_route', !/garcon|garçon|aanerud|emmk/i.test(kilde) && !/\$\.trim\(/.test(kilde) && !/error_log\(/.test(kilde) && !/register_rest_route/.test(kilde));

await klargjor({ moduler: [] });
if (HPOS) await get('/amendo-test/v1/v1454-hpos', { paa: false });
ferdig();
