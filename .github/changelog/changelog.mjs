import { appendFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { ConventionalGitClient } from '@conventional-changelog/git-client';
import { ConventionalChangelog } from 'conventional-changelog';
import { Bumper } from 'conventional-recommended-bump';
import semver from 'semver';

const __dirname = dirname(fileURLToPath(import.meta.url));
const PRESET_PATH = resolve(__dirname, 'preset.mjs');
const TAG_PREFIX = 'v';
const INITIAL_VERSION = '3.0.0';
const CI = process.argv.includes('--ci');

async function setOutput(name, value) {
    const file = process.env.GITHUB_OUTPUT;
    const delimiter = `EOF_${Math.random().toString(36).slice(2)}`;
    const line = `${name}<<${delimiter}\n${value}\n${delimiter}\n`;
    if (file) {
        await appendFile(file, line);
    } else {
        process.stdout.write(line);
    }
}

async function firstSemverTag(gitClient) {
    for await (const tag of gitClient.getSemverTags({
        prefix: TAG_PREFIX,
        skipUnstable: true,
    })) {
        return tag;
    }

    return null;
}

const config = (await import(PRESET_PATH)).default;
const gitClient = new ConventionalGitClient(process.cwd());

const latestTag = await firstSemverTag(gitClient);
const oldVersion = latestTag ? latestTag.replace(/^v/, '') : null;

const { releaseType = 'patch' } = await new Bumper(gitClient)
    .config(config)
    .tag({ prefix: TAG_PREFIX, skipUnstable: true })
    .bump(config.whatBump);

const newVersion = oldVersion
    ? semver.inc(oldVersion, releaseType)
    : INITIAL_VERSION;
const newTag = `${TAG_PREFIX}${newVersion}`;

const generator = new ConventionalChangelog(gitClient)
    .config(config)
    .readRepository()
    .options({ releaseCount: 1 })
    .tags({ prefix: TAG_PREFIX, skipUnstable: true })
    .context({ version: newVersion, currentTag: newTag });

let raw = '';
for await (const chunk of generator.write()) {
    raw += chunk;
}

const cleanChangelog = raw.replace(/^##? \[?[\d.]+.*\n+/, '').trim();

console.log(`Old version: ${oldVersion ?? '(none)'}`);
console.log(`Release type: ${releaseType}`);
console.log(`New tag: ${newTag}`);
console.log('--- changelog ---');
console.log(cleanChangelog);
console.log('--- end changelog ---');

if (CI) {
    await setOutput('tag', newTag);
    await setOutput('previous_tag', latestTag ?? '');
    await setOutput('clean_changelog', cleanChangelog);
}
