// 1.4.51: Lagre-knappene på B2B-siden. Kortene har egne skjemaer, så
// «Lagre innstillinger» sendte aldri bryterne, og en endring i ett kort gikk
// tapt uten beskjed når man lagret et annet. Nå tar «Lagre innstillinger» med
// bryterne som er endret (amendo_b2b_brytere[…], se
// includes/moduler/b2b-tellix-bedrifter.php), og admin.js viser «Du har
// ulagrede endringer» og spør før en knapp som ikke lagrer dem, sender.
// Rutene: mu/v1451-test.php (bryterne), mu/v1414-test.php (siden, lagringen),
// mu/v1429-test.php (B2B-tilstanden, kortets handling), Tellix-stubben.
//
// ⚠ Moduler lastes når pluginen lastes: tilstanden settes i ett kall og
// sjekkes i det neste.
import { readFileSync } from 'node:fs';
import { JSDOM, VirtualConsole } from 'jsdom';
import { B, ADMIN_JS, JQUERY, get, sjekk, ferdig } from '../lib/felles.mjs';

const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const opt = o => get('/amendo-test/v1/opt', o);
const lagre = post => get('/amendo-test/v1/v1414-lagre', { post });
const brytere = (sett = null) => get('/amendo-test/v1/v1451-brytere', sett ? { sett } : {});
const handling = post => get('/amendo-test/v1/v1429-handling', { post, rolle: 'admin', nonce: true });
const side = async () => (await fetch(B + '/amendo-test/v1/v1414-side&rolle=admin')).text();
const AV = { auto: 0, jobb: 0, epost: 0, passordlenker: 0 };

await get('/amendo-test/v1/setup');
await opt({ amendo_frontend_url: 'https://front.example.no', amendo_test_epost_fang: '1' });
await klargjor({ moduler: ['b2b'], tellix: '1', grupper: [{ id: 14, name: 'Bedriftskunder', discountPercent: 10 }],
  kundegrupper_ny: { 14: { gjelder: 'nettbutikk', b2b: 1, levering: 0 } }, kunder: [], helsebygget: null, store_groups: null,
  kundegrupper: null, sov: null, kast: null, api_feil: null, side: null, liste_slett: true, nullstill: true });

// ── Serveren: «Lagre innstillinger» med bryterne ───────────────────────────
console.log('\n«Lagre innstillinger» lagrer bryterne');
let b = await brytere(AV);
sjekk('utgangspunkt: alle av, jobben ikke planlagt', b.auto === '' && b.jobb === '' && b.epost === '' && b.passordlenker === '' && !b.planlagt, b);
await lagre({ amendo_b2b_brytere: { b2b_bryter_auto: '1', b2b_bryter_jobb: '1', b2b_bryter_epost: '1', b2b_passordlenker: '1' } });
b = await brytere();
sjekk('alle fire på etter «Lagre innstillinger»', b.auto === '1' && b.jobb === '1' && b.epost === '1' && b.passordlenker === '1', b);
sjekk('jobben slått på: planlagt, som med «Lagre» i kortet', b.planlagt === true, b);
await lagre({ amendo_b2b_brytere: { b2b_bryter_auto: '0' } });
b = await brytere();
sjekk('bare den sendte bryteren endres (auto av, de andre står)', b.auto === '' && b.jobb === '1' && b.epost === '1' && b.passordlenker === '1', b);
await lagre({ butikk_navn: 'Testbutikk' });
b = await brytere();
sjekk('uten amendo_b2b_brytere (eldre side, annen klient): ingenting endres', b.jobb === '1' && b.epost === '1' && b.passordlenker === '1' && b.auto === '', b);
await lagre({ amendo_b2b_brytere: { b2b_bryter_jobb: '0', b2b_passordlenker: '0' } });
b = await brytere();
sjekk('jobb av: ikke lenger planlagt; passordlenker av', b.jobb === '' && !b.planlagt && b.passordlenker === '' && b.epost === '1', b);
await lagre({ amendo_b2b_brytere: { b2b_bryter_epost: ['1'], b2b_bryter_auto: '1', ukjent_bryter: '1' } });
b = await brytere();
sjekk('ugyldig verdi ignoreres, ukjente navn lagres ikke', b.epost === '1' && b.auto === '1', b);
await lagre({ amendo_b2b_brytere: 'tekst' });
sjekk('amendo_b2b_brytere som tekst: ingenting', JSON.stringify(await brytere()) === JSON.stringify(b));
await brytere(AV);
await handling({ b2b_auto: 'lagre', b2b_bryter_auto: '1', b2b_bryter_jobb: '1', b2b_velkomst_emne: 'Velkommen' });
b = await brytere();
sjekk('«Lagre» i kortet som før: bryterne, jobben og velkomst-e-posten', b.auto === '1' && b.jobb === '1' && b.epost === '' && b.planlagt && b.velkomst?.emne === 'Velkommen', b);

