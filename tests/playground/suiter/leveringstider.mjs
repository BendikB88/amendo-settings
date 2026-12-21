// 1.4.57: `levering.leveringstider` i /leveringsregler — samme form som en
// avdelings åpningstider, samme editor i admin. Standard null (= som i dag).
//
// Rutene i mu/v1454-test.php (den ekte lagringen, options) og siden fra
// mu/v1414-test.php. Se includes/leveringsregler.php.

import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import { B, ADMIN_JS, JQUERY, get, sjekk, ferdig } from '../lib/felles.mjs';

const J = JSON.stringify;
const rest = async sti => (await fetch(B + '/amendo-settings/v1/' + sti)).json();
const levering = async () => (await rest('leveringsregler')).levering;
const lagre = (post, rolle = 'admin') => get('/amendo-test/v1/v1454-lagre', { post, rolle });
const sett = options => get('/amendo-test/v1/v1454-sett', { options });
const settRaa = raa => get('/amendo-test/v1/v1454-sett', { raa }); // arrayer som de er (optionen er en PHP-array)
const side = async (ekstra = '') => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin' + ekstra)).text();

const DAGER = ['mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag'];
const tider = (endre = {}) => Object.fromEntries(DAGER.map(d => [d, endre[d] ?? { åpen: 'on', fra: '10:00', til: '16:00' }]));
const post = (endre, ekstra = {}) => ({ levering_leveringstider_finnes: '1', levering_leveringstider_aktiv: '1', levering_leveringstider: tider(endre), ...ekstra });
let r, l, html;

await sett({ amendo_levering_leveringstider: null, amendo_avdelinger: [{ navn: 'Sentrum', adresse: 'Gata 1', åpningstider: tider() }] });

// ── Standard ────────────────────────────────────────────────────────────────
console.log('Standard');
l = await levering();
sjekk('aldri lagret: leveringstider null (= som i dag)', 'leveringstider' in l && l.leveringstider === null, l);
sjekk('de andre feltene i levering står som før, leveringstider sist', J(Object.keys(l)) === J(['aktiv', 'metode', 'tidsluke_minutter', 'prosesseringstid', 'har_wolt', 'min_timer', 'luke_minutter', 'krever_gruppe', 'leveringstider']), Object.keys(l));
sjekk('ikke i /settings', !('leveringstider' in ((await rest('settings')).levering || {})));

// ── Admin ───────────────────────────────────────────────────────────────────
console.log('\nAdmin');
html = await side();
const blokk = (html.match(/<div class="amendo-field" id="levering-leveringstider"[\s\S]*?<\/div>\s*<\/div>\s*<\/div>/) || [''])[0];
sjekk('i fanen Levering, med lagringsdel og markør', /id="tab-levering"[\s\S]*id="levering-leveringstider"/.test(html) && blokk.includes('data-amendo-del="leveringstider"') && blokk.includes('name="amendo_endret[leveringstider]"') && blokk.includes('name="levering_leveringstider_finnes"'));
sjekk('«Egne leveringstider» av og editoren skjult', /name="levering_leveringstider_aktiv" value="1" class="amendo-leveringstider-aktiv"\s*>/.test(blokk) && blokk.includes('class="amendo-leveringstider-tider" hidden'));
const navn = [...blokk.matchAll(/name="(levering_leveringstider\[[^"]+)"/g)].map(m => m[1]);
sjekk('samme editor: sju dager × åpen/fra/til i rekkefølge', J(navn) === J(DAGER.flatMap(d => ['åpen', 'fra', 'til'].map(f => `levering_leveringstider[${d}][${f}]`))) && (blokk.match(/class="åpningstider-rad"/g) || []).length === 7 && blokk.includes('<span>Dag</span><span>Åpen</span><span>Fra</span><span>Til</span>'), navn);

