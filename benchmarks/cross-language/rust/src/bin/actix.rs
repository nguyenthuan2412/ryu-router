//! Cross-language dispatch benchmark — Rust side, actix-router.
//!
//! actix-router (the router used by actix-web) supports regex constraints in
//! path segments, e.g. "{id:\d+}", making it the Rust counterpart of
//! Ryra/FastRoute route syntax.

use std::hint::black_box;
use std::str::FromStr;
use std::time::Instant;

use actix_router::{Path, Router, Url};

fn bench(scenario: &str, uris: &[http::Uri], router: &Router<usize>) {
    let lookup = |uri: &http::Uri| -> bool {
        let mut path = Path::new(Url::new(uri.clone()));

        router.recognize(&mut path).is_some()
    };

    for _ in 0..2 {
        for uri in uris {
            black_box(lookup(uri));
        }
    }

    let per_round = uris.len() as u64;
    let rounds = (2_000_000u64 / per_round).max(1);
    let mut sink: u64 = 0;

    let start = Instant::now();

    for _ in 0..rounds {
        for uri in uris {
            if lookup(uri) {
                sink += 1;
            }
        }
    }

    let elapsed = start.elapsed().as_nanos() as f64;
    let ops = (rounds * per_round) as f64;
    let ns = elapsed / ops;

    println!(
        "{{\"impl\":\"actix-router\",\"lang\":\"rust\",\"scenario\":\"{}\",\"ns_per_op\":{:.3},\"ops_per_sec\":{:.0},\"sink\":{}}}",
        scenario,
        ns,
        1e9 / ns,
        black_box(sink),
    );
}

fn main() {
    let mut builder = Router::<usize>::build();

    for i in 0..100 {
        builder.path(format!("/static/route{}", i).as_str(), i);
    }

    for i in 0..100 {
        builder.path(format!("/api/v1/resource{}/{{id:\\d+}}", i).as_str(), i);
    }

    builder.path("/teams/{team}/projects/{project}/issues/{issue:\\d+}", 999);

    let router = builder.finish();

    let static_uris: Vec<http::Uri> = (0..100)
        .map(|i| http::Uri::from_str(&format!("/static/route{}", i)).unwrap())
        .collect();

    let dynamic_uris: Vec<http::Uri> = (0..100)
        .map(|i| {
            http::Uri::from_str(&format!("/api/v1/resource{}/{}", i, 100_000 + i)).unwrap()
        })
        .collect();

    let miss_uris = [http::Uri::from_static("/nope/x/y")];

    bench("static_hit", &static_uris, &router);
    bench("dynamic_hit", &dynamic_uris, &router);
    bench("miss", &miss_uris, &router);
}
