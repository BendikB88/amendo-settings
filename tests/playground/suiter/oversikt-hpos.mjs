// 1.4.54: suiten `oversikt` med HPOS (ordrene i wc_orders), som på garcon.no.
// Hele suiten kjøres; til slutt lages ordre i begge modusene og tallene
// sammenlignes. Se suiter/oversikt.mjs.
process.env.AMENDO_HPOS = '1';
await import('./oversikt.mjs');
