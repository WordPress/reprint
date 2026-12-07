import { execFileSync } from 'node:child_process';
import { readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

async function main() {
    const packagePath = new URL('../tests/e2e/package.json', import.meta.url);
    const applierPath = new URL('../packages/reprint-client/src/lib/target-runtime/class-playground-cli-applier.php', import.meta.url);
    const packages = ['@wp-playground/cli', '@php-wasm/node', '@php-wasm/universal'];
    const packageJson = JSON.parse(await readFile(packagePath, 'utf8'));
    const applier = await readFile(applierPath, 'utf8');
    const currentVersion = packageJson.dependencies['@wp-playground/cli'];
    const currentConstant = `private const CLI_VERSION = '${currentVersion}';`;
    if (!/^\d+\.\d+\.\d+$/.test(currentVersion) || !applier.includes(currentConstant) || packages.some((name) => packageJson.dependencies[name] !== currentVersion)) {
        throw new Error('The installed Playground packages and generated runtime must record the same exact version before updating.');
    }
    const latest = await readJson('https://registry.npmjs.org/@wp-playground%2fcli/latest');
    if (!/^\d+\.\d+\.\d+$/.test(latest.version) || packages.slice(1).some((name) => latest.dependencies?.[name] !== latest.version)) {
        throw new Error(`Playground CLI ${latest.version} must use matching @php-wasm/node and @php-wasm/universal releases.`);
    }
    const currentParts = currentVersion.split('.').map(Number);
    const difference = latest.version.split('.').map((part, index) => Number(part) - currentParts[index]).find((part) => part !== 0) ?? 0;

    // Resolving a new lockfile must not run package install scripts.
    if (difference > 0) {
        execFileSync('npm', ['install', '--package-lock-only', '--ignore-scripts', '--save-exact', '--no-audit', '--no-fund', '--no-update-notifier',
            ...packages.map((name) => `${name}@${latest.version}`)], {
            cwd: fileURLToPath(new URL('../tests/e2e/', import.meta.url)),
            stdio: 'inherit',
        });
        await writeFile(applierPath, applier.replace(currentConstant, `private const CLI_VERSION = '${latest.version}';`));
        console.log(`Playground packages and generated runtime: ${currentVersion} -> ${latest.version}`);
    }
}

async function readJson(url) {
    const response = await fetch(url);
    if (!response.ok) {
        throw new Error(`${url} returned HTTP ${response.status}.`);
    }
    return response.json();
}

main().catch((error) => {
    console.error(error.message);
    process.exitCode = 1;
});
