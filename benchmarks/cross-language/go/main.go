//! Cross-language dispatch benchmark — Go side.
//!
//! chi supports regex constraints in path segments: {id:[0-9]+}.

package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"time"

	"github.com/go-chi/chi/v5"
)

type result struct {
	Impl     string  `json:"impl"`
	Lang     string  `json:"lang"`
	Scenario string  `json:"scenario"`
	NS       float64 `json:"ns_per_op"`
	OPS      int64   `json:"ops_per_sec"`
	Sink     int64   `json:"sink"`
}

func bench(scenario string, uris []string, lookup func(string) bool) {
	for w := 0; w < 2; w++ {
		for _, uri := range uris {
			lookup(uri)
		}
	}

	rounds := 2000000 / len(uris)
	if rounds < 1 {
		rounds = 1
	}

	var sink int64

	start := time.Now()

	for i := 0; i < rounds; i++ {
		for _, uri := range uris {
			if lookup(uri) {
				sink++
			}
		}
	}

	elapsed := float64(time.Since(start).Nanoseconds())
	ops := float64(rounds * len(uris))
	ns := elapsed / ops

	out, _ := json.Marshal(result{
		Impl:     "chi",
		Lang:     "go",
		Scenario: scenario,
		NS:       ns,
		OPS:      int64(1e9 / ns),
		Sink:     sink,
	})

	fmt.Println(string(out))
}

func main() {
	staticUris := make([]string, 100)
	dynamicUris := make([]string, 100)

	for i := 0; i < 100; i++ {
		staticUris[i] = fmt.Sprintf("/static/route%d", i)
		dynamicUris[i] = fmt.Sprintf("/api/v1/resource%d/%d", i, 100000+i)
	}

	router := chi.NewRouter()
	noop := func(http.ResponseWriter, *http.Request) {}

	for i := 0; i < 100; i++ {
		router.Get(fmt.Sprintf("/static/route%d", i), noop)
	}

	for i := 0; i < 100; i++ {
		router.Get(fmt.Sprintf("/api/v1/resource%d/{id:[0-9]+}", i), noop)
	}

	router.Get("/teams/{team}/projects/{project}/issues/{issue:[0-9]+}", noop)

	// Reuse one RouteContext and reset it, like chi's ServeHTTP does with its
	// context pool. Allocating a new context per lookup would measure Go's
	// allocator, not chi's matcher.
	rctx := chi.NewRouteContext()

	lookup := func(uri string) bool {
		rctx.Reset()

		return router.Match(rctx, http.MethodGet, uri)
	}

	bench("static_hit", staticUris, lookup)
	bench("dynamic_hit", dynamicUris, lookup)
	bench("miss", []string{"/nope/x/y"}, lookup)
}
