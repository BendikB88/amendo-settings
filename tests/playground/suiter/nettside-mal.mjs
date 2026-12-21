// 1.4.57: nettsidemalen (bakeri | retail) — admin skjuler fanene og feltene
// malen ikke leser, «Se på nettsiden» øverst i fanene, og Om oss-teksten.
// Se includes/nettside-mal.php.
//
// Rutene i mu/v1454-test.php (den ekte lagringen, options) og siden fra
// mu/v1414-test.php. Lista for hver mal leses fra pluginen selv (JSON-en på
// siden), så suiten sjekker at hver oppføring finnes i admin.

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { JSDOM } from 'jsdom';
import { B, REPO, ADMIN_JS, JQUERY, get, sjekk, ferdig } from '../lib/felles.mjs';

const J = JSON.stringify;
const rest = async sti => (await fetch(B + '/amendo-settings/v1/' + sti)).json();
const lagre = post => get('/amendo-test/v1/v1454-lagre', { post, rolle: 'admin' });
const sett = options => get('/amendo-test/v1/v1454-sett', { options });
const side = async (ekstra = '') => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin' + ekstra)).text();
const oppsettFra = html => JSON.parse((html.match(/<script type="application\/json" id="amendo-nettside-mal">([\s\S]*?)<\/script>/) || [, '{}'])[1]);
const URL_FRONT = 'https://nettside.example';

async function dom(html, hash = '', hovedside = false) {
  const d0 = new JSDOM(html, { url: 'http://localhost/wp-admin/admin.php?page=amendo-settings' + hash, runScripts: 'outside-only' });
  const w = d0.window;
  const feil = [];
  w.addEventListener('error', e => feil.push(e.message));
  w.confirm = () => true;
  w.eval(readFileSync(JQUERY, 'utf8'));
  w.eval('window.jQuery = jQuery.noConflict(true);');
  w.eval(readFileSync(ADMIN_JS, 'utf8'));
  if (hovedside) w.eval(readFileSync(resolve(REPO, 'assets/hovedside.js'), 'utf8'));
  await new Promise(r => w.jQuery(r));
  return { w, d: w.document, feil };
}
const skjult = el => !!el?.closest('[data-mal-skjult]');

await sett({ amendo_nettside_mal: null, amendo_frontend_url: null, amendo_moduler: [] });

