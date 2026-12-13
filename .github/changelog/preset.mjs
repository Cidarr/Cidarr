import createPreset from 'conventional-changelog-conventionalcommits';

const SECTION_ORDER = ['New', 'Fixed', 'Changed'];

const preset = createPreset({
    types: [
        { type: 'feat', section: 'New' },
        { type: 'fix', section: 'Fixed' },
        { type: 'perf', section: 'Changed' },
        { type: 'refactor', section: 'Changed' },
        { type: 'sec', effect: 'hidden' },
        { type: 'docs', effect: 'hidden' },
        { type: 'chore', effect: 'hidden' },
        { type: 'ci', effect: 'hidden' },
        { type: 'build', effect: 'hidden' },
        { type: 'test', effect: 'hidden' },
    ],
});

preset.writer.commitGroupsSort = (a, b) =>
    SECTION_ORDER.indexOf(a.title) - SECTION_ORDER.indexOf(b.title);

export default preset;
