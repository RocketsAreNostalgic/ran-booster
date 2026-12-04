import { readFile, writeFile } from 'node:fs/promises';
import { parseArgs } from 'node:util';
import { extract } from './extract.mjs';

const { values: cli } = parseArgs({
	args: process.argv.slice(2),
	allowPositionals: false,
	strict: true,
	options: {
		ui: { type: 'string', default: 'node_modules/@wordpress/ui' },
		prefix: { type: 'string', default: 'wp-ui' },
		out: { type: 'string', default: 'wp-ui-static.css' },
		check: { type: 'boolean', default: false },
	},
});

const uiRoot = cli.ui;
const prefix = cli.prefix;
const out = cli.out;
const manifestOut = out.replace(/\.css$/, '.json');
const { css, manifest } = await extract({ uiRoot, prefix });
const json = `${JSON.stringify(manifest, null, '\t')}\n`;

if (cli.check) {
	for (const [path, expected] of [
		[out, css],
		[manifestOut, json],
	]) {
		if ((await readFile(path, 'utf8')) !== expected) {
			throw new Error(`Static UI output differs: ${path}`);
		}
	}
} else {
	await writeFile(out, css);
	await writeFile(manifestOut, json);
}
process.stdout.write(
	`Static UI styles: ${Buffer.byteLength(css)} bytes from @wordpress/ui ${manifest.source.version}, prefix ${prefix}\n`
);
