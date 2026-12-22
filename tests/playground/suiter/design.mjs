// 1.4.57 (Bendik, 18.12.2026 — retail-malen leser designet fra /settings):
//  - design.font_brodtekst { familie }, fontene som nedtrekkslister med malens
//    utvalg, uten feltet for Google-adressen
//  - primær-/sekundærfarge '' når de aldri er lagret (før #b45309/#1c1917)
//  - design.forsideflate og design.hjorneradius
//  - alle designfeltene starter et nytt bygg
//  - nøytral plassholder i slagordfeltet
//  - en åpen dag uten klokkeslett kan ikke lagres (PHP og admin.js)
// Se includes/nettside-felter.php, includes/bygg.php og
// amendo_avdelinger_uten_tid() i includes/leveringsregler.php.
//
// Rutene i mu/v1454-test.php (lagring, options, bygget, deploy hooken) og
// siden fra mu/v1414-test.php.
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import { B, ADMIN_JS, JQUERY, get, sjekk, ferdig } from '../lib/felles.mjs';

const J = JSON.stringify;
const rest = async sti => (await fetch(B + '/amendo-settings/v1/' + sti)).json();
const settings = () => rest('settings');
const lagre = (post, rolle = 'admin') => get('/amendo-test/v1/v1454-lagre', { post, rolle });
const sett = options => get('/amendo-test/v1/v1454-sett', { options });
const bygg = (body = {}) => get('/amendo-test/v1/v1454-bygg', body);
const api = (metode, body) => get('/amendo-test/v1/v1454-rest', { metode, sti: '/amendo-settings/v1/nettbutikk/deploy-hook', body, rolle: 'admin' });
const side = async (ekstra = '') => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin' + ekstra)).text();

const FONTER = ['Playfair Display', 'Lora', 'Poppins', 'Montserrat', 'Inter', 'Bricolage Grotesque', 'DM Sans', 'Georgia'];
const DESIGN = ['amendo_design_primærfarge', 'amendo_design_sekundærfarge', 'amendo_design_font_overskrift', 'amendo_design_font_brodtekst', 'amendo_design_forsideflate', 'amendo_design_hjorneradius', 'amendo_design_farger', 'amendo_design_tema'];
const nullstill = () => sett(Object.fromEntries([...DESIGN, 'amendo_deploy_hook', 'amendo_avdelinger'].map(k => [k, null])));

await nullstill();
await bygg({ nullstill: true });

// ── Standard ────────────────────────────────────────────────────────────────
console.log('Standard: aldri lagret');
let s = await settings();
sjekk('primærfarge og sekundærfarge = "" (før #b45309 og #1c1917)', s.design.primærfarge === '' && s.design.sekundærfarge === '', [s.design.primærfarge, s.design.sekundærfarge]);
sjekk('font_brodtekst = { familie: "" }', J(s.design.font_brodtekst) === '{"familie":""}', s.design.font_brodtekst);
sjekk('font_overskrift = { familie: "", url: "" } som før (url står i svaret)', J(s.design.font_overskrift) === '{"familie":"","url":""}', s.design.font_overskrift);
sjekk('forsideflate = "" og hjorneradius = null', s.design.forsideflate === '' && s.design.hjorneradius === null, [s.design.forsideflate, s.design.hjorneradius]);
sjekk('de gamle designfeltene står (tema, farger med 11 nøkler)', 'tema' in s.design && Object.keys(s.design.farger).length === 11);
await sett({ amendo_design_primærfarge: '#b45309', amendo_design_sekundærfarge: '#1c1917' });
s = await settings();
sjekk('LAGRET #b45309/#1c1917 (lagret før 1.4.57) sendes som før', s.design.primærfarge === '#b45309' && s.design.sekundærfarge === '#1c1917', [s.design.primærfarge, s.design.sekundærfarge]);
await sett({ amendo_design_primærfarge: null, amendo_design_sekundærfarge: null });

