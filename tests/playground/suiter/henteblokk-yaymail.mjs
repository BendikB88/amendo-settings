// 1.4.53: henteblokken i e-poster fra YayMail — mot den EKTE YayMail 4.4.8
// (gratis fra wordpress.org, lastet ned av kjor.mjs til eksterne/yaymail og
// sjekket mot SHA-256). YayMail kjører ikke
// woocommerce_email_before_order_table, så blokken kom ikke med. Se
// includes/moduler/henteblokk-yaymail.php.
//
// Ordrene fra mu/v1452-test.php, YayMail, sendingen og den midlertidige
// mu-pluginen (gjenskapt) fra mu/v1453-test.php, modulene med /v1414-klargjor.
// ⚠ Moduler og plugins lastes når WordPress lastes: tilstanden settes i ett
// kall og sjekkes i det neste.
import { get, sjekk, ferdig } from '../lib/felles.mjs';

const klargjor = body => get('/amendo-test/v1/v1414-klargjor', body);
const ordre = body => get('/amendo-test/v1/v1452-ordre', { laget: '2026-11-30T10:00:00', ...body });
const yay = body => get('/amendo-test/v1/v1453-yaymail', body);
const send = (id, epost, ganger = 1) => get('/amendo-test/v1/v1453-send', { id, epost, ganger });
// WooCommerce kjører e-posten gjennom CSS-inlineren, som skriver om stilene
// («margin:0;» → «margin: 0;»). Sammenlign stilene uten mellomrom rundt : og ;.
const normal = html => html.replace(/style="([^"]*)"/g, (_, s) => 'style="' + s.replace(/\s*([:;])\s*/g, '$1').trim().replace(/;?$/, ';') + '"');
const blokk = html => (normal(html).match(/<div class="amendo-henteblokk"[^>]*>/g) || []).join(' | ');
const antall = html => (html.match(/class="amendo-henteblokk"/g) || []).length;
// Ved feil: hele blokken (eller blokkene) og alt rundt en kode som står som tekst.
const vis = html => {
  const blokker = html.match(/<div class="amendo-henteblokk"[\s\S]*?<\/div>/g) || [];
  const i = html.indexOf('[amendo_henteblokk');
  return { blokker, koden_som_tekst: i === -1 ? null : html.slice(Math.max(0, i - 300), i + 300) };
};
const somTekst = html => html.includes('[amendo_henteblokk');
const HENTING = { _leveringstype: 'henting', _hentested: 'Sentrum', _hentedato: '2026-12-03', _hentetid: '10:00', referanse: 'PO-77' };
const LINJE = 'torsdag 3. desember kl. 10:00, Sentrum';
// Ordrelinja står i YayMail sin ordretabell; blokken skal stå over den.
// Produktet heter «Brød» (mu/amendo-test.php); ø kan være kodet.
const varen = html => Math.max(...['Brød', 'Br&oslash;d', 'Br&#248;d', 'Br&#xf8;d'].map(t => html.indexOf(t)));
const over = html => { const b = html.indexOf('amendo-henteblokk'), t = varen(html); return b !== -1 && t !== -1 && b < t; };

await get('/amendo-test/v1/setup');
await klargjor({ moduler: ['henteblokk'] });
let r = await yay({ aktiv: true, mu: false });
sjekk('YayMail 4.4.8 aktivert (eksterne/yaymail)', r.aktiv === true, r);
const ALLE = { new_order: 'active', customer_processing_order: 'active', customer_completed_order: 'active', customer_on_hold_order: 'active', customer_invoice: 'active' };
r = await yay({ maler: ALLE });
sjekk('YayMail-malene finnes og er slått på', Object.values(r.maler || {}).every(m => m.id), r);
sjekk('malen for «Behandler ordre» har elementet «Order details»', (r.maler?.customer_processing_order?.typer || []).includes('order_details'), r.maler?.customer_processing_order);

const id = (await ordre({ meta: HENTING })).id;
const uten = (await ordre({ meta: {} })).id;

// ── Automatisk over ordretabellen ───────────────────────────────────────────
console.log('\nAutomatisk (malen uten koden)');
let s = await send(id, 'customer_processing_order');
let h = s.sendt[0]?.html || '';
sjekk('YayMail lager e-posten (ikke WooCommerce sin mal)', /yaymail/i.test(h), h.slice(0, 300));
sjekk('«Behandler ordre»: blokken nøyaktig én gang', antall(h) === 1, antall(h));
sjekk('… med henting og referansen på egen linje', h.includes('<strong>Henting:</strong> ' + LINJE) && h.includes('<strong>Referanse:</strong> PO-77'));
sjekk('… over ordretabellen', over(h), [h.indexOf('amendo-henteblokk'), varen(h)]);
sjekk('… med elementets sidemarg (satt inn foran «Order details»)', /class="amendo-henteblokk" style="margin:0;padding:\d+px \d+px 0 \d+px;"/.test(normal(h)), blokk(h));
for (const e of ['customer_completed_order', 'customer_on_hold_order']) {
  s = await send(id, e);
  sjekk(`«${e}»: én blokk over ordretabellen`, antall(s.sendt[0]?.html || '') === 1 && over(s.sendt[0].html), s.sendt.map(x => x.emne));
}
s = await send(id, 'new_order');
sjekk('«Ny ordre» til butikken: én blokk', s.sendt.length === 1 && antall(s.sendt[0].html) === 1, s.sendt.map(x => x.emne));
s = await send(id, 'customer_invoice');
sjekk('fakturae-posten (ikke i lista): ingen blokk', s.sendt.length === 1 && antall(s.sendt[0].html) === 0);
s = await send(uten, 'customer_processing_order');
sjekk('ordre uten feltene: ingen blokk', s.sendt.length === 1 && antall(s.sendt[0].html) === 0);
s = await send(id, 'customer_processing_order', 2);
sjekk('samme e-post to ganger i én forespørsel: én blokk i hver', s.sendt.length === 2 && s.sendt.every(x => antall(x.html) === 1), s.sendt.map(x => antall(x.html)));

