// 1.4.54: suiten `hovedside` med HPOS (ordrene i wc_orders), som på garcon.no.
// Se suiter/hovedside.mjs.
process.env.AMENDO_HPOS = '1';
await import('./hovedside.mjs');
