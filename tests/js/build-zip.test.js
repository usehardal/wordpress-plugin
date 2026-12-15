'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

test('zip validation ignores tests/ in the checkout path and still rejects development entries', t => {
	const root = path.resolve(__dirname, '../..');
	const dir = fs.mkdtempSync(path.join(root, 'tests/zip-'));
	t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
	for (const name of ['hardal-analytics.php', 'uninstall.php', 'readme.txt', 'LICENSE', 'scripts/build-zip.sh', 'assets', 'includes']) {
		fs.cpSync(path.join(root, name), path.join(dir, name), { recursive: true });
	}
	const build = () => execFileSync('bash', ['scripts/build-zip.sh'], { cwd: dir, env: { ...process.env, TMPDIR: dir }, stdio: 'pipe' });
	assert.match(build().toString(), /Wrote/);
	fs.mkdirSync(path.join(dir, 'assets/tests'));
	fs.writeFileSync(path.join(dir, 'assets/tests/dev.js'), '');
	assert.throws(build, /contains development files/);
});
