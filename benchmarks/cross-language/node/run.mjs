#!/usr/bin/env node
/**
 * Cross-language dispatch benchmark — find-my-way (Fastify router).
 *
 * find-my-way supports regex constraints in params: :id(^\d+$).
 * Run with node or bun:
 *   node run.mjs
 *   BENCH_LANG=bun bun run run.mjs
 */

import Router from 'find-my-way';

const lang = process.env.BENCH_LANG ?? 'node';

const router = Router({ defaultRoute: () => 0 });

for (let i = 0; i < 100; i++) {
    router.on('GET', `/static/route${i}`, () => i);
}

for (let i = 0; i < 100; i++) {
    router.on('GET', `/api/v1/resource${i}/:id(^\\d+$)`, () => i);
}

router.on('GET', '/teams/:team/projects/:project/issues/:issue(^\\d+$)', () => 999);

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
            const result = lookup(uris[i]);
            sink += result ? 1 : 0;
        }
    }

    const elapsed = Number(process.hrtime.bigint() - start);
    const ops = rounds * perRound;
    const ns = elapsed / ops;

    console.log(
        JSON.stringify({
            impl: 'find-my-way',
            lang,
            scenario,
            ns_per_op: Number(ns.toFixed(3)),
            ops_per_sec: Math.round(1e9 / ns),
            sink,
        }),
    );
}

bench('static_hit', staticUris, (uri) => router.find('GET', uri));
bench('dynamic_hit', dynamicUris, (uri) => router.find('GET', uri));
bench('miss', ['/nope/x/y'], (uri) => router.find('GET', uri));