// ── Lagring ─────────────────────────────────────────────────────────────────
console.log('\nLagring');
let r = await lagre({ design_primærfarge: '#E663A9', design_sekundærfarge: '#4A1D3F' });
s = await settings();
sjekk('primær-/sekundærfarge lagret med små bokstaver', s.design.primærfarge === '#e663a9' && s.design.sekundærfarge === '#4a1d3f' && /saved/.test(r.til || ''), [s.design.primærfarge, s.design.sekundærfarge, r.til]);
await lagre({ butikk_slagord: 'Slagord 1457' });
s = await settings();
sjekk('lagring uten fargefeltene: urørt', s.design.primærfarge === '#e663a9' && s.design.sekundærfarge === '#4a1d3f');
for (const [navn, v] of [['tekst «red»', 'red'], ['#12345', '#12345'], ['url(x)', 'url(x)'], ['<script>', '<script>']]) {
  await lagre({ design_primærfarge: '#e663a9' });
  await lagre({ design_primærfarge: v });
  sjekk(`primærfarge ${navn}: ikke en farge = ""`, (await settings()).design.primærfarge === '', v);
}
await lagre({ design_primærfarge: '#abc', design_sekundærfarge: '' });
s = await settings();
sjekk('#abc godtas, tomt felt = "" (ikke satt)', s.design.primærfarge === '#abc' && s.design.sekundærfarge === '', [s.design.primærfarge, s.design.sekundærfarge]);

await sett({ amendo_design_font_overskrift: { familie: 'Lora', url: 'https://fonts.googleapis.com/css2?family=Lora' } });
await lagre({ nettside_finnes: '1', design_font: { familie: 'Poppins' }, design_font_brodtekst: 'dm sans' });
s = await settings();
sjekk('overskriftsfont fra lista; url "" når den ikke sendes (feltet er borte fra admin)', J(s.design.font_overskrift) === '{"familie":"Poppins","url":""}', s.design.font_overskrift);
sjekk('brødtekstfont «dm sans» → navnet i utvalget «DM Sans»', s.design.font_brodtekst.familie === 'DM Sans', s.design.font_brodtekst);
for (const f of FONTER) {
  await lagre({ nettside_finnes: '1', design_font: { familie: f }, design_font_brodtekst: f });
  s = await settings();
  sjekk(`«${f}» lagres i begge`, s.design.font_overskrift.familie === f && s.design.font_brodtekst.familie === f, [s.design.font_overskrift, s.design.font_brodtekst]);
}
await lagre({ nettside_finnes: '1', design_font: { familie: "'Playfair Display', serif" }, design_font_brodtekst: '"Inter", sans-serif' });
s = await settings();
sjekk('familie med reserve og anførselstegn → navnet i utvalget', s.design.font_overskrift.familie === 'Playfair Display' && s.design.font_brodtekst.familie === 'Inter', [s.design.font_overskrift, s.design.font_brodtekst]);
await lagre({ nettside_finnes: '1', design_font: { familie: 'Comic Sans MS' }, design_font_brodtekst: 'Arial' });
s = await settings();
sjekk('font utenfor utvalget = "" (temaets)', s.design.font_overskrift.familie === '' && s.design.font_brodtekst.familie === '', [s.design.font_overskrift, s.design.font_brodtekst]);
await lagre({ nettside_finnes: '1', design_font: { familie: 'Lora;}body{color:red' }, design_font_brodtekst: 'Lora</style>' });
s = await settings();
sjekk('CSS-brudd i familien = ""', s.design.font_overskrift.familie === '' && s.design.font_brodtekst.familie === '', [s.design.font_overskrift, s.design.font_brodtekst]);
await sett({ amendo_design_font_overskrift: { familie: "'Gammel Font', serif", url: '' }, amendo_design_font_brodtekst: 'Gammel Brød' });
await lagre({ nettside_finnes: '1', design_font: { familie: "'Gammel Font', serif" }, design_font_brodtekst: 'Gammel Brød' });
s = await settings();
sjekk('lagret familie utenfor utvalget beholdes når den sendes uendret (annen fane lagres)', s.design.font_overskrift.familie === "'Gammel Font', serif" && s.design.font_brodtekst.familie === 'Gammel Brød', [s.design.font_overskrift, s.design.font_brodtekst]);
await lagre({ nettside_finnes: '1', design_font: { familie: '' }, design_font_brodtekst: '' });
s = await settings();
sjekk('«Temaets font» = ""', s.design.font_overskrift.familie === '' && s.design.font_brodtekst.familie === '');
await lagre({ nettside_finnes: '1', design_font_brodtekst: 'Lora' });
await lagre({ nettside_finnes: '1' });
sjekk('brødtekstfont uten feltet i skjemaet: urørt', (await settings()).design.font_brodtekst.familie === 'Lora');

