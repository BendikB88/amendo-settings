// 1.4.52: modulen «Henting og levering i e-post» — «Henting: …»/«Levering: …»
// og referansen øverst i e-postene og i PDF-fakturaen og pakkseddelen. Se
// includes/moduler/henteblokk.php.
//
// Ordrene og visningen i mu/v1452-test.php, modulene med /v1414-klargjor.
// ⚠ Moduler lastes når pluginen lastes: tilstanden settes i ett kall og
// sjekkes i det neste.
import { readFileSync } from 'fs';
import { resolve } from 'path';
import { REPO, get, sjekk, ferdig } from '../lib/felles.mjs';

const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const ordre = body => get('/amendo-test/v1/v1452-ordre', { laget: '2026-11-30T10:00:00', ...body });
const vis = id => get('/amendo-test/v1/v1452-vis', { id });
const send = (id, epost) => get('/amendo-test/v1/v1452-send', { id, epost });

const FIRE = ['new_order', 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order'];
const ANDRE = ['customer_invoice', 'cancelled_order', 'customer_refunded_order', 'failed_order'];
const linjer = b => (b?.linjer || []).map(([e, t]) => t === '' ? e : e + ': ' + t);
const p = (e, t) => `<p style="margin:0 0 6px;"><strong>${e}:</strong> ${t}</p>`;
const html = (...l) => '<div class="amendo-henteblokk" style="margin:0 0 24px;">' + l.join('') + '</div>';
const rad = (e, t) => `<tr class="amendo-henteblokk"><th>${e}:</th><td>${t}</td></tr>`;
const tomt = v => Object.values(v.epost).every(e => e.html === '' && e.tekst === '') && v.uten_epost === '' && v.pakkseddel === '' && v.faktura === '';

await get('/amendo-test/v1/setup');

// Som Aanerud-ordren 37922 (stedsnavnet byttet).
const HENTING = { _leveringstype: 'henting', _hentested: 'Sentrum', _hentedato: '2026-12-03', _hentetid: '10:00' };
const LINJE_H = 'Henting: torsdag 3. desember kl. 10:00, Sentrum';

// ── Modulen av ──────────────────────────────────────────────────────────────
console.log('Modulen av');
await klargjor({ moduler: [] });
const av = (await ordre({ meta: HENTING })).id;
let v = await vis(av);
sjekk('ingen blokk noe sted (e-postene, fakturaen, pakkseddelen)', v.blokk === 'MODUL_AV' && tomt(v), v);
let s = await send(av, 'customer_processing_order');
sjekk('den ekte «Behandler ordre» uten blokken', s.sendt.length === 1 && !s.sendt[0].html.includes('amendo-henteblokk') && !s.sendt[0].html.includes('3. desember'), s.sendt.map(x => x.emne));

await klargjor({ moduler: ['henteblokk'] });

// ── Henting ─────────────────────────────────────────────────────────────────
console.log('\nHenting');
const hent = (await ordre({ meta: HENTING })).id;
v = await vis(hent);
sjekk('«' + LINJE_H + '» (ukedag og måned på norsk)', JSON.stringify(linjer(v.blokk)) === JSON.stringify([LINJE_H]), linjer(v.blokk));
for (const id of FIRE) {
  sjekk(`${id}, HTML`, v.epost[id]?.html === html(p('Henting', 'torsdag 3. desember kl. 10:00, Sentrum')), v.epost[id]?.html);
  sjekk(`${id}, ren tekst`, v.epost[id]?.tekst === LINJE_H + '\n\n', v.epost[id]?.tekst);
}
sjekk('ikke i de andre e-postene (faktura-e-post, kansellert, refundert, feilet)', ANDRE.every(id => v.epost[id] && v.epost[id].html === '' && v.epost[id].tekst === ''), ANDRE.map(id => v.epost[id]?.html));
sjekk('ikke når kroken kalles uten e-postobjekt', v.uten_epost === '');
sjekk('PDF-fakturaen: raden i ordretabellen', v.faktura === rad('Henting', 'torsdag 3. desember kl. 10:00, Sentrum'), v.faktura);
sjekk('pakkseddelen: samme rad', v.pakkseddel === v.faktura, v.pakkseddel);

const hentRef = (await ordre({ meta: { ...HENTING, referanse: 'PO-77' } })).id;
v = await vis(hentRef);
sjekk('referansen på egen linje (HTML)', v.epost.new_order.html === html(p('Henting', 'torsdag 3. desember kl. 10:00, Sentrum'), p('Referanse', 'PO-77')), v.epost.new_order.html);
sjekk('… ren tekst', v.epost.customer_processing_order.tekst === LINJE_H + '\nReferanse: PO-77\n\n', v.epost.customer_processing_order.tekst);
sjekk('… PDF', v.faktura === rad('Henting', 'torsdag 3. desember kl. 10:00, Sentrum') + rad('Referanse', 'PO-77'), v.faktura);

// ── De ekte e-postene ───────────────────────────────────────────────────────
console.log('\nDe ekte e-postene (trigger(), fanget før wp_mail)');
// ⚠ «Ny ordre» sendes bare én gang per ordre (WooCommerce merker ordren), så
// hver e-post sendes nøyaktig én gang her.
const sendt = {};
for (const id of FIRE) {
  s = await send(hentRef, id);
  sendt[id] = s.sendt;
  const h = s.sendt[0]?.html || '';
  sjekk(`${id}: sendt med blokken`, s.sendt.length === 1 && h.includes('amendo-henteblokk') && h.includes('torsdag 3. desember kl. 10:00, Sentrum') && h.includes('PO-77'), [s.sendt.length, s.sendt[0]?.emne]);
}
const til = id => sendt[id]?.[0]?.til.join() || '';
sjekk('«Ny ordre» går til butikken, de andre til kunden', til('new_order') !== '' && til('new_order') !== 'henteblokk@example.com' && ['customer_processing_order', 'customer_completed_order', 'customer_on_hold_order'].every(id => til(id) === 'henteblokk@example.com'), FIRE.map(til));
const m = sendt.customer_processing_order?.[0]?.html || '';
sjekk('øverst: før ordretabellen (og kundens adresse)', m.indexOf('amendo-henteblokk') > 0 && m.indexOf('amendo-henteblokk') < m.indexOf('order_item') && m.indexOf('order_item') < m.lastIndexOf('henteblokk@example.com'), [m.indexOf('amendo-henteblokk'), m.indexOf('order_item')]);

// ── Levering ────────────────────────────────────────────────────────────────
console.log('\nLevering');
const LEV = { _leveringstype: 'levering', _hentedato: '2026-12-03', _hentetid: '10:00', adresse: 'Storgata 38', postnummer: '2004', pststed: 'Lillestrøm' };
const LINJE_L = 'Levering: torsdag 3. desember kl. 10:00, Storgata 38, 2004 Lillestrøm';
const lev = (await ordre({ meta: { ...LEV, referanse: 'Kantina 2. etg' }, shipping: { address_1: 'Annen vei 9', postcode: '0001', city: 'Bergen' } })).id;
v = await vis(lev);
sjekk('«' + LINJE_L + '» + referansen (adresse/postnummer/pststed foran shipping)', JSON.stringify(linjer(v.blokk)) === JSON.stringify([LINJE_L, 'Referanse: Kantina 2. etg']), linjer(v.blokk));
sjekk('HTML', v.epost.customer_completed_order.html === html(p('Levering', 'torsdag 3. desember kl. 10:00, Storgata 38, 2004 Lillestrøm'), p('Referanse', 'Kantina 2. etg')), v.epost.customer_completed_order.html);
sjekk('ren tekst', v.epost.new_order.tekst === LINJE_L + '\nReferanse: Kantina 2. etg\n\n', v.epost.new_order.tekst);
sjekk('PDF-fakturaen og pakkseddelen', v.faktura === rad('Levering', 'torsdag 3. desember kl. 10:00, Storgata 38, 2004 Lillestrøm') + rad('Referanse', 'Kantina 2. etg') && v.pakkseddel === v.faktura, v.faktura);
s = await send(lev, 'customer_processing_order');
sjekk('den ekte «Behandler ordre» med adressen', (s.sendt[0]?.html || '').includes('Storgata 38, 2004 Lillestrøm'));

const levUtenRef = (await ordre({ meta: LEV })).id;
v = await vis(levUtenRef);
sjekk('uten referanse: bare leveringslinjen', JSON.stringify(linjer(v.blokk)) === JSON.stringify([LINJE_L]) && v.epost.new_order.tekst === LINJE_L + '\n\n', linjer(v.blokk));

const nesteAar = (await ordre({ meta: { ...LEV, _hentedato: '2027-01-04' } })).id;
v = await vis(nesteAar);
sjekk('annet år enn ordren: årstallet med («mandag 4. januar 2027»)', linjer(v.blokk)[0] === 'Levering: mandag 4. januar 2027 kl. 10:00, Storgata 38, 2004 Lillestrøm', linjer(v.blokk));

const wolt = (await ordre({ meta: { _leveringstype: 'levering', _hentedato: '2026-12-24', _hentetid: '10:30', _hentested: 'Sentrum (Wolt-levering)', _ab_delivery_address: 'Torggata 5, 0181 Oslo' }, shipping: { address_1: 'Torggata 5', postcode: '0181', city: 'Oslo' } })).id;
v = await vis(wolt);
sjekk('Wolt: adressen fra _ab_delivery_address', JSON.stringify(linjer(v.blokk)) === JSON.stringify(['Levering: torsdag 24. desember kl. 10:30, Torggata 5, 0181 Oslo']), linjer(v.blokk));
const levShip = (await ordre({ meta: { _leveringstype: 'levering', _hentedato: '2026-12-03' }, shipping: { address_1: 'Kirkeveien 3', address_2: 'H0201', postcode: '0368', city: 'Oslo' } })).id;
v = await vis(levShip);
sjekk('uten adressefelt: shipping-adressen; uten tid: uten «kl.»', JSON.stringify(linjer(v.blokk)) === JSON.stringify(['Levering: torsdag 3. desember, Kirkeveien 3, H0201, 0368 Oslo']), linjer(v.blokk));
const levSted = (await ordre({ meta: { _leveringstype: 'levering', _hentedato: '2026-12-03', _hentested: 'Sentrum' } })).id;
v = await vis(levSted);
sjekk('uten adresse i det hele tatt: avdelingen', JSON.stringify(linjer(v.blokk)) === JSON.stringify(['Levering: torsdag 3. desember, Sentrum']), linjer(v.blokk));
const henteAdr = (await ordre({ meta: { ...HENTING, adresse: 'Storgata 1' }, shipping: { address_1: 'Annen vei 9' } })).id;
v = await vis(henteAdr);
sjekk('henting: hentestedet, aldri en adresse', JSON.stringify(linjer(v.blokk)) === JSON.stringify([LINJE_H]), linjer(v.blokk));

// ── Ordrer uten feltene ─────────────────────────────────────────────────────
console.log('\nOrdrer uten feltene');
const uten = (await ordre({ shipping: { address_1: 'Kirkeveien 3', city: 'Oslo' }, notat: 'Hei' })).id;
v = await vis(uten);
sjekk('ingen av feltene: ingen blokk i HTML, ren tekst eller PDF', v.blokk === null && tomt(v), v);
s = await send(uten, 'customer_processing_order');
sjekk('… heller ikke i den ekte e-posten', s.sendt.length === 1 && !s.sendt[0].html.includes('amendo-henteblokk'));
const gammel = (await ordre({ meta: { hentedato_stasjonen: '03/12/2026', adresse: 'Storgata 1', pststed: 'Oslo', referanse: 'PO-1' } })).id;
v = await vis(gammel);
sjekk('ordre fra den gamle kassen (adresse/pststed/referanse uten de nye feltene): som før', v.blokk === null && tomt(v), v.blokk);

// ── Bare det som finnes, og trygt ───────────────────────────────────────────
console.log('\nBare det som finnes');
const ugyldig = (await ordre({ meta: { _leveringstype: 'henting', _hentedato: '2026-02-31', _hentetid: '25:00', referanse: 'R1' } })).id;
v = await vis(ugyldig);
sjekk('ugyldig dato og tid: «Henting» alene og referansen', JSON.stringify(linjer(v.blokk)) === JSON.stringify(['Henting', 'Referanse: R1']) && v.epost.new_order.tekst === 'Henting\nReferanse: R1\n\n' && v.epost.new_order.html.includes('<strong>Henting</strong></p>') && v.faktura === rad('Leveringstype', 'Henting') + rad('Referanse', 'R1'), [linjer(v.blokk), v.epost.new_order.html, v.faktura]);
const bareTid = (await ordre({ meta: { _leveringstype: 'henting', _hentetid: '07:30' } })).id;
v = await vis(bareTid);
sjekk('bare tid: «Henting: kl. 07:30»', linjer(v.blokk)[0] === 'Henting: kl. 07:30', linjer(v.blokk));
const ukjentType = (await ordre({ meta: { _hentedato: '2026-12-03', _leveringstype: 'drone' } })).id;
v = await vis(ukjentType);
sjekk('ukjent leveringstype: «Henting/levering: …»', linjer(v.blokk)[0] === 'Henting/levering: torsdag 3. desember', linjer(v.blokk));
const ondt = (await ordre({ meta: { _leveringstype: 'henting', _hentedato: '2026-12-03', _hentested: 'Bakeri & Co <script>alert(1)</script>', referanse: 'a\r\nBcc: x@example.com' } })).id;
v = await vis(ondt);
const alt = JSON.stringify(v.epost) + v.pakkseddel + v.faktura;
sjekk('tagger fjernet, & escapet, ingen linjeskift i verdiene', !alt.includes('<script') && v.epost.new_order.html.includes('Bakeri &amp; Co') && v.epost.new_order.tekst === 'Henting: torsdag 3. desember, Bakeri & Co\nReferanse: a Bcc: x@example.com\n\n', v.epost.new_order.tekst);

// ── Sammen med modulen «Hentedato på ordrer» ────────────────────────────────
console.log('\nSammen med modulen henting');
await klargjor({ moduler: ['henting', 'henteblokk'] });
v = await vis(hent);
sjekk('de fire e-postene: blokken, ikke hentelinjen i tillegg', FIRE.every(id => v.epost[id].html.includes('amendo-henteblokk') && v.epost[id].linje === ''), FIRE.map(id => v.epost[id].linje));
sjekk('de andre e-postene: hentelinjen som før', v.epost.customer_invoice.linje.includes('Henting: Sentrum, torsdag 03.12 kl. 10:00') && v.epost.customer_invoice.html === '', v.epost.customer_invoice);
v = await vis(uten);
sjekk('ordre uten feltene: ingenting fra noen av dem', tomt(v) && Object.values(v.epost).every(e => e.linje === ''));
await klargjor({ moduler: ['henting'] });
v = await vis(hent);
sjekk('bare henting: hentelinjen i alle e-postene som før, ingen blokk', FIRE.every(id => v.epost[id].linje.includes('amendo-hentelinje') && v.epost[id].html === ''));

// ── Filtrene ────────────────────────────────────────────────────────────────
console.log('\nFilteret amendo_henteblokk_eposter');
await klargjor({ moduler: ['henteblokk'] });
const filt = (await ordre({ meta: HENTING, eposter: 'customer_invoice' })).id;
v = await vis(filt);
sjekk('customer_invoice lagt til: blokken også der', v.epost.customer_invoice.html.includes('amendo-henteblokk') && v.epost.cancelled_order.html === '');
await ordre({ eposter: '' });

// ── Kildekoden ──────────────────────────────────────────────────────────────
console.log('\nKildekoden');
const kode = readFileSync(resolve(REPO, 'includes/moduler/henteblokk.php'), 'utf8').replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
sjekk('ingen butikknavn', !/garcon|garçon|aanerud|årnes|emmk|helsebygget/i.test(kode), kode.match(/garcon|garçon|aanerud|årnes|emmk|helsebygget/i)?.[0]);
sjekk('ingen logging, ingen lagring', !/error_log|wc_get_logger|amendo_tellix_logg|update_option|update_meta_data|->save\(/.test(kode));
sjekk('ingen amendo_modul_aktiv (modulen finnes bare når den er på)', !/amendo_modul_aktiv/.test(kode));

ferdig();