// ── Lagring ─────────────────────────────────────────────────────────────────
console.log('\nLagring');
r = await lagre(post({ lørdag: { fra: '10:00', til: '14:00' }, søndag: {}, mandag: { åpen: 'on', fra: '07:30:00', til: '15:00' } }));
l = await levering();
sjekk('lagret', /saved/.test(r.til || ''), r.til);
sjekk('sju dager i rekkefølge, form { åpen, fra, til }', J(Object.keys(l.leveringstider || {})) === J(DAGER) && DAGER.every(d => J(Object.keys(l.leveringstider[d])) === J(['åpen', 'fra', 'til'])), l.leveringstider);
sjekk('åpen som "1"/"0"', l.leveringstider.tirsdag.åpen === '1' && l.leveringstider.lørdag.åpen === '0' && l.leveringstider.søndag.åpen === '0', l.leveringstider);
sjekk('HH:MM (sekunder kuttet)', l.leveringstider.mandag.fra === '07:30' && l.leveringstider.mandag.til === '15:00' && l.leveringstider.tirsdag.fra === '10:00', l.leveringstider.mandag);
sjekk('stengt dag beholder tidene, stengt dag uten tid = ""', l.leveringstider.lørdag.fra === '10:00' && l.leveringstider.lørdag.til === '14:00' && l.leveringstider.søndag.fra === '' && l.leveringstider.søndag.til === '', [l.leveringstider.lørdag, l.leveringstider.søndag]);
html = await side();
sjekk('admin: på, editoren synlig med de lagrede verdiene', /name="levering_leveringstider_aktiv" value="1" class="amendo-leveringstider-aktiv"\s*checked/.test(html) && !html.includes('class="amendo-leveringstider-tider" hidden') && /name="levering_leveringstider\[mandag\]\[fra\]" value="07:30"/.test(html) && !/name="levering_leveringstider\[lørdag\]\[åpen\]"\s*checked/.test(html));

const for_ = J((await levering()).leveringstider);
r = await lagre({ levering_leveringstider_aktiv: '1', levering_leveringstider: tider({ mandag: { åpen: 'on', fra: '01:00', til: '02:00' } }) });
sjekk('uten markøren: urørt', /saved/.test(r.til || '') && J((await levering()).leveringstider) === for_);
r = await lagre(post({ mandag: { åpen: 'on', fra: '01:00', til: '02:00' } }, { amendo_endret: { leveringstider: '' } }));
sjekk('lagringsdelen ikke endret (flagget tomt): urørt', /saved/.test(r.til || '') && J((await levering()).leveringstider) === for_);
r = await lagre(post({ mandag: { åpen: 'on', fra: '01:00', til: '02:00' } }, { amendo_endret: { leveringstider: '1' } }));
sjekk('flagget 1: lagret', (await levering()).leveringstider.mandag.fra === '01:00');
r = await lagre(post({}, { amendo_endret: { leveringstider: '1' }, amendo_versjon: { leveringstider: 'gammel' } }));
sjekk('endret på serveren siden siden ble lastet: hele lagringen avvist', /avvist=leveringstider/.test(r.til || '') && (await levering()).leveringstider.mandag.fra === '01:00', r.til);
html = await side('&avvist=leveringstider');
sjekk('avvist-meldingen sier «Leveringstider»', html.includes('Leveringstider'));

r = await lagre({ levering_leveringstider_finnes: '1', levering_leveringstider: tider() });
l = await levering();
sjekk('«Egne leveringstider» av: null igjen (= som i dag)', /saved/.test(r.til || '') && l.leveringstider === null, l.leveringstider);

