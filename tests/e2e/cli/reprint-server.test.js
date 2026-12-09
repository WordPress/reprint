import { before, test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash, generateKeyPairSync } from 'node:crypto';
import { realpathSync, renameSync, writeFileSync, unlinkSync } from 'node:fs';
import { join, sep } from 'node:path';

const siteDirectory = process.env.REPRINT_CLI_TEST_PATH;
const php = process.env.E2E_WP_CLI_PHP_BINARY || 'php';
const wpCli = process.env.REPRINT_WP_CLI_PATH || '/tmp/wp-cli.phar';
let pluginDirectory;
let siteUrl;
const publicKey = generateKeyPairSync('rsa', {
    modulusLength: 3072,
    publicKeyEncoding: { type: 'spki', format: 'pem' },
    privateKeyEncoding: { type: 'pkcs8', format: 'pem' },
}).publicKey;
const publicKeyBody = publicKey.replace(/-----[^-]+-----|\s/g, '');
const keyId = createHash('sha256').update(Buffer.from(publicKeyBody, 'base64')).digest('hex').slice(0, 16);

before(() => {
    assert.ok(siteDirectory, 'Set REPRINT_CLI_TEST_PATH to a disposable single-site WordPress install. These tests convert it to multisite.');
    siteUrl = wp(['option', 'get', 'home']).stdout.trim();
    assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(new URL(siteUrl).hostname), 'Use a loopback-only test site.');
    assert.equal(wp(['eval', 'echo is_multisite() ? "yes" : "no";']).stdout, 'no');
    assert.equal(wp(['eval', 'echo get_current_user_id();']).stdout, '0', 'The commands must work without a logged-in user.');
    const state = JSON.parse(wp(['reprint', 'status', '--format=json']).stdout);
    assert.equal(state.required_scheme, 'key', 'Run with OpenSSL available.');
    assert.equal(state.has_public_keys_file, false);
    assert.equal(state.has_connection_token_file, false);
    assert.equal(state.has_connection_token, false);
    assert.deepEqual(JSON.parse(wp(['reprint', 'key', 'list', '--format=json']).stdout), []);
    pluginDirectory = realpathSync(wp(['eval', 'echo WordPress\\Reprint\\Server\\Plugin\\PLUGIN_DIR;']).stdout);
    assert.ok(pluginDirectory.startsWith(realpathSync(siteDirectory) + sep), 'Use a copied plugin bundle, not a symlink outside the disposable site.');
});

test('real registration enforces arguments and formats before mutation', () => {
    for (const args of [
        ['key', 'add'],
        ['token', 'set'],
        ['status', '--format=invalid'],
        ['key', 'list', '--format=invalid'],
        ['token', 'set', 'must-not-save', '--format=json'],
    ]) {
        const result = run(['reprint', ...args]);
        assert.equal(result.status, 1, result.stdout + result.stderr);
    }
    assert.equal(JSON.parse(wp(['reprint', 'status', '--format=json']).stdout).has_connection_token, false);
});

test('key enrollment prints a bare ID, lists only public metadata, and removes access', () => {
    assert.equal(wp(['reprint', 'key', 'add', publicKeyBody]).stdout, `${keyId}\n`);
    const duplicate = run(['reprint', 'key', 'add', publicKeyBody]);
    assert.equal(duplicate.status, 1);
    assert.equal(duplicate.stdout, '');
    assert.match(duplicate.stderr, /already enrolled/);
    const keys = JSON.parse(wp(['reprint', 'key', 'list', '--format=json']).stdout);
    assert.equal(keys.length, 1);
    assert.deepEqual(Object.keys(keys[0]), ['key_id', 'added_at']);
    assert.equal(keys[0].key_id, keyId);
    assert.ok(keys[0].added_at > 0);
    assert.match(wp(['reprint', 'key', 'list']).stdout, /UTC/);
    wp(['reprint', 'key', 'remove', keyId]);
    assert.equal(wp(['reprint', 'key', 'list', '--format=json']).stdout.trim(), '[]');
    assert.equal(run(['reprint', 'key', 'remove', keyId]).status, 1);
    assert.equal(wp(['reprint', 'key', 'add', '-'], publicKey).stdout, `${keyId}\n`);
    wp(['reprint', 'key', 'remove', keyId]);
});

test('tokens accept stdin, stay out of status, and generate clean output only after storage', () => {
    const token = 'cli-test-client-token';
    const set = wp(['reprint', 'token', 'set', '-'], `${token}\r\n`);
    assert.ok(!(set.stdout + set.stderr).includes(token));
    assert.match(wp(['reprint', 'token', 'set', token]).stdout, /already up to date/);
    const status = wp(['reprint', 'status', '--format=json']);
    assert.ok(!(status.stdout + status.stderr).includes(token));
    assert.equal(JSON.parse(status.stdout).has_connection_token, true);
    assert.equal(JSON.parse(status.stdout).is_configured, false);
    const hmac = run(['reprint', 'status', '--format=json'], '', ['-d', 'disable_functions=openssl_verify']);
    assert.equal(hmac.status, 0, hmac.stderr);
    assert.equal(JSON.parse(hmac.stdout).required_scheme, 'hmac');
    assert.equal(JSON.parse(hmac.stdout).is_configured, true);
    const generated = wp(['reprint', 'token', 'generate']);
    assert.match(generated.stdout, /^[a-f0-9]{64}\n$/);
    assert.equal(generated.stderr, '');
    assert.equal(
        wp(['eval', 'echo WordPress\\Reprint\\Server\\Plugin\\get_option_connection_token();']).stdout,
        generated.stdout.trim(),
    );
    wp(['reprint', 'token', 'remove']);
    assert.match(wp(['reprint', 'token', 'remove']).stdout, /already removed/);
});