await lagre({ design_forsideflate: '#ABCDEF', design_hjorneradius: '12' });
s = await settings();
sjekk('forsideflate med små bokstaver, hjorneradius som tall', s.design.forsideflate === '#abcdef' && s.design.hjorneradius === 12, [s.design.forsideflate, s.design.hjorneradius]);
await lagre({ butikk_slagord: 'Slagord 1457' });
s = await settings();
sjekk('uten feltene: urørt', s.design.forsideflate === '#abcdef' && s.design.hjorneradius === 12);
for (const [inn, ut] of [['0', 0], [' 40 ', 40], ['41', null], ['-1', null], ['1.5', null], ['8px', null], ['abc', null], ['', null], ['7', 7]]) {
  await lagre({ design_hjorneradius: inn });
  const v = (await settings()).design.hjorneradius;
  sjekk(`hjorneradius «${inn}» → ${ut}`, v === ut, v);
}
for (const [inn, ut] of [['blue', ''], ['#fff', '#fff'], ['', ''], ['#gggggg', '']]) {
  await lagre({ design_forsideflate: inn });
  const v = (await settings()).design.forsideflate;
  sjekk(`forsideflate «${inn}» → «${ut}»`, v === ut, v);
}

// ── Admin ───────────────────────────────────────────────────────────────────
console.log('\nAdmin');
await sett({ amendo_design_primærfarge: null, amendo_design_sekundærfarge: null, amendo_design_font_overskrift: null, amendo_design_font_brodtekst: null, amendo_design_forsideflate: null, amendo_design_hjorneradius: null });
let html = await side();
sjekk('slagordet: nøytral plassholder, ikke «Nybakt hver morgen»', html.includes('name="butikk_slagord"') && /name="butikk_slagord"[^>]*placeholder="Kort setning om butikken"/.test(html) && !html.includes('Nybakt'));
const valg = navn => { const m = html.match(new RegExp('<select[^>]*name="' + navn.replace(/[[\]]/g, '\\$&') + '"[^>]*>([\\s\\S]*?)</select>')); return m ? [...m[1].matchAll(/<option value="([^"]*)"/g)].map(x => x[1]) : null; };
sjekk('overskriftsfont: nedtrekksliste med «Temaets font» og de 8 i rekkefølge', J(valg('design_font[familie]')) === J(['', ...FONTER]), valg('design_font[familie]'));
sjekk('brødtekstfont: samme liste', J(valg('design_font_brodtekst')) === J(['', ...FONTER]), valg('design_font_brodtekst'));
sjekk('feltet for Google-adressen er borte', !html.includes('name="design_font[url]"') && !html.includes('fonts.googleapis.com'));
sjekk('primær-/sekundærfarge: tekstfelt, tomme, ikke en fargevelger med navn (den kan ikke være tom)', /<input type="text" id="design_primaerfarge" name="design_primærfarge" value=""/.test(html) && /<input type="text" id="design_sekundaerfarge" name="design_sekundærfarge" value=""/.test(html) && !/type="color"[^>]*name="design_/.test(html));
sjekk('forsideflate og hjørneradius i Design', html.includes('name="design_forsideflate"') && /name="design_hjorneradius"[^>]*min="0" max="40"/.test(html) && html.indexOf('name="design_hjorneradius"') > html.indexOf('id="tab-design"') && html.indexOf('name="design_hjorneradius"') < html.indexOf('id="tab-kontakt"'));
sjekk('kortene Farger, Fonter og Forsiden og hjørner er merket «Bygges inn»', ['Farger', 'Fonter', 'Forsiden og hjørner'].every(t => new RegExp('<h2>' + t + ' <span class="amendo-bygg-merke"').test(html)), html.match(/<h2>[^<]{2,40} <span class="amendo-bygg-merke"/g));
await sett({ amendo_design_font_overskrift: { familie: "'Gammel Font', serif", url: '' }, amendo_design_font_brodtekst: 'Inter', amendo_design_primærfarge: '#e663a9', amendo_design_forsideflate: '#4a1d3f', amendo_design_hjorneradius: '12' });
html = await side();
sjekk('lagret font utenfor utvalget vises som eget valg, merket', /<option value="&#039;Gammel Font&#039;, serif" selected>&#039;Gammel Font&#039;, serif \(lagret, ikke i utvalget\)<\/option>/.test(html), html.match(/<option[^>]*Gammel[^<]*<\/option>/));
sjekk('brødtekstfonten valgt i lista', /<option value="Inter"\s+selected/.test(html));
sjekk('lagrede verdier i feltene', /name="design_primærfarge" value="#e663a9"/.test(html) && /name="design_forsideflate" value="#4a1d3f"/.test(html) && /name="design_hjorneradius" value="12"/.test(html));

// ── Bygget ──────────────────────────────────────────────────────────────────
console.log('\nBygget: alle designfeltene');
await nullstill();
const HOOK = 'https://api.vercel.com/v1/integrations/deploy/prj_test1457/hemmelig-1457';
r = await api('PUT', { url: HOOK });
sjekk('deploy hook satt', r.status === 200 && r.data.satt === true, r);
for (const [opt, verdi, felt] of [
  ['amendo_design_primærfarge', '#e663a9', 'design.primærfarge'],
  ['amendo_design_sekundærfarge', '#4a1d3f', 'design.sekundærfarge'],
  ['amendo_design_font_brodtekst', 'Poppins', 'design.font_brodtekst'],
  ['amendo_design_forsideflate', '#ffeeee', 'design.forsideflate'],
  ['amendo_design_hjorneradius', '12', 'design.hjorneradius'],
  ['amendo_design_font_overskrift', { familie: 'Lora', url: '' }, 'design.font_overskrift'],
  ['amendo_design_tema', 'retail', 'design.tema'],
  ['amendo_design_farger', { bg: '#ffffff' }, 'design.farger'],
]) {
  await bygg({ nullstill: true });
  await sett({ [opt]: verdi });
  const b = await bygg();
  sjekk(`${felt} endret: jobb med «${felt}»`, b.om !== null && J(b.status.venter) === J([felt]), b.status.venter);
}
await bygg({ nullstill: true });
await lagre({ nettside_finnes: '1', design_primærfarge: '#e663a9', design_sekundærfarge: '#4a1d3f', design_font: { familie: 'Lora' }, design_font_brodtekst: 'Poppins', design_forsideflate: '#ffeeee', design_hjorneradius: '12' });
let b = await bygg();
sjekk('hele Design-fanen lagret uten endring: ingen jobb', b.om === null && b.status.venter.length === 0, b.status.venter);
await lagre({ design_hjorneradius: ' 12 ' });
b = await bygg();
sjekk('hjorneradius « 12 » etter 12: samme verdi, ingen jobb', b.om === null, b.status.venter);
await lagre({ nettside_finnes: '1', design_primærfarge: '#000000', design_font_brodtekst: 'Inter', design_hjorneradius: '0' });
b = await bygg();
sjekk('lagret fra admin: én jobb med de tre feltene', b.om !== null && b.om <= 120 && J([...b.status.venter].sort()) === J(['design.font_brodtekst', 'design.hjorneradius', 'design.primærfarge']), [b.om, b.status.venter]);
b = await bygg({ kode: 201, kjor: true });
sjekk('jobben: ett POST, feltene i siste bygg', b.kall.length === 1 && b.status.sist?.status === 'startet' && J([...b.status.sist.felter].sort()) === J(['design.font_brodtekst', 'design.hjorneradius', 'design.primærfarge']), [b.kall.length, b.status.sist]);
await sett({ amendo_design_primærfarge: null, amendo_design_sekundærfarge: null, amendo_design_forsideflate: null, amendo_design_hjorneradius: null });
await bygg({ nullstill: true });
await lagre({ design_primærfarge: '', design_sekundærfarge: '', design_forsideflate: '', design_hjorneradius: '' });
b = await bygg();
sjekk('aldri lagret → lagret tom: nettsiden får det samme, ingen jobb', b.om === null && b.status.venter.length === 0, b.status.venter);
await bygg({ nullstill: true });
await lagre({ butikk_slagord: 'Annet slagord 1457' });
b = await bygg();
sjekk('slagordet (ikke design): ingen jobb', b.om === null);
await api('PUT', { url: null });
await bygg({ nullstill: true });

// ── 1.4.58: utseende og kategorirad i menyen ─────────────────────────────
console.log('\n1.4.58: design.utseende og design.kategorirad_i_meny');
await sett({ amendo_design_utseende: null, amendo_design_kategorirad_i_meny: null });
s = await settings();
sjekk('aldri lagret: utseende "" og kategorirad_i_meny null (= malen bruker konfigen)', s.design.utseende === '' && s.design.kategorirad_i_meny === null, [s.design.utseende, s.design.kategorirad_i_meny]);
sjekk('de to står sist i design, etter hjorneradius', J(Object.keys(s.design).slice(-3)) === J(['hjorneradius', 'utseende', 'kategorirad_i_meny']), Object.keys(s.design));
for (const [inn, ut] of [['moderne', 'moderne'], ['klassisk', 'klassisk'], ['emmk', ''], ['Moderne', ''], ['<b>', ''], ['', '']]) {
  await lagre({ design_utseende: 'klassisk' });
  await lagre({ design_utseende: inn });
  const v = (await settings()).design.utseende;
  sjekk(`utseende «${inn}» → «${ut}»`, v === ut, v);
}
for (const [inn, ut] of [['1', true], ['0', false], ['', null], ['ja', null], ['2', null]]) {
  await lagre({ design_kategorirad_i_meny: '1' });
  await lagre({ design_kategorirad_i_meny: inn });
  const v = (await settings()).design.kategorirad_i_meny;
  sjekk(`kategorirad_i_meny «${inn}» → ${ut}`, v === ut, v);
}
await lagre({ design_utseende: 'klassisk', design_kategorirad_i_meny: '0' });
await lagre({ butikk_slagord: 'Slagord 1458' });
s = await settings();
sjekk('lagring uten feltene: urørt (klassisk, false)', s.design.utseende === 'klassisk' && s.design.kategorirad_i_meny === false, [s.design.utseende, s.design.kategorirad_i_meny]);

html = await side();
const valgt = navn => { const m = html.match(new RegExp('<select[^>]*name="' + navn + '"[^>]*>([\\s\\S]*?)</select>')); return m ? [...m[1].matchAll(/<option value="([^"]*)"\s*(selected)?/g)].map(x => x[1] + (x[2] ? '*' : '')) : null; };
sjekk('admin: kortet «Utseende og meny» i Design, merket «Bygges inn»', /<div class="amendo-card" id="nettside-retail">\s*<h2>Utseende og meny <span class="amendo-bygg-merke"/.test(html) && html.indexOf('id="nettside-retail"') > html.indexOf('id="tab-design"') && html.indexOf('id="nettside-retail"') < html.indexOf('id="tab-kontakt"'));
sjekk('Utseende: Som i dag / Moderne / Klassisk, klassisk valgt', J(valgt('design_utseende')) === J(['', 'moderne', 'klassisk*']), valgt('design_utseende'));
sjekk('Kategorirad: Som i dag / På / Av, Av valgt (false er ikke «Som i dag»)', J(valgt('design_kategorirad_i_meny')) === J(['', '1', '0*']), valgt('design_kategorirad_i_meny'));
await sett({ amendo_design_utseende: null, amendo_design_kategorirad_i_meny: null });
html = await side();
sjekk('aldri lagret: «Som i dag» valgt i begge', J(valgt('design_utseende')) === J(['*', 'moderne', 'klassisk']) && J(valgt('design_kategorirad_i_meny')) === J(['*', '1', '0']), [valgt('design_utseende'), valgt('design_kategorirad_i_meny')]);
await lagre({ design_kategorirad_i_meny: '1' });
html = await side();
sjekk('true: «På» valgt', J(valgt('design_kategorirad_i_meny')) === J(['', '1*', '0']), valgt('design_kategorirad_i_meny'));

await sett({ amendo_design_utseende: null, amendo_design_kategorirad_i_meny: null });
r = await api('PUT', { url: HOOK });
for (const [post, felt] of [[{ design_utseende: 'moderne' }, 'design.utseende'], [{ design_kategorirad_i_meny: '0' }, 'design.kategorirad_i_meny']]) {
  await bygg({ nullstill: true });
  await lagre(post);
  const b2 = await bygg();
  sjekk(`${felt} endret: jobb med «${felt}»`, b2.om !== null && J(b2.status.venter) === J([felt]), b2.status.venter);
}
await bygg({ nullstill: true });
await lagre({ design_utseende: 'moderne', design_kategorirad_i_meny: '0' });
b = await bygg();
sjekk('samme verdier igjen: ingen jobb', b.om === null && b.status.venter.length === 0, b.status.venter);
await sett({ amendo_design_utseende: null, amendo_design_kategorirad_i_meny: null });
await bygg({ nullstill: true });
await lagre({ design_utseende: '', design_kategorirad_i_meny: '' });
b = await bygg();
sjekk('aldri lagret → lagret tom: ingen jobb', b.om === null && b.status.venter.length === 0, b.status.venter);
await api('PUT', { url: null });
await bygg({ nullstill: true });

// ── Åpen dag uten klokkeslett ───────────────────────────────────────────────
console.log('\nAvdelinger: åpen dag må ha klokkeslett');
const DAGER = ['mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag'];
const tider = (endre = {}) => Object.fromEntries(DAGER.map(d => [d, endre[d] ?? { åpen: 'on', fra: '09:00', til: '17:00' }]));
const avd = (navn, endre) => ({ navn, adresse: 'Gata 1', telefon: '', bilde: '', åpningstider: tider(endre), henting_aktiv: 'on', prosesseringstid: '', cutoff: '10:00', tidsluke: '60', maks_per_tidsluke: '10' });
await sett({ amendo_avdelinger: [{ navn: 'Fra før', åpningstider: {} }] });
const forSlagord = (await settings()).butikk.slagord;
const avdNavn = async () => (await settings()).avdelinger.map(a => a.navn);

for (const [navn, endre, forventet] of [
  ['fra tom', { mandag: { åpen: 'on', fra: '', til: '17:00' } }, 'Sentrum:mandag'],
  ['til tom', { lørdag: { åpen: 'on', fra: '10:00', til: '' } }, 'Sentrum:lørdag'],
  ['begge mangler (feltene ikke sendt)', { søndag: { åpen: 'on' } }, 'Sentrum:søndag'],
  ['ugyldig klokkeslett 25:00', { tirsdag: { åpen: 'on', fra: '25:00', til: '17:00' } }, 'Sentrum:tirsdag'],
  ['tekst', { onsdag: { åpen: 'on', fra: 'ni', til: 'fem' } }, 'Sentrum:onsdag'],
]) {
  r = await lagre({ butikk_slagord: 'Skal ikke lagres 1457', avdelinger: [avd('Sentrum', endre)] });
  const til = decodeURIComponent(r.til || '');
  sjekk(`${navn}: avvist med avdeling og dag`, til.includes('uten_tid=' + forventet) && !til.includes('saved'), r.til);
  sjekk(`${navn}: INGENTING lagret (avdelinger og slagord)`, J(await avdNavn()) === J(['Fra før']) && (await settings()).butikk.slagord === forSlagord);
}
r = await lagre({ avdelinger: [avd('Nord', { mandag: { åpen: 'on', fra: '', til: '' }, fredag: { åpen: 'on', fra: '08:00', til: '' } }), avd('', { søndag: { åpen: 'on', fra: '', til: '' } })] });
sjekk('flere: alle i lista, avdeling uten navn = «Avdeling 2»', decodeURIComponent(r.til || '').includes('uten_tid=Nord:mandag,Nord:fredag,Avdeling 2:søndag'), r.til);
r = await lagre({ avdelinger: [avd('Sentrum', { mandag: { fra: '', til: '' }, søndag: { fra: '', til: '' } })] });
s = await settings();
sjekk('stengt dag uten klokkeslett: lagres', /saved/.test(r.til || '') && J(s.avdelinger.map(a => a.navn)) === J(['Sentrum']) && s.avdelinger[0].åpningstider.mandag.åpen === '0', [r.til, s.avdelinger[0]?.åpningstider?.mandag]);
r = await lagre({ avdelinger: [avd('Sentrum', { mandag: { åpen: 'on', fra: '07:30:00', til: '15:00' } })] });
s = await settings();
sjekk('gyldige tider (også med sekunder): lagres', /saved/.test(r.til || '') && s.avdelinger[0].åpningstider.mandag.fra === '07:30:00', r.til);
r = await lagre({ butikk_slagord: 'Lagret 1457', amendo_endret: { avdelinger: '0' }, avdelinger: [avd('Sentrum', { mandag: { åpen: 'on', fra: '', til: '' } })] });
s = await settings();
sjekk('avdelingene ikke endret (flagget 0): en gammel åpen dag uten tid stopper ikke en annen fane', /saved/.test(r.til || '') && s.butikk.slagord === 'Lagret 1457' && s.avdelinger[0].åpningstider.mandag.fra === '07:30:00', [r.til, s.avdelinger[0].åpningstider.mandag]);
r = await lagre({ amendo_endret: { avdelinger: '1' }, avdelinger: [avd('Sentrum', { mandag: { åpen: 'on', fra: '', til: '' } })] });
sjekk('flagget 1: avvist', decodeURIComponent(r.til || '').includes('uten_tid=Sentrum:mandag'), r.til);
html = await side('&uten_tid=' + encodeURIComponent('Sentrum:mandag,Nord:fredag'));
sjekk('meldingen i admin etter avvist lagring', html.includes('Ikke lagret: en dag er merket åpen uten klokkeslett (Sentrum – mandag, Nord – fredag)'));
html = await side('&uten_tid=' + encodeURIComponent('<script>x</script>:mandag'));
sjekk('meldingen er escapet', !html.includes('<script>x</script>'));

// ── admin.js i jsdom ────────────────────────────────────────────────────────
console.log('\nadmin.js i jsdom');
// Lagret som PHP lagrer det: åpen = '1'/'0'.
await sett({ amendo_avdelinger: [{ navn: 'Sentrum', adresse: 'Gata 1', telefon: '1', åpningstider: Object.fromEntries(DAGER.map(d => [d, d === 'søndag' ? { åpen: '0', fra: '', til: '' } : { åpen: '1', fra: '09:00', til: '17:00' }])) }] });
const dom = new JSDOM(await side(), { url: 'http://localhost/wp-admin/admin.php?page=amendo-settings#design', runScripts: 'outside-only' });
const w = dom.window;
const feilJs = [];
w.addEventListener('error', e => feilJs.push(e.message));
w.confirm = () => true;
w.eval(readFileSync(JQUERY, 'utf8'));
w.eval('window.jQuery = jQuery.noConflict(true);');
w.eval(readFileSync(ADMIN_JS, 'utf8'));
await new Promise(res => w.jQuery(res));
const d = w.document;
const skjema = d.querySelector('#avdelinger-liste').closest('form');
const send = () => { const e = new w.Event('submit', { bubbles: true, cancelable: true }); skjema.dispatchEvent(e); return e.defaultPrevented; };
const rad = dag => [...d.querySelectorAll('#avdelinger-liste .åpningstider-rad')].find(x => x.querySelector(`input[name$="[${dag}][fra]"]`));
const endre = (el, v) => { el.value = v; el.dispatchEvent(new w.Event('input', { bubbles: true })); };

sjekk('jsdom: alt i orden → skjemaet sendes', send() === false && !d.querySelector('#amendo-uten-tid'));
sjekk('jsdom: stengt dag uten tid (søndag) stopper ikke', !rad('søndag').classList.contains('amendo-mangler-tid'));
endre(rad('mandag').querySelector('input[name$="[fra]"]'), '');
sjekk('jsdom: åpen mandag uten «fra» → stoppet', send() === true);
const melding = d.querySelector('#amendo-uten-tid');
sjekk('jsdom: melding med avdeling og dag i fanen Avdelinger, raden merket, fanen åpnet', !!melding && melding.textContent.includes('Sentrum – mandag') && melding.closest('#tab-avdelinger') && rad('mandag').classList.contains('amendo-mangler-tid') && d.querySelector('.amendo-tab[data-tab="avdelinger"]').classList.contains('active'), [melding?.textContent, d.querySelector('.amendo-tab.active')?.dataset.tab]);
sjekk('jsdom: feltet som mangler har fokus', d.activeElement === rad('mandag').querySelector('input[name$="[fra]"]'));
send();
sjekk('jsdom: ny sending gir én melding, ikke to', d.querySelectorAll('#amendo-uten-tid').length === 1);
endre(rad('mandag').querySelector('input[name$="[fra]"]'), '08:00');
sjekk('jsdom: tid fylt inn → meldingen og merket borte', !d.querySelector('#amendo-uten-tid') && !rad('mandag').classList.contains('amendo-mangler-tid'));
sjekk('jsdom: sendes igjen', send() === false);
endre(rad('fredag').querySelector('input[name$="[til]"]'), '');
const boks = rad('fredag').querySelector('input[type="checkbox"]');
boks.checked = false; boks.dispatchEvent(new w.Event('change', { bubbles: true }));
sjekk('jsdom: tom tid, men «Åpen» fjernet → sendes', send() === false);
d.querySelector('#legg-til-avdeling').click();
sjekk('jsdom: ny avdeling (med standardtider) stopper ikke', send() === false);
const ny = [...d.querySelectorAll('#avdelinger-liste .avdeling-kort')].at(-1);
endre(ny.querySelector('input[name$="[onsdag][til]"]'), '');
sjekk('jsdom: ny avdeling uten tid stoppes, «Avdeling 2»', send() === true && d.querySelector('#amendo-uten-tid').textContent.includes('Avdeling 2 – onsdag'), d.querySelector('#amendo-uten-tid')?.textContent);

const prim = d.querySelector('#design_primaerfarge');
const velger = prim.closest('.amendo-temafarge').querySelector('.amendo-fargevelger');
velger.value = '#112233'; velger.dispatchEvent(new w.Event('input', { bubbles: true }));
sjekk('jsdom: fargevelgeren skriver inn i tekstfeltet og prøven følger', prim.value === '#112233' && /17, 34, 51|#112233/.test(prim.closest('.amendo-temafarge').querySelector('.amendo-fargeprove').style.background), [prim.value, prim.closest('.amendo-temafarge').querySelector('.amendo-fargeprove').style.background]);
endre(prim, '');
sjekk('jsdom: tømt tekstfelt = ikke satt, prøven gjennomsiktig', prim.value === '' && /transparent/.test(prim.closest('.amendo-temafarge').querySelector('.amendo-fargeprove').style.background));
const bg = d.querySelector('[name="design_farger[bg]"]');
endre(bg, '#ABCDEF');
sjekk('jsdom: prøven følger også de 11 temafargene', /171, 205, 239|#abcdef/i.test(bg.closest('.amendo-temafarge').querySelector('.amendo-fargeprove').style.background));
sjekk('jsdom: ingen JS-feil', feilJs.length === 0, feilJs);
sjekk('admin.js bruker ikke $.trim (finnes ikke i jQuery 4)', !/\$\.trim\(/.test(readFileSync(ADMIN_JS, 'utf8')));

await nullstill();
await sett({ amendo_test_bygg_kode: null });
ferdig();
