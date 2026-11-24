// 1.4.49: `meny_kategorier` — WooCommerce-kategoriene menyen viser, i
// rekkefølgen fra admin (Produktvisning → «Kategorier i menyen»). [] = alle på
// toppnivå, som i dag. Kategoriene fra mu/v1449-test.php, lagring via
// mu/v1448-test.php. Se includes/katalog.php.
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import { B, ADMIN_JS, JQUERY, get, sjekk, ferdig } from '../lib/felles.mjs';

const sett = o => get('/amendo-test/v1/v1423-sett', o);
const lagre = post => get('/amendo-test/v1/v1448-lagre', { post });
const side = async () => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
const settings = async () => (await fetch(B + '/amendo-settings/v1/settings&x=' + Date.now())).json();
const lagret = async () => JSON.parse((await get('/amendo-test/v1/v1449-lest')).verdi || 'null');
const J = x => JSON.stringify(x);
const kort = html => { const i = html.indexOf('id="meny-kategorier"'); return i < 0 ? '' : html.slice(i, html.indexOf('</template>', i) + 11); };

await get('/amendo-test/v1/setup');
await sett({ amendo_test_stille: '1', amendo_meny_kategorier: null });
const K = await get('/amendo-test/v1/v1449-kategorier', {});

console.log('/settings');
let s = await settings();
sjekk('aldri lagret: meny_kategorier = [] (alle på toppnivå, som i dag)', J(s.meny_kategorier) === '[]', s.meny_kategorier);

console.log('\nLagring');
await lagre({ amendo_endret: { meny_kategorier: '1' }, meny_kategorier: { finnes: '1', ider: [K.brod, K.under, String(K.kaker), 'x', '-3', '0', K.brod, K.borte] } });
s = await settings();
sjekk('rekkefølgen fra admin, unike, ugyldige ute, underkategori tillatt', J(s.meny_kategorier) === J([K.brod, K.under, K.kaker, K.borte]), s.meny_kategorier);
await get('/amendo-test/v1/v1449-kategorier', { slett: K.borte });
s = await settings();
sjekk('slettet kategori: ute av /settings med en gang, rekkefølgen står', J(s.meny_kategorier) === J([K.brod, K.under, K.kaker]), s.meny_kategorier);
let html = await side();
let k = kort(html);
const pos = id => k.indexOf('data-kategori="' + id + '"');
sjekk('admin: radene i rekkefølge med navn (forelder med), skjult felt per rad', pos(K.brod) > 0 && pos(K.brod) < pos(K.under) && pos(K.under) < pos(K.kaker) && k.includes('Brød 1449') && /Kaker 1449[^<]*Bløtkaker 1449|Bløtkaker 1449/.test(k) && k.includes('name="meny_kategorier[ider][]" value="' + K.kaker + '"'), k.slice(0, 1500));
sjekk('admin: slettet kategori står, merket', k.includes('Slettet kategori (#' + K.borte + ')'));
sjekk('admin: markør, flagg, velgeren uten navn (sendes ikke) og malen', k.includes('name="meny_kategorier[finnes]"') && k.includes('name="amendo_endret[meny_kategorier]" value=""') && /<select name="" class="amendo-kategori-velger" id="meny-kategori-velg"/.test(k) && k.includes('id="meny-kategori-mal"'), k.slice(-900));
sjekk('kortet ligger i fanen Produktvisning, etter katalogkortet', html.indexOf('id="meny-kategorier"') > html.indexOf('id="katalog"') && html.indexOf('id="katalog"') > html.indexOf('id="tab-produktvisning"'));
await lagre({ butikk_navn: 'Annen fane' });
s = await settings();
sjekk('lagring uten markøren: urørt', s.meny_kategorier.length === 3, s.meny_kategorier);
await lagre({ amendo_endret: { meny_kategorier: '' }, meny_kategorier: { finnes: '1', ider: [K.kaker] } });
s = await settings();
sjekk('flagget tomt: urørt', s.meny_kategorier.length === 3, s.meny_kategorier);
const mange = Array.from({ length: 60 }, (_, i) => 100000 + i);
await lagre({ amendo_endret: { meny_kategorier: '1' }, meny_kategorier: { finnes: '1', ider: mange } });
sjekk('maks 50 lagres', (await lagret())?.length === 50);

// ── admin.js i jsdom ────────────────────────────────────────────────────────
console.log('\nadmin.js i jsdom');
await lagre({ amendo_endret: { meny_kategorier: '1' }, meny_kategorier: { finnes: '1', ider: [K.brod] } });
const dom = new JSDOM(await side(), { url: 'http://localhost/wp-admin/admin.php?page=amendo-settings#produktvisning', runScripts: 'outside-only' });
const w = dom.window;
w.confirm = () => true;
w.eval(readFileSync(JQUERY, 'utf8'));
w.eval('window.jQuery = jQuery.noConflict(true);');
w.eval(readFileSync(ADMIN_JS, 'utf8'));
await new Promise(res => w.jQuery(res));
const d = w.document;
const ider = () => [...d.querySelectorAll('.meny-kategorier-liste input[name="meny_kategorier[ider][]"]')].map(e => Number(e.value));
const velg = id => { const v = d.querySelector('#meny-kategori-velg'); v.value = String(id); v.dispatchEvent(new w.Event('change', { bubbles: true })); d.querySelector('#meny-kategori-legg-til').click(); };
sjekk('jsdom: én rad fra før, «ingen valgt» skjult', J(ider()) === J([K.brod]) && d.querySelector('.meny-kategorier-tom').hidden === true, ider());
velg(K.kaker);
const ny = [...d.querySelectorAll('.meny-kategori-rad')].at(-1);
sjekk('jsdom: lagt til fra velgeren, navnet uten antall, velgeren tømt', J(ider()) === J([K.brod, K.kaker]) && !/\(\d+\)$/.test(ny.querySelector('.meny-kategori-navn').textContent) && ny.querySelector('.meny-kategori-navn').textContent.includes('Kaker 1449') && d.querySelector('#meny-kategori-velg').value === '', [ider(), ny.querySelector('.meny-kategori-navn').textContent]);
velg(K.kaker);
sjekk('jsdom: samme kategori to ganger = én rad', J(ider()) === J([K.brod, K.kaker]), ider());
velg(K.under);
ny.querySelector('.meny-kategori-opp').click();
sjekk('jsdom: ↑ flytter opp', J(ider()) === J([K.kaker, K.brod, K.under]), ider());
d.querySelectorAll('.meny-kategori-rad')[0].querySelector('.meny-kategori-ned').click();
sjekk('jsdom: ↓ flytter ned', J(ider()) === J([K.brod, K.kaker, K.under]), ider());
sjekk('jsdom: delen er merket som endret, malen er ikke i skjemaet', d.querySelector('#meny-kategorier > .amendo-endret').value === '1' && !d.querySelector('form [name="meny_kategorier[ider][]"][value="__id__"]'));
[...d.querySelectorAll('.meny-kategori-fjern')].forEach(b => b.click());
sjekk('jsdom: Fjern alle → tom liste og «ingen valgt» vises', ider().length === 0 && d.querySelector('.meny-kategorier-tom').hidden === false, ider());
await lagre({ amendo_endret: { meny_kategorier: '1' }, meny_kategorier: { finnes: '1' } });
s = await settings();
sjekk('lagret tom liste: [] (alle på toppnivå)', J(s.meny_kategorier) === '[]', s.meny_kategorier);

await sett({ amendo_meny_kategorier: null, amendo_test_stille: null });
ferdig();