// ── Åpen dag uten klokkeslett ───────────────────────────────────────────────
console.log('\nÅpen dag må ha klokkeslett');
await sett({ amendo_levering_leveringstider: null });
for (const [hva, endre, forventet] of [
  ['fra tom', { mandag: { åpen: 'on', fra: '', til: '16:00' } }, 'Levering:mandag'],
  ['til mangler', { onsdag: { åpen: 'on', fra: '10:00' } }, 'Levering:onsdag'],
  ['25:00', { fredag: { åpen: 'on', fra: '25:00', til: '16:00' } }, 'Levering:fredag'],
  ['to dager', { lørdag: { åpen: 'on', fra: '', til: '' }, søndag: { åpen: 'on', fra: 'x', til: '12:00' } }, 'Levering:lørdag,Levering:søndag'],
]) {
  r = await lagre(post(endre, { butikk_slagord: 'Skal ikke lagres leveringstider' }));
  const til = decodeURIComponent(r.til || '');
  sjekk(`${hva}: avvist med «${forventet}»`, til.includes('uten_tid=' + forventet) && !til.includes('saved'), r.til);
  sjekk(`${hva}: ingenting lagret`, (await levering()).leveringstider === null && (await rest('settings')).butikk.slagord !== 'Skal ikke lagres leveringstider');
}
r = await lagre({ levering_leveringstider_finnes: '1', levering_leveringstider: tider({ mandag: { åpen: 'on', fra: '', til: '' } }) });
sjekk('åpen dag uten tid, men egne tider av: lagres (null)', /saved/.test(r.til || '') && (await levering()).leveringstider === null, r.til);
r = await lagre(post({ mandag: { åpen: 'on', fra: '', til: '' } }, { amendo_endret: { leveringstider: '' } }));
sjekk('flagget tomt: stopper ikke en annen fane', /saved/.test(r.til || ''), r.til);
r = await lagre({ ...post({ tirsdag: { åpen: 'on', fra: '', til: '' } }), avdelinger: [{ navn: 'Sentrum', adresse: 'Gata 1', åpningstider: tider({ mandag: { åpen: 'on', fra: '', til: '' } }) }] });
sjekk('sammen med en avdeling: begge i lista, avdelingen først', decodeURIComponent(r.til || '').includes('uten_tid=Sentrum:mandag,Levering:tirsdag'), r.til);
html = await side('&uten_tid=' + encodeURIComponent('Levering:tirsdag'));
sjekk('meldingen i admin', html.includes('Ikke lagret: en dag er merket åpen uten klokkeslett (Levering – tirsdag)'));

// ── Rensing ved lesing ──────────────────────────────────────────────────────
console.log('\nRensing');
await settRaa({ amendo_levering_leveringstider: { mandag: { åpen: '1', fra: '', til: '12:00' }, tirsdag: { åpen: '1', fra: '8:00', til: '12:00' }, onsdag: { åpen: '1', fra: '08:00', til: '12:00', ekstra: 'x' }, ukjent: { åpen: '1' } } });
l = (await levering()).leveringstider;
sjekk('lagret uten gyldig tid = stengt, manglende dager stengt, ukjente nøkler ute', J(Object.keys(l)) === J(DAGER) && l.mandag.åpen === '0' && l.tirsdag.åpen === '0' && J(l.onsdag) === J({ åpen: '1', fra: '08:00', til: '12:00' }) && J(l.søndag) === J({ åpen: '0', fra: '', til: '' }), l);
await sett({ amendo_levering_leveringstider: 'tull' });
sjekk('ødelagt option = null', (await levering()).leveringstider === null);

// ── admin.js i jsdom ────────────────────────────────────────────────────────
console.log('\nadmin.js i jsdom');
await sett({ amendo_levering_leveringstider: null, amendo_avdelinger: [{ navn: 'Sentrum', adresse: 'Gata 1', telefon: '1', åpningstider: Object.fromEntries(DAGER.map(d => [d, { åpen: '1', fra: '09:00', til: '17:00' }])) }] });
const dom = new JSDOM(await side(), { url: 'http://localhost/wp-admin/admin.php?page=amendo-settings#levering', runScripts: 'outside-only' });
const w = dom.window;
const feilJs = [];
w.addEventListener('error', e => feilJs.push(e.message));
w.confirm = () => true;
w.eval(readFileSync(JQUERY, 'utf8'));
w.eval('window.jQuery = jQuery.noConflict(true);');
w.eval(readFileSync(ADMIN_JS, 'utf8'));
await new Promise(res => w.jQuery(res));
const d = w.document;
const blokkEl = d.querySelector('#levering-leveringstider');
const skjema = blokkEl.closest('form');
const send = () => { const e = new w.Event('submit', { bubbles: true, cancelable: true }); skjema.dispatchEvent(e); return e.defaultPrevented; };
const aktiv = blokkEl.querySelector('.amendo-leveringstider-aktiv');
const tiderEl = blokkEl.querySelector('.amendo-leveringstider-tider');
const felt = (dag, f) => blokkEl.querySelector(`input[name="levering_leveringstider[${dag}][${f}]"]`);
const endre = (el, v) => { el.value = v; el.dispatchEvent(new w.Event('input', { bubbles: true })); };
const klikk = (el, v) => { el.checked = v; el.dispatchEvent(new w.Event('change', { bubbles: true })); };

