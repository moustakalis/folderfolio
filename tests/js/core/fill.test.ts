import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { t } from '../../../assets/src/core/api';

// Security audit, P2. A sentence is filled with what a person typed — a
// folder's name — and a name is text, whatever is in it.
describe('filling a sentence — a value is text and nothing else', () => {
    it('does not read a value as part of the sentence', () => {
        // Filled one after another, the second value landed inside the first:
        // “Report Archive” moved into “%s”.
        assert.equal(
            t('none', '“%s” moved into “%s”.', 'Report %s', 'Archive'),
            '“Report %s” moved into “Archive”.'
        );
        assert.equal(t('none', '%s, %s and %s', '%s', '%s', 'c'), '%s, %s and c');
    });

    it('does not read a value as a replacement pattern', () => {
        // String.replace() with a string reads these; with a function it does not.
        assert.equal(t('none', '“%s” deleted.', 'Price $& list'), '“Price $& list” deleted.');
        assert.equal(t('none', '“%s” deleted.', "a $' b"), "“a $' b” deleted.");
        assert.equal(t('none', '“%s” deleted.', 'a $` b'), '“a $` b” deleted.');
        assert.equal(t('none', '“%s” deleted.', '$1 $$ $<n>'), '“$1 $$ $<n>” deleted.');
    });

    it('keeps the numbered form, and leaves a value alone there too', () => {
        assert.equal(t('none', '“%1$s” is %2$s in %3$s files.', 'Q %2$s $&', '12 MB', 40), '“Q %2$s $&” is 12 MB in 40 files.');
        assert.equal(t('none', '%2$s before %1$s', 'one', 'two'), 'two before one');
    });

    it('leaves a placeholder it has no value for, and ignores a value it has no place for', () => {
        assert.equal(t('none', '%s and %s', 'one'), 'one and %s');
        assert.equal(t('none', 'only %s', 'one', 'two'), 'only one');
        assert.equal(t('none', 'no place'), 'no place');
        assert.equal(t('none', '%s', 0), '0');
    });
});
