// Search states of the scraper patterns, as a pure function of a request index, so k6 and the
// dry run (dryrun.mjs) draw the same states. Imported by bench.k6.js and by Node.
//
// novel(n): a 2- or 3-facet combination of real values from the site's value lists
//   (states.mjs … facets). Index n is scattered by an affine permutation over all combinations,
//   so the indices 0 … total-1 give pairwise distinct states and neighbours look unrelated.
// empty(n): one real facet with an invented 12-character value: no hits, the cheapest attack.
//   Distinct for every n below 36^10.

function gcd(a, b) {
    return b === 0 ? a : gcd(b, a % b);
}

// Every 2- and 3-element subset of the facet names, in a fixed order.
function shapesOf(names) {
    const shapes = [];
    for (let i = 0; i < names.length; i++) {
        for (let j = i + 1; j < names.length; j++) {
            shapes.push([names[i], names[j]]);
            for (let k = j + 1; k < names.length; k++) {
                shapes.push([names[i], names[j], names[k]]);
            }
        }
    }
    return shapes;
}

export function scraperStates(facets) {
    const names = Object.keys(facets).filter((name) => facets[name].length > 0).sort();
    const shapes = shapesOf(names).map((shape) => ({
        shape,
        size: shape.reduce((product, name) => product * facets[name].length, 1),
    }));
    const total = shapes.reduce((sum, s) => sum + s.size, 0);

    // A multiplier coprime to the total makes n → (n·a + b) mod total a permutation.
    let a = 7919;
    while (gcd(a, total) !== 1) {
        a += 2;
    }
    const b = Math.floor(total / 3);

    function novel(n) {
        let m = (n * a + b) % total;
        const s = shapes.find((candidate) => {
            if (m < candidate.size) {
                return true;
            }
            m -= candidate.size;
            return false;
        });
        return s.shape.map((name) => {
            const values = facets[name];
            const value = values[m % values.length];
            m = Math.floor(m / values.length);
            return `${name}:${value}`;
        });
    }

    // 36^10 fits a double exactly; 1 000 003 is coprime to 36, so the map is a permutation.
    const space = 36 ** 10;
    function empty(n) {
        const value = ((n * 1000003 + 12345) % space).toString(36).padStart(10, '0');
        return [`subjects:x-${value}`];
    }

    return { novel, empty, total };
}

// The key the result cache would see for two states that differ only in filter order.
export function canonicalKey(filters) {
    return [...filters].sort().join('&');
}