// ── admin.js på den ekte siden ─────────────────────────────────────────────
console.log('\nadmin.js i jsdom (ekte B2B-side)');
await brytere({ auto: 0, jobb: 0, epost: 1, passordlenker: 0 });
const html = await side();
const vc = new VirtualConsole();
const jsfeil = [];
vc.on('jsdomError', e => { if (!/navigation|Not implemented/i.test(e.message)) jsfeil.push(e.message); });
const dom = new JSDOM(html, { url: 'http://localhost/wp-admin/admin.php?page=amendo-settings#b2b', runScripts: 'outside-only', virtualConsole: vc });
const w = dom.window, d = w.document;
w.eval(readFileSync(JQUERY, 'utf8'));
w.eval('window.jQuery = jQuery.noConflict(true);');
let spurt = [], svar = true;
w.confirm = m => { spurt.push(String(m)); return svar; };
w.eval(readFileSync(ADMIN_JS, 'utf8'));
await new Promise(r => w.jQuery(r));
let sendt = null;
// Etter admin.js: hva ble sendt, og stopp navigeringen (jsdom kan ikke).
w.addEventListener('submit', e => { sendt = { form: e.target, avbrutt: e.defaultPrevented }; e.preventDefault(); });
const vent = () => new Promise(r => setTimeout(r, 10));
const q = s => d.querySelector(s);
const endre = async (el, v) => { if (el.type === 'checkbox') el.checked = v; else el.value = v; el.dispatchEvent(new w.Event('input', { bubbles: true })); el.dispatchEvent(new w.Event('change', { bubbles: true })); await vent(); };
const klikk = async el => { spurt = []; sendt = null; el.click(); await vent(); return sendt; };
const merket = id => !!q('#' + id + ' > .b2b-ulagret');
const hovedknapp = [...d.querySelectorAll('.amendo-footer button[type=submit]')].find(k => /Lagre innstillinger/.test(k.textContent));
const kortLagre = id => q('#' + id + ' .b2b-lagre');
const kopier = () => [...d.querySelectorAll('.b2b-bryter-kopi')].map(i => i.name + '=' + i.value).sort();

sjekk('siden har kortene og knappene', !!q('#b2b-tellix-bedrifter') && !!q('#b2b-passordlenker') && !!q('#b2b-helse') && !!q('#b2b-kundegrupper') && !!hovedknapp && !!kortLagre('b2b-tellix-bedrifter') && !!kortLagre('b2b-passordlenker') && !!kortLagre('b2b-helse'),
  ['b2b-tellix-bedrifter', 'b2b-passordlenker', 'b2b-helse', 'b2b-kundegrupper'].map(id => [id, !!q('#' + id), !!kortLagre(id)]));
sjekk('Tellix-tilgang har .b2b-lagre (bare administrator ser den)', !!q('button.b2b-lagre[form="amendo-tellix-web"]'));
sjekk('Kundesjekk sin «Lagre» er ikke en kortknapp (egen plan)', !q('button.b2b-lagre[form="amendo-kundesjekk"]'));
sjekk('ingen «Du har ulagrede endringer» ved lasting', !d.querySelector('.b2b-ulagret'));

const auto = q('input[name="b2b_bryter_auto"]'), epost = q('input[name="b2b_bryter_epost"]'), pl = q('input[name="b2b_passordlenker"]');
const emne = q('input[name="b2b_velkomst_emne"]'), helse = q('input[name="b2b_helse_epost"]');
await endre(auto, true);
sjekk('bryter endret: «Du har ulagrede endringer» i Bedriftskunder fra Tellix, ikke i de andre', merket('b2b-tellix-bedrifter') && !merket('b2b-passordlenker') && !merket('b2b-helse') && q('#b2b-tellix-bedrifter > .b2b-ulagret')?.textContent === 'Du har ulagrede endringer');
await endre(auto, false);
sjekk('bryteren tilbake: merket borte', !merket('b2b-tellix-bedrifter'));
const sok = q('input[name="b2b_sok"]');
if (sok) await endre(sok, 'finnes ikke');
sjekk('søkefeltet i Aktive B2B-kunder merker ingenting', !d.querySelector('.b2b-ulagret'));

console.log('\n«Lagre innstillinger»');
await endre(auto, true);
await endre(epost, false);
let s = await klikk(hovedknapp);
sjekk('bare brytere endret: sendes uten spørsmål', s && !s.avbrutt && spurt.length === 0, [s?.avbrutt, spurt]);
sjekk('de to endrede bryterne følger med, ingen andre', JSON.stringify(kopier()) === JSON.stringify(['amendo_b2b_brytere[b2b_bryter_auto]=1', 'amendo_b2b_brytere[b2b_bryter_epost]=0']), kopier());
const fd = new w.FormData(s.form);
sjekk('… i hovedskjemaets data (med action og nonce)', fd.get('amendo_b2b_brytere[b2b_bryter_auto]') === '1' && fd.get('action') === 'amendo_save_settings' && !!fd.get('_wpnonce'));
// Det som ble sendt, rett til den ekte lagringen.
await lagre({ amendo_b2b_brytere: { b2b_bryter_auto: fd.get('amendo_b2b_brytere[b2b_bryter_auto]'), b2b_bryter_epost: fd.get('amendo_b2b_brytere[b2b_bryter_epost]') } });
b = await brytere();
sjekk('lagret på serveren: auto på, e-post av, resten urørt', b.auto === '1' && b.epost === '' && b.jobb === '' && b.passordlenker === '', b);
s = await klikk(hovedknapp);
sjekk('trykket to ganger: kopiene byttes ut, ikke doblet', kopier().length === 2, kopier());
await endre(emne, 'Ny tittel');
s = await klikk(hovedknapp);
sjekk('tekstfelt i kortet endret: spør, og nevner «Bedriftskunder fra Tellix»', spurt.length === 1 && /^Du har ulagrede endringer i «Bedriftskunder fra Tellix»/.test(spurt[0]), spurt);
svar = false;
s = await klikk(hovedknapp);
sjekk('Avbryt: sendes ikke', s && s.avbrutt === true, s?.avbrutt);
svar = true;

