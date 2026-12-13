import createPreset from 'conventional-changelog-conventionalcommits';

const SECTION_ORDER = ['New', 'Fixed', 'Changed'];

const preset = createPreset({
    types: [
        { type: 'feat', section: 'New' },
        { type: 'fix', section: 'Fixed' },
        { type: 'perf', section: 'Changed' },
        { type: 'refactor', section: 'Changed' },
        { type: 'sec', hidden: true },
        { type: 'docs', hidden: true },
        { type: 'chore', hidden: true },
        { type: 'ci', hidden: true },
        { type: 'build', hidden: true },
        { type: 'test', hidden: true },
    ],
});

preset.writer.commitGroupsSort = (a, b) =>
    SECTION_ORDER.indexOf(a.title) - SECTION_ORDER.indexOf(b.title);

export default preset;
