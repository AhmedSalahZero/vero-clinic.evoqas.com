// Runs the cases of saves-*.mjs and then asks: does every address that writes have one? Start from a fresh  bash e2e/reset.sh .
//   node e2e/saves.mjs                      everything
//   PARTS=desk,billing node e2e/saves.mjs   some areas        ONLY='bills' node e2e/saves.mjs   the addresses that match
import { check, done, only, routes } from './saves-core.mjs';
import { finish } from './kit.mjs';

for (const part of (process.env.PARTS || 'desk,billing,insurance,lab,accounts,people,settings,platform').split(',')) { console.log(`\n== ${part}`); await (await import(`./saves-${part}.mjs`)).default(); }
// the guard: an address nobody wrote a case for is a failure, not a silence
const LEFT = { 'PUT storage/{path}': 'the framework\'s own signed upload address for a local disk; no screen uses it (a request without the signature is refused below)' };
if (!process.env.PARTS) for (const r of routes) check(`${r}: has a case`, done.has(r) || LEFT[r], 'no case in e2e/saves-*.mjs');
for (const r of done) check(`${r}: still an address of the app`, routes.includes(r), 'not in route:list');
for (const [r, why] of Object.entries(LEFT)) console.log(`not covered: ${r} — ${why}`);
await finish();
