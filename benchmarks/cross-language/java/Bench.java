import org.springframework.http.server.PathContainer;
import org.springframework.web.util.pattern.PathPattern;
import org.springframework.web.util.pattern.PathPatternParser;

import java.util.ArrayList;
import java.util.List;
import java.util.Locale;

/**
 * Cross-language dispatch benchmark — Java side, Spring PathPattern.
 *
 * PathPattern supports regex constraints such as {id:\d+}. Spring has no
 * bundled multi-pattern index, so patterns are scanned linearly, like a Spring
 * MVC handler mapping would.
 */
public final class Bench {
    @FunctionalInterface
    interface Lookup {
        boolean matches(String uri);
    }

    static void bench(String impl, String scenario, String[] uris, Lookup lookup) {
        for (int warmup = 0; warmup < 2; warmup++) {
            for (String uri : uris) {
                lookup.matches(uri);
            }
        }

        // Time-budgeted: keeps the linear matcher bounded.
        long calibrationStart = System.nanoTime();
        for (String uri : uris) {
            lookup.matches(uri);
        }
        double oneRoundNs = Math.max(1.0, (double) (System.nanoTime() - calibrationStart));

        int rounds = (int) Math.max(1, Math.min(
            2_000_000.0 / uris.length,
            1_200_000_000.0 / oneRoundNs
        ));

        long sink = 0;
        long start = System.nanoTime();

        for (int round = 0; round < rounds; round++) {
            for (String uri : uris) {
                if (lookup.matches(uri)) {
                    sink++;
                }
            }
        }

        long elapsed = System.nanoTime() - start;
        double ops = (double) rounds * uris.length;
        double ns = elapsed / ops;

        System.out.printf(
            Locale.ROOT,
            "{\"impl\":\"%s\",\"lang\":\"java\",\"scenario\":\"%s\",\"ns_per_op\":%.3f,\"ops_per_sec\":%d,\"sink\":%d}%n",
            impl, scenario, ns, (long) (1e9 / ns), sink
        );
    }

    public static void main(String[] args) {
        String[] staticUris = new String[100];
        String[] dynamicUris = new String[100];

        for (int i = 0; i < 100; i++) {
            staticUris[i] = "/static/route" + i;
            dynamicUris[i] = "/api/v1/resource" + i + "/" + (100000 + i);
        }

        PathPatternParser parser = new PathPatternParser();
        List<PathPattern> patterns = new ArrayList<>();

        for (int i = 0; i < 100; i++) {
            patterns.add(parser.parse("/static/route" + i));
        }

        for (int i = 0; i < 100; i++) {
            patterns.add(parser.parse("/api/v1/resource" + i + "/{id:\\d+}"));
        }

        patterns.add(parser.parse("/teams/{team}/projects/{project}/issues/{issue:\\d+}"));

        Lookup spring = uri -> {
            PathContainer container = PathContainer.parsePath(uri);

            for (PathPattern pattern : patterns) {
                if (pattern.matches(container)) {
                    return true;
                }
            }

            return false;
        };

        bench("spring PathPattern", "static_hit", staticUris, spring);
        bench("spring PathPattern", "dynamic_hit", dynamicUris, spring);
        bench("spring PathPattern", "miss", new String[]{"/nope/x/y"}, spring);
    }
}