// ── Standard: ingen mal ─────────────────────────────────────────────────────
console.log('Ingen mal valgt (som før)');
let html = await side();
let o = oppsettFra(html);
sjekk('velgeren i kortet Nettsiden, «Ikke valgt» valgt, med markør', /id="nettside-felter"[\s\S]*name="nettside_mal_finnes"[\s\S]*<select id="nettside_mal" name="nettside_mal">\s*<option value=""\s+selected/.test(html));
sjekk('valgene: tom, bakeri, retail', J([...(html.match(/<select id="nettside_mal"[^>]*>([\s\S]*?)<\/select>/) || [, ''])[1].matchAll(/value="([^"]*)"/g)].map(m => m[1])) === J(['', 'bakeri', 'retail']));
sjekk('oppsettet: ingen mal, ingenting skjult, ingen URL', o.mal === '' && o.skjul_faner.length === 0 && o.skjul_felt.length === 0 && o.url === '', o);
sjekk('ingen stripe', !html.includes('id="amendo-mal-stripe"'));
let t = await dom(html);
sjekk('jsdom: ingenting merket skjult', t.d.querySelectorAll('[data-mal-skjult]').length === 0);
sjekk('jsdom: uten Frontend-URL ingen «Se på nettsiden»', t.d.querySelectorAll('.amendo-se-nettside').length === 0);

await sett({ amendo_frontend_url: URL_FRONT });
t = await dom(await side());
sjekk('ingen mal, med Frontend-URL: Forside, Om oss og Kontakt har lenken', ['forside', 'om-oss', 'kontakt'].every(f => t.d.querySelector('#tab-' + f + ' > .amendo-se-nettside')));
sjekk('ingen mal: Avdelinger har INGEN lenke (kommer bare fra malens liste)', !t.d.querySelector('#tab-avdelinger > .amendo-se-nettside') && !('avdelinger' in oppsettFra(await side()).sider));
await sett({ amendo_frontend_url: null });

// ── Om oss ──────────────────────────────────────────────────────────────────
console.log('\nOm oss');
sjekk('Om oss sier at det er her siden fylles ut', html.includes('Det er her du fyller ut siden Om oss på nettsiden (/om-oss).'));
sjekk('… og at lenken i menyen kommer av seg selv når siden har innhold', html.includes('Når siden har innhold, kommer lenken «Om oss» i menyen av seg selv'));

// ── Lagring ─────────────────────────────────────────────────────────────────
console.log('\nLagring');
let r = await lagre({ nettside_mal_finnes: '1', nettside_mal: 'retail' });
sjekk('retail lagret', /saved/.test(r.til || '') && oppsettFra(await side()).mal === 'retail', r.til);
r = await lagre({ nettside_mal: 'bakeri' });
sjekk('uten markøren: urørt', oppsettFra(await side()).mal === 'retail');
r = await lagre({ nettside_mal_finnes: '1', nettside_mal: 'tull' });
sjekk('ukjent verdi = ikke valgt', oppsettFra(await side()).mal === '');
r = await lagre({ nettside_mal_finnes: '1', nettside_mal: 'bakeri' });
sjekk('bakeri lagret', oppsettFra(await side()).mal === 'bakeri');
await sett({ amendo_nettside_mal: '<script>' });
sjekk('ødelagt verdi i databasen = ikke valgt', oppsettFra(await side()).mal === '');
await sett({ amendo_nettside_mal: null });
const sUten = J(await rest('settings')), lUten = J(await rest('leveringsregler'));
await sett({ amendo_nettside_mal: 'retail' });
sjekk('REST er uendret av valget (/settings og /leveringsregler)', J(await rest('settings')) === sUten && J(await rest('leveringsregler')) === lUten);

// ── Hver mal ────────────────────────────────────────────────────────────────
for (const mal of ['bakeri', 'retail']) {
  console.log(`\nMalen ${mal}`);
  await sett({ amendo_nettside_mal: mal, amendo_frontend_url: URL_FRONT + '/', amendo_moduler: ['b2b', 'helsebygget', 'bedriftspakker'] });
  html = await side();
  o = oppsettFra(html);
  sjekk(`${mal}: oppsettet`, o.mal === mal && o.url === URL_FRONT && Array.isArray(o.skjul_faner) && Array.isArray(o.skjul_felt), o);
  sjekk(`${mal}: stripen bare når noe er skjult`, html.includes('id="amendo-mal-stripe"') === (o.skjul_faner.length + o.skjul_felt.length > 0));
  t = await dom(html);
  const { d } = t;
  for (const fane of o.skjul_faner) {
    const knapp = [...d.querySelectorAll('.amendo-tab')].find(b => b.dataset.tab === fane);
    sjekk(`${mal}: fanen «${fane}» finnes og er skjult (knapp og panel)`, !!knapp && knapp.dataset.malSkjult === '1' && d.querySelector('#tab-' + fane)?.dataset.malSkjult === '1');
  }
  for (const felt of o.skjul_felt) {
    const treff = felt.startsWith('#') ? [d.getElementById(felt.slice(1))].filter(Boolean) : [...d.querySelectorAll('[name]')].filter(e => e.name === felt || e.name.startsWith(felt + '['));
    sjekk(`${mal}: feltet «${felt}» finnes i admin og er skjult`, treff.length > 0 && treff.every(skjult), treff.length);
  }
  const vist = [...d.querySelectorAll('.amendo-tab')].filter(b => !skjult(b)).map(b => b.dataset.tab);
  sjekk(`${mal}: Butikk, Design og Moduler vises alltid`, ['butikk', 'design', 'moduler'].every(f => vist.includes(f)), vist);
  sjekk(`${mal}: velgeren for malen er aldri skjult`, !skjult(d.getElementById('nettside_mal')));
  // Skjult er ikke slettet: alle feltene står i skjemaet.
  const skjema = d.querySelector('#nettside_mal').closest('form');
  const navn = new Set([...new t.w.FormData(skjema)].map(([n]) => n));
  const skjulteNavn = [...skjema.querySelectorAll('[name]')].filter(e => skjult(e) && e.form === skjema && !e.disabled && !e.multiple && e.type !== 'checkbox' && e.type !== 'radio' && e.type !== 'button' && e.type !== 'submit' && e.tagName !== 'BUTTON').map(e => e.name);
  sjekk(`${mal}: skjulte felter sendes fortsatt med skjemaet`, skjulteNavn.every(n => navn.has(n)), skjulteNavn.filter(n => !navn.has(n)).slice(0, 5));

  // «Se på nettsiden»
  for (const [fane, sti] of Object.entries(o.sider)) {
    const panel = d.getElementById('tab-' + fane);
    if (!panel) continue; // fanen finnes ikke her (modul av)
    const lenke = panel.querySelector(':scope > .amendo-se-nettside');
    sjekk(`${mal}: «Se på nettsiden» i ${fane} → ${sti}`, !!lenke && lenke.getAttribute('href') === URL_FRONT + sti && lenke.target === '_blank' && /noopener/.test(lenke.rel) && lenke.textContent.includes('Se på nettsiden'), lenke?.getAttribute('href'));
  }
  for (const fane of ['om-oss', 'forside', 'kontakt']) {
    if (o.skjul_faner.includes(fane)) continue;
    sjekk(`${mal}: ${fane} har lenken`, !!d.querySelector('#tab-' + fane + ' > .amendo-se-nettside'));
  }
  sjekk(`${mal}: Avdelinger har lenke bare når malens liste har en side for den`, !!d.querySelector('#tab-avdelinger > .amendo-se-nettside') === ('avdelinger' in o.sider), o.sider.avdelinger);
  sjekk(`${mal}: Moduler og Levering har ingen lenke`, !d.querySelector('#tab-moduler > .amendo-se-nettside') && !d.querySelector('#tab-levering > .amendo-se-nettside'));

  if (o.skjul_faner.length + o.skjul_felt.length > 0) {
    const vis = d.querySelector('.amendo-mal-vis-alt');
    const wrap = d.querySelector('.amendo-wrap');
    vis.click();
    sjekk(`${mal}: «Vis alt» viser det skjulte`, wrap.classList.contains('amendo-mal-vis-alt') && vis.textContent === 'Vis bare det malen bruker');
    vis.click();
    sjekk(`${mal}: og skjuler det igjen`, !wrap.classList.contains('amendo-mal-vis-alt') && vis.textContent === 'Vis alt');
  }
  if (o.skjul_faner.length) {
    const t2 = await dom(html, '#' + o.skjul_faner[0]);
    sjekk(`${mal}: adressen peker på en skjult fane → alt vises`, t2.d.querySelector('.amendo-wrap').classList.contains('amendo-mal-vis-alt'));
  }
  sjekk(`${mal}: ingen JS-feil`, t.feil.length === 0, t.feil);
}

// ── Sidemenyen (hovedside) ──────────────────────────────────────────────────
console.log('\nMed sidemenyen');
await sett({ amendo_nettside_mal: 'retail', amendo_moduler: ['hovedside'] });
html = await side();
o = oppsettFra(html);
t = await dom(html, '#butikk', true);
const fanerISidemeny = [...t.d.querySelectorAll('.amendo-sidemeny .amendo-tab')];
sjekk('sidemenyen: de skjulte fanene er fortsatt skjult', o.skjul_faner.every(f => { const b = fanerISidemeny.find(x => x.dataset.tab === f); return !b || skjult(b); }));
sjekk('sidemenyen: en gruppe er skjult bare når alle fanene i den er det', [...t.d.querySelectorAll('.amendo-gruppe')].every(g => (g.dataset.malSkjult === '1') === [...g.querySelectorAll('.amendo-tab')].every(b => b.dataset.malSkjult === '1')));
sjekk('sidemenyen: ingen JS-feil', t.feil.length === 0, t.feil);

// ── CSS og kildekoden ───────────────────────────────────────────────────────
console.log('\nCSS og kildekoden');
const css = readFileSync(resolve(REPO, 'assets/admin.css'), 'utf8');
sjekk('CSS skjuler [data-mal-skjult] bare uten «Vis alt»', css.includes('.amendo-wrap:not(.amendo-mal-vis-alt) [data-mal-skjult] { display: none !important; }'));
const kilde = readFileSync(resolve(REPO, 'includes/nettside-mal.php'), 'utf8');
sjekk('kildekoden: ingen sletting, ingen REST-felt', !/delete_option|update_option\('amendo_(?!nettside_mal)/.test(kilde) && !/amendo_settings_svar|register_rest_route/.test(kilde));

await sett({ amendo_nettside_mal: null, amendo_frontend_url: null, amendo_moduler: [] });
ferdig();
