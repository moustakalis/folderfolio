import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { chunk, foldersByPath, isInDirectory, isLitter, planStructure } from '../../../assets/src/lib/structure';

describe('planStructure — the folders a dropped directory needs', () => {
    it('makes each directory that holds a file once, in the order met', () => {
        const plan = planStructure([
            '/Brand/Logos/primary.png',
            '/Brand/readme.pdf',
            '/Brand/Logos/mark.svg',
            '/Brand/Icons/Line/arrow.svg',
        ]);

        assert.deepEqual(plan.paths, ['Brand/Logos', 'Brand', 'Brand/Icons/Line']);
        assert.deepEqual(plan.place, [0, 1, 0, 2]);
    });

    // A file dropped beside the directory goes where a plain upload goes.
    it('leaves a loose file where a plain upload would go', () => {
        const plan = planStructure(['/cover.jpg', '', 'Brand/a.png']);

        assert.deepEqual(plan.paths, ['Brand']);
        assert.deepEqual(plan.place, [-1, -1, 0]);
    });

    it('leaves desktop litter behind, inside a directory only', () => {
        const plan = planStructure([
            '/Brand/.DS_Store',
            '/Brand/.git/HEAD',
            '/Brand/Thumbs.db',
            '/Brand/__MACOSX/a.png',
            '/Brand/DESKTOP.INI',
            '/.env',
            '/Brand/a.png',
        ]);

        assert.deepEqual(plan.place, [null, null, null, null, null, -1, 0]);
        assert.deepEqual(plan.paths, ['Brand'], 'no folder for anything left behind');
    });

    it('treats doubled and trailing separators as one', () => {
        const plan = planStructure(['//Brand//Logos/a.png', 'Brand/Logos/b.png']);

        assert.deepEqual(plan.paths, ['Brand/Logos']);
        assert.deepEqual(plan.place, [0, 0]);
    });

    // A newline would split one line of the bulk text into two folders.
    it('makes a newline in a directory name a space', () => {
        const plan = planStructure(['/Two\nLines/a.png']);

        assert.deepEqual(plan.paths, ['Two Lines']);
    });

    // Security audit, phase 4. No disk has a directory called `..`, but a
    // forged drop can say one: such a file is left behind, like any other
    // under a dot, and no path sent to the server has a `.` or `..` in it.
    // (The server would not climb either: there `..` is a name.)
    it('leaves behind a file whose path tries to climb', () => {
        const plan = planStructure([
            '/../up.png',
            '/../../Elsewhere/up.png',
            '/./dot.png',
            '/Ok/../mid.png',
            '/Ok/fine.png',
            '/Ok/.../dots.png',
        ]);

        assert.deepEqual(plan.paths, ['Ok']);
        assert.deepEqual(plan.place, [null, null, null, null, 0, null]);

        for (const path of plan.paths) {
            assert.ok(!path.split('/').some((segment) => segment === '.' || segment === '..'), path);
        }
    });

    // What a disk does allow in a directory's name stays one segment: the
    // server decides what the name becomes.
    it('keeps a hostile name as one segment of one line', () => {
        const names = ['C:\\Windows', '<img src=x onerror=alert(1)>', '%s %1$s $&', ' lead', 'tab\tname', '\u202Egnp.exe'];
        const plan = planStructure(names.map((name) => `/${name}/a.png`));

        assert.equal(plan.paths.length, names.length);

        for (const path of plan.paths) {
            assert.ok(!path.includes('/') && !path.includes('\n') && !path.includes('\r'), JSON.stringify(path));
        }
    });
});

describe('isInDirectory', () => {
    it('is true only for a file with a directory above it', () => {
        assert.equal(isInDirectory('/Brand/a.png'), true);
        assert.equal(isInDirectory('/a.png'), false);
        assert.equal(isInDirectory(''), false);
    });
});

describe('isLitter', () => {
    // A dotfile dropped on its own was chosen by name.
    it('is litter only inside a dropped directory', () => {
        assert.equal(isLitter('/Brand/.DS_Store'), true);
        assert.equal(isLitter('/Brand/__MACOSX/._a.jpg'), true);
        assert.equal(isLitter('/.DS_Store'), false);
        assert.equal(isLitter('/Brand/a.png'), false);
    });
});

describe('chunk', () => {
    it('splits into turns of the given size', () => {
        assert.deepEqual(chunk([1, 2, 3, 4, 5], 2), [[1, 2], [3, 4], [5]]);
        assert.deepEqual(chunk([], 500), []);
    });
});

// Security audit, D1. The bulk route skips a blank line, and PHP's trim()
// takes NUL for blank where JavaScript's does not. A path counted here and
// skipped there came back one row short, and every file after it landed one
// folder off.
describe('a forged directory the server would not count', () => {
    it('does not count a directory named NUL either', () => {
        const plan = planStructure(['\0/a.png', 'After/b.png', 'Later/c.png']);

        assert.deepEqual(plan.paths, ['After', 'Later']);
        // a has no directory left above it: it goes where a plain upload goes.
        assert.deepEqual(plan.place, [-1, 0, 1]);
    });

    it('counts NUL as blank beside whitespace, and inside a longer path', () => {
        const plan = planStructure([' \0\t/a.png', '\0\0/Deep/b.png', 'Brand/\0/c.png']);

        assert.deepEqual(plan.paths, ['Deep', 'Brand']);
        assert.deepEqual(plan.place, [-1, 0, 1]);
    });

    it('sends no line that PHP’s trim() would empty', () => {
        // trim()'s own list: space, tab, newline, carriage return, NUL, vertical tab.
        const blank = [' ', '\t', '\n', '\r', '\0', '\v', ' \0 ', '\0\v\t'];
        const plan = planStructure(blank.flatMap((name, at) => [`${name}/f${at}.png`, `Real${at}/${name}/g${at}.png`]));

        for (const path of plan.paths) {
            assert.notEqual(path.replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, ''), '', JSON.stringify(path));
        }

        assert.equal(plan.paths.length, blank.length);
    });
});

describe('foldersByPath — the rows read against the lines sent', () => {
    it('pairs a row with its path by position', () => {
        const ids = foldersByPath(['Brand', 'Brand/Logos'], [{ folder_id: 7 }, { folder_id: 9 }]);

        assert.deepEqual([...(ids ?? [])], [['Brand', 7], ['Brand/Logos', 9]]);
    });

    it('pairs nothing when the rows are one short', () => {
        // The line the server skipped was the first: by position, After would
        // be given Later's folder.
        assert.equal(foldersByPath(['Skipped', 'After', 'Later'], [{ folder_id: 7 }, { folder_id: 9 }]), null);
    });

    it('pairs nothing when there is a row too many, or no rows at all', () => {
        assert.equal(foldersByPath(['Brand'], [{ folder_id: 7 }, { folder_id: 9 }]), null);
        assert.equal(foldersByPath(['Brand'], undefined), null);
        assert.equal(foldersByPath(['Brand'], []), null);
    });

    it('leaves out a row that made no folder', () => {
        const ids = foldersByPath(['Brand', 'Other'], [{ folder_id: 7 }, {}]);

        assert.deepEqual([...(ids ?? [])], [['Brand', 7]]);
    });
});
