#!/usr/bin/env node
/**
 * Cross-language dispatch benchmark — Hono router (RegExpRouter).
 *
 * Hono supports regex constraints in params: :id{[0-9]+}.
 * Run with node or bun:
 *   node hono.mjs
 *   BENCH_LANG=bun bun run hono.mjs
 */

import { RegExpRouter } from 'hono/router/reg-exp-router';

const lang = process.env.BENCH_LANG ?? 'node';

const router = new RegExpRouter();

for (let i = 0; i < 100; i++) {
    router.add('GET', `/static/route${i}`, () => i);
}

for (let i = 0; i < 100; i++) {
    router.add('GET', `/api/v1/resource${i}/:id{[0-9]+}`, () => i);
}

router.add('GET', '/teams/:team/projects/:project/issues/:issue{[0-9]+}', () => 999);

const staticUris = [];
const dynamicUris = [];

for (let i = 0; i < 100; i++) {
    staticUris.push(`/static/route${i}`);
    dynamicUris.push(`/api/v1/resource${i}/${100000 + i}`);
}

function bench(scenario, uris, lookup) {
    for (let round = 0; round < 2; round++) {
        for (const uri of uris) {
            lookup(uri);
        }
    }

    const perRound = uris.length;
    const rounds = Math.max(1, Math.floor(2_000_000 / perRound));
    let sink = 0;

    const start = process.hrtime.bigint();

    for (let round = 0; round < rounds; round++) {
        for (let i = 0; i < perRound; i++) {
            if (lookup(uris[i])) {
                sink += 1;
            }
        }
    }

    const elapsed = Number(process.hrtime.bigint() - start);
    const ops = rounds * perRound;
    const ns = elapsed / ops;

    console.log(
        JSON.stringify({
            impl: 'hono (RegExpRouter)',
            lang,
            scenario,
            ns_per_op: Number(ns.toFixed(3)),
            ops_per_sec: Math.round(1e9 / ns),
            sink,
        }),
    );
}

bench('static_hit', staticUris, (uri) => router.match('GET', uri)[0].length > 0);
bench('dynamic_hit', dynamicUris, (uri) => router.match('GET', uri)[0].length > 0);
bench('miss', ['/nope/x/y'], (uri) => router.match('GET', uri)[0].length > 0);
