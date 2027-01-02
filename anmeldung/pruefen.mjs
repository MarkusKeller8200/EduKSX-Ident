// Tests der Anmeldeseite: alle von Zitadel und die eigenen aus neu/. Genau die Tests in abgeloeste-tests.txt
// müssen scheitern, weil sie das Verhalten ab Werk verlangen. Jeder andere Fehlschlag und jeder dieser Tests, der doch
// besteht, bricht ab.
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const ausgabe = '/tmp/tests.json';
spawnSync('node_modules/.bin/vitest', ['--run', '--reporter=json', `--outputFile=${ausgabe}`], {
    stdio: ['ignore', 'ignore', 'inherit'],
    env: { ...process.env, EDUKSX_ANSWER_MS: '500' },
});

const ergebnis = JSON.parse(readFileSync(ausgabe, 'utf8'));
const gescheitert = new Set();
let bestanden = 0;
for (const datei of ergebnis.testResults) {
    const name = datei.name.replace(/^.*\/apps\/login\//, '');
    if (datei.status === 'failed' && !datei.assertionResults.some((test) => test.status === 'failed')) {
        gescheitert.add(`${name} > (Datei lässt sich nicht laden)`);
    }
    for (const test of datei.assertionResults) {
        if (test.status === 'failed') {
            gescheitert.add([name, ...test.ancestorTitles, test.title].join(' > '));
        } else if (test.status === 'passed') {
            bestanden++;
        }
    }
}

const erwartet = new Set(
    readFileSync(new URL('abgeloeste-tests.txt', import.meta.url), 'utf8').split('\n').filter((zeile) => zeile && !zeile.startsWith('#')),
);
const neu = [...gescheitert].filter((test) => !erwartet.has(test));
const bestehtDoch = [...erwartet].filter((test) => !gescheitert.has(test));
neu.forEach((test) => console.error(`✗ gescheitert: ${test}`));
bestehtDoch.forEach((test) => console.error(`✗ besteht doch oder fehlt: ${test}`));
console.log(`${bestanden} bestanden, ${erwartet.size - bestehtDoch.length} abgelöst, ${neu.length + bestehtDoch.length} Fehler`);
process.exit(bestanden > 0 && neu.length + bestehtDoch.length === 0 ? 0 : 1);