test('invalid input fails without silently changing the stored token', () => {
    wp(['reprint', 'token', 'set', 'keep-this-test-token']);
    try {
        for (const token of ['', ' ', ' padded ', 'first\nsecond', 'first\tsecond', '<b>token</b>', 'encoded%41token']) {
            const result = run(['reprint', 'token', 'set', '-'], token);
            assert.equal(result.status, 1, result.stdout + result.stderr);
            assert.equal(result.stdout, '');
        }
        assert.equal(
            wp(['eval', 'echo WordPress\\Reprint\\Server\\Plugin\\get_option_connection_token();']).stdout,
            'keep-this-test-token',
        );
    } finally {
        wp(['reprint', 'token', 'remove']);
    }
});

test('file-managed credentials are listed but all matching writes are refused', () => {
    const keysFile = join(pluginDirectory, 'public-keys.php');
    const tokenFile = join(pluginDirectory, 'secret.php');
    writeFileSync(keysFile, `<?php return [${JSON.stringify(publicKeyBody)}];\n`);
    writeFileSync(tokenFile, '<?php return "file-managed-test-token";\n');
    try {
        const state = JSON.parse(wp(['reprint', 'status', '--format=json']).stdout);
        assert.equal(state.has_public_keys_file, true);
        assert.equal(state.has_connection_token_file, true);
        assert.equal(state.has_connection_token, true);
        assert.deepEqual(JSON.parse(wp(['reprint', 'key', 'list', '--format=json']).stdout), [{ key_id: keyId, added_at: 0 }]);
        assert.match(wp(['reprint', 'key', 'list']).stdout, /unknown/);
        for (const args of [
            ['key', 'add', publicKeyBody], ['key', 'remove', keyId],
            ['token', 'set', 'must-not-save'], ['token', 'generate'], ['token', 'remove'],
        ]) {
            const result = run(['reprint', ...args]);
            assert.equal(result.status, 1);
            assert.equal(result.stdout, '');
            assert.match(result.stderr, /(?:public-keys|secret)\.php/);
        }
        assert.equal(wp(['eval', 'echo WordPress\\Reprint\\Server\\Plugin\\get_option_connection_token();']).stdout, '');
    } finally {
        unlinkSync(keysFile);
        unlinkSync(tokenFile);
    }
});

test('an installation missing its runtime reports controlled errors rather than an empty key list', () => {
    const runtime = join(pluginDirectory, 'vendor');
    const temporarilyAbsentRuntime = join(pluginDirectory, 'vendor.cli-test-disabled');
    renameSync(runtime, temporarilyAbsentRuntime);
    try {
        const status = wp(['reprint', 'status', '--format=json']);
        assert.equal(JSON.parse(status.stdout).runtime_available, false);
        for (const args of [
            ['key', 'list', '--format=json'], ['key', 'add', publicKeyBody],
            ['key', 'remove', keyId], ['token', 'generate'],
        ]) {
            const result = run(['reprint', ...args]);
            assert.equal(result.status, 1, result.stderr);
            assert.equal(result.stdout, '');
            assert.match(result.stderr, /runtime is missing/);
        }
        wp(['reprint', 'token', 'set', 'runtime-independent-token']);
        wp(['reprint', 'token', 'remove']);
    } finally {
        renameSync(temporarilyAbsentRuntime, runtime);
    }
});

test('multisite commands manage the network value regardless of the selected site', () => {
    wp(['core', 'multisite-convert', '--title=Reprint CLI network', '--base=/']);
    const plugin = wp(['eval', 'echo plugin_basename(WordPress\\Reprint\\Server\\Plugin\\PLUGIN_FILE);']).stdout;
    wp(['plugin', 'activate', plugin, '--network']);
    wp(['site', 'create', '--slug=cli-second', '--title=Second site', '--porcelain']);
    const secondUrl = `${siteUrl}/cli-second/`;
    wp(['reprint', 'token', 'set', 'network-cli-token', `--url=${secondUrl}`]);
    assert.equal(wp(['eval', 'echo get_site_option("reprint_server_connection_token");']).stdout, 'network-cli-token');
    assert.equal(wp(['eval', 'echo get_option("reprint_server_connection_token", "absent");', `--url=${secondUrl}`]).stdout, 'absent');
    assert.equal(wp(['reprint', 'key', 'add', '-', `--url=${secondUrl}`], publicKey).stdout, `${keyId}\n`);
    assert.equal(JSON.parse(wp(['reprint', 'key', 'list', '--format=json']).stdout)[0].key_id, keyId);
    assert.equal(JSON.parse(wp(['reprint', 'status', '--format=json', `--url=${secondUrl}`]).stdout).api_url, `${secondUrl}?reprint-api`);
    wp(['reprint', 'key', 'remove', keyId]);
    wp(['reprint', 'token', 'remove']);
});

function run(args, input = '', phpOptions = []) {
    const result = spawnSync(php, [
        ...phpOptions, wpCli, `--path=${siteDirectory}`,
        ...(process.getuid?.() === 0 ? ['--allow-root'] : []), ...args,
    ], {
        input, encoding: 'utf8', timeout: 120000, env: { ...process.env, WP_CLI_CONFIG_PATH: '/dev/null' },
    });
    assert.ifError(result.error);
    return result;
}

function wp(args, input = '') {
    const result = run(args, input);
    assert.equal(result.status, 0, result.stdout + result.stderr);
    return result;
}