sjekk('jsdom: i samme skjema som avdelingene', skjema === d.querySelector('#avdelinger-liste')?.closest('form'));
const avdNavn = [...d.querySelectorAll('#avdelinger-liste .avdeling-kort')].slice(0, 1).flatMap(k => [...k.querySelectorAll('.åpningstider-grid [name]')].map(e => e.name));
sjekk('jsdom: Avdelinger bruker den samme editoren (navn i samme rekkefølge, samme rader)', J(avdNavn) === J(DAGER.flatMap(dag => ['åpen', 'fra', 'til'].map(f => `avdelinger[0][åpningstider][${dag}][${f}]`))) && J([...blokkEl.querySelectorAll('.åpningstider-rad')].map(r => r.querySelector('.dag-navn').textContent)) === J([...d.querySelectorAll('#avdelinger-liste .avdeling-kort')[0].querySelectorAll('.åpningstider-rad')].map(r => r.querySelector('.dag-navn').textContent)), avdNavn);
sjekk('jsdom: av, editoren skjult, skjemaet sendes', !aktiv.checked && tiderEl.hidden && send() === false);
endre(felt('mandag', 'fra'), '');
sjekk('jsdom: av + åpen dag uten tid: sendes likevel (lagres ikke)', send() === false && !d.querySelector('#amendo-uten-tid'));
klikk(aktiv, true);
sjekk('jsdom: på viser editoren og merker delen endret', !tiderEl.hidden && blokkEl.querySelector('input[name="amendo_endret[leveringstider]"]').value === '1');
sjekk('jsdom: på + åpen mandag uten «fra» → stoppet', send() === true);
const melding = d.querySelector('#amendo-uten-tid');
sjekk('jsdom: melding «Levering – mandag» i fanen Levering, fanen åpnet, raden merket', !!melding && melding.textContent.includes('Levering – mandag') && !!melding.closest('#tab-levering') && d.querySelector('.amendo-tab[data-tab="levering"]').classList.contains('active') && felt('mandag', 'fra').closest('.åpningstider-rad').classList.contains('amendo-mangler-tid'), [melding?.textContent, d.querySelector('.amendo-tab.active')?.dataset.tab]);
sjekk('jsdom: feltet som mangler har fokus', d.activeElement === felt('mandag', 'fra'));
endre(felt('mandag', 'fra'), '08:00');
sjekk('jsdom: tid fylt inn → meldingen og merket borte', !d.querySelector('#amendo-uten-tid') && !d.querySelector('#levering-leveringstider .amendo-mangler-tid'));
sjekk('jsdom: sendes igjen', send() === false);
endre(felt('fredag', 'til'), '');
klikk(blokkEl.querySelector('input[name="levering_leveringstider[fredag][åpen]"]'), false);
sjekk('jsdom: tom tid, men «Åpen» fjernet → sendes', send() === false);
endre(felt('tirsdag', 'til'), '');
klikk(aktiv, false);
sjekk('jsdom: egne tider slått av igjen → sendes, editoren skjult, ingen merket rad', send() === false && tiderEl.hidden && !d.querySelector('#levering-leveringstider .amendo-mangler-tid'));
klikk(aktiv, true);
const avdFra = d.querySelector('#avdelinger-liste input[name$="[onsdag][fra]"]');
endre(avdFra, '');
sjekk('jsdom: avdeling og levering: avdelingen først, begge i meldingen, fanen Avdelinger', send() === true && /Sentrum – onsdag.*Levering – tirsdag/.test(d.querySelector('#amendo-uten-tid')?.textContent || '') && !!d.querySelector('#amendo-uten-tid').closest('#tab-avdelinger'), d.querySelector('#amendo-uten-tid')?.textContent);
sjekk('jsdom: ingen JS-feil', feilJs.length === 0, feilJs);

await sett({ amendo_levering_leveringstider: null, amendo_avdelinger: null });
ferdig();