console.log('\n«Lagre» i et kort');
s = await klikk(kortLagre('b2b-tellix-bedrifter'));
sjekk('Lagre i Bedriftskunder (egne endringer): ingen spørsmål, eget skjema', spurt.length === 0 && s && !s.avbrutt && s.form.id === 'amendo-b2b-auto', [spurt, s?.form?.id]);
await endre(pl, true);
sjekk('Passordlenker merket', merket('b2b-passordlenker'));
s = await klikk(kortLagre('b2b-tellix-bedrifter'));
sjekk('Lagre i Bedriftskunder med endret Passordlenker: spør om «Passordlenker», ikke om eget kort', spurt.length === 1 && /«Passordlenker»/.test(spurt[0]) && !/Bedriftskunder fra Tellix/.test(spurt[0]), spurt);
s = await klikk(kortLagre('b2b-passordlenker'));
sjekk('Lagre i Passordlenker: spør om «Bedriftskunder fra Tellix»', spurt.length === 1 && /«Bedriftskunder fra Tellix»/.test(spurt[0]) && !/«Passordlenker»/.test(spurt[0]), spurt);
const torr = q('button[form="amendo-b2b-auto"][value="torrkjor"]');
s = await klikk(torr);
sjekk('Tørrkjør (lagrer ikke bryterne): spør om begge kortene', spurt.length === 1 && /Bedriftskunder fra Tellix/.test(spurt[0]) && /Passordlenker/.test(spurt[0]), spurt);
await endre(helse, 'drift@example.no');
const sjekkNaa = q('button[form="amendo-b2b-helse"][value="sjekk"]');
s = await klikk(sjekkNaa);
sjekk('«Sjekk nå» med endret mottaker: spør om «Helsesjekk»', spurt.length === 1 && /«Helsesjekk»/.test(spurt[0]), spurt);
s = await klikk(kortLagre('b2b-helse'));
sjekk('Lagre i Helsesjekk: ikke om Helsesjekk, men om de andre', spurt.length === 1 && !/«Helsesjekk»/.test(spurt[0]) && /Passordlenker/.test(spurt[0]), spurt);

console.log('\nKundegrupper (hovedskjemaet)');
const kg = q('#b2b-kundegrupper input[type=checkbox]');
await endre(kg, !kg.checked);
sjekk('Kundegrupper merket', merket('b2b-kundegrupper'));
s = await klikk(kortLagre('b2b-passordlenker'));
sjekk('Lagre i Passordlenker: spør også om «Kundegrupper»', spurt.length === 1 && /«Kundegrupper»/.test(spurt[0]), spurt);
s = await klikk(hovedknapp);
sjekk('«Lagre innstillinger»: lagrer Kundegrupper og bryterne, spør bare om tekstfeltene', spurt.length === 1 && !/Kundegrupper|Passordlenker/.test(spurt[0]) && /Bedriftskunder fra Tellix/.test(spurt[0]) && /Helsesjekk/.test(spurt[0]), spurt);
sjekk('… og Passordlenker-bryteren følger med', kopier().includes('amendo_b2b_brytere[b2b_passordlenker]=1'), kopier());
sjekk('ingen JavaScript-feil', jsfeil.length === 0, jsfeil);

// ── Kildekoden ──────────────────────────────────────────────────────────────
const kode = readFileSync(ADMIN_JS, 'utf8');
sjekk('admin.js bruker ikke $.trim (finnes ikke i jQuery 4)', !/\$\.trim\(/.test(kode));

// ── B2B av ──────────────────────────────────────────────────────────────────
console.log('\nB2B av');
await brytere(AV);
await klargjor({ moduler: [] });
await lagre({ amendo_b2b_brytere: { b2b_bryter_auto: '1', b2b_passordlenker: '1' } });
b = await brytere();
sjekk('B2B av: «Lagre innstillinger» lagrer ingen B2B-brytere', b.auto === '' && b.passordlenker === '', b);

await klargjor({ moduler: null, tellix: null, kundegrupper_ny: null, liste_slett: true });
await opt({ amendo_test_epost_fang: null, amendo_frontend_url: null });
ferdig();