// ── Koden [amendo_henteblokk] ───────────────────────────────────────────────
console.log('\nKoden [amendo_henteblokk]');
const koder = await get('/amendo-test/v1/v1453-yaymail-koder');
sjekk('YayMail kjenner koden for «Behandler ordre»', koder.navn?.includes('amendo_henteblokk'), koder.navn);
sjekk('i redigeringen (eksempelordre): et eksempel', (koder.eksempel || '').includes('class="amendo-henteblokk"') && koder.eksempel.includes('torsdag 3. desember kl. 10:00, Sentrum'), koder.eksempel);
const fakturaKoder = await get('/amendo-test/v1/v1453-yaymail-koder&epost=customer_invoice');
sjekk('fakturae-posten (utenfor lista): koden kjent (står aldri som tekst), men uten eksempel', fakturaKoder.navn?.includes('amendo_henteblokk') && fakturaKoder.eksempel === '', fakturaKoder);
r = await yay({ maler: { customer_processing_order: 'active' }, kode: 'topp' });
sjekk('koden satt i det første tekstelementet', !r.feil, r);
s = await send(id, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('med koden i malen: én blokk, der koden står (ikke i tillegg over tabellen)', antall(h) === 1 && /class="amendo-henteblokk" style="margin:0;"/.test(normal(h)) && !/style="margin:0;padding:/.test(normal(h)), blokk(h));
sjekk('… og koden står ikke igjen som tekst', !somTekst(h), vis(h));
s = await send(uten, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('koden i malen, ordre uten feltene: ingenting (heller ikke koden som tekst)', s.sendt.length === 1 && antall(h) === 0 && !somTekst(h), vis(h));
r = await yay({ maler: { customer_invoice: 'active' }, kode: 'topp' });
s = await send(id, 'customer_invoice');
h = s.sendt[0]?.html || '';
sjekk('koden i fakturae-posten (utenfor lista): ingenting, heller ikke koden som tekst', !r.feil && s.sendt.length === 1 && antall(h) === 0 && !somTekst(h), vis(h));
await yay({ maler: { customer_invoice: 'active' } });

// ── Hook-elementet (eldre maler) ────────────────────────────────────────────
console.log('\nYayMail sin krok woocommerce_email_before_order_table i malen');
r = await yay({ maler: { customer_processing_order: 'active' }, kode: 'hook' });
sjekk('kroken satt i det første tekstelementet', !r.feil, r);
s = await send(id, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('én blokk, fra kroken (ikke i tillegg over tabellen)', antall(h) === 1 && normal(h).includes('class="amendo-henteblokk" style="margin:0 0 24px;"') && !/style="margin:0;padding:/.test(normal(h)), blokk(h));

// ── Den midlertidige mu-pluginen ────────────────────────────────────────────
console.log('\nMed den midlertidige mu-pluginen (woocommerce_mail_content)');
await yay({ maler: { customer_processing_order: 'active' }, kode: null, mu: true });
s = await send(id, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('automatisk: fortsatt én blokk — mu-pluginen hopper over', antall(h) === 1 && !h.includes('data-kilde="mu"'), antall(h));
await yay({ maler: { customer_processing_order: 'active' }, kode: 'topp' });
s = await send(id, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('med koden: fortsatt én blokk', antall(h) === 1 && !h.includes('data-kilde="mu"'), antall(h));
await klargjor({ moduler: [] });
s = await send(id, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('modulen av: bare mu-pluginens (vår kode er borte, og koden står ikke igjen)', antall(h) === 1 && h.includes('data-kilde="mu"') && !somTekst(h), vis(h));

// Modulen av, uten mu-pluginen, koden fortsatt i malen: ingenting — aldri koden som tekst.
console.log('\nModulen av, koden i malen');
await yay({ maler: { customer_processing_order: 'active' }, kode: 'topp', mu: false });
const koderAv = await get('/amendo-test/v1/v1453-yaymail-koder');
sjekk('modulen av: YayMail kjenner fortsatt koden, uten eksempel', koderAv.navn?.includes('amendo_henteblokk') && koderAv.eksempel === '', koderAv);
s = await send(id, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('modulen av, ordre MED hentefelt: ingen blokk og ingen kode som tekst', s.sendt.length === 1 && antall(h) === 0 && !somTekst(h), vis(h));
s = await send(uten, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('modulen av, ordre uten hentefelt: ingenting', s.sendt.length === 1 && antall(h) === 0 && !somTekst(h), vis(h));
await klargjor({ moduler: ['henteblokk'] });
await yay({ maler: { customer_processing_order: 'active' }, kode: null, mu: false });

// ── YayMail-malen av, YayMail av ────────────────────────────────────────────
console.log('\nYayMail-malen av og YayMail av');
await yay({ maler: { customer_processing_order: 'inactive' } });
s = await send(id, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('YayMail-malen av (WooCommerce sin mal): én blokk fra kroken som før', antall(h) === 1 && normal(h).includes('style="margin:0 0 24px;"'), blokk(h));
await yay({ aktiv: false });
s = await send(id, 'customer_processing_order');
h = s.sendt[0]?.html || '';
sjekk('YayMail av: én blokk fra kroken som før (1.4.52)', antall(h) === 1 && over(h), antall(h));

ferdig();
