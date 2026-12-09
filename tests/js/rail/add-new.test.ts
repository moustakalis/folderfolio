import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { addNewHref, NEW_POST_NONCE_VAR } from '../../../assets/src/lib/add-new';

// Security audit, G1. *Add New* inside a folder files the new post there, and
// the server asks for a nonce beside the folder: opening that address is a
// GET, and a link on another site could name a folder just as well.
const BASE = 'https://example.test/wp-admin/edit.php?post_type=page';
const ADD = 'https://example.test/wp-admin/post-new.php?post_type=page';

const params = (href: string) => new URL(href).searchParams;

describe('Add New from inside a folder — what the link carries', () => {
    it('carries the folder and the nonce together', () => {
        const href = addNewHref(ADD, BASE, 12, 'abc123');

        assert.equal(params(href).get('folderfolio_folder'), '12');
        assert.equal(params(href).get(NEW_POST_NONCE_VAR), 'abc123');
        assert.equal(params(href).get('post_type'), 'page');
    });

    it('never names a folder without the nonce that files into it', () => {
        for (const nonce of [null, undefined, '']) {
            const href = addNewHref(ADD, BASE, 12, nonce);

            assert.equal(params(href).has('folderfolio_folder'), false, String(nonce));
            assert.equal(params(href).has(NEW_POST_NONCE_VAR), false, String(nonce));
        }
    });

    it('drops both when the view is not a folder', () => {
        const inside = addNewHref(ADD, BASE, 12, 'abc123');

        for (const view of [null, 0, -1]) {
            const href = addNewHref(inside, BASE, view, 'abc123');

            assert.equal(params(href).has('folderfolio_folder'), false, String(view));
            assert.equal(params(href).has(NEW_POST_NONCE_VAR), false, String(view));
            assert.equal(params(href).get('post_type'), 'page');
        }
    });

    it('follows the folder from one to the next', () => {
        const href = addNewHref(addNewHref(ADD, BASE, 12, 'abc123'), BASE, 40, 'abc123');

        assert.deepEqual(params(href).getAll('folderfolio_folder'), ['40']);
        assert.deepEqual(params(href).getAll(NEW_POST_NONCE_VAR), ['abc123']);
    });

    it('reads a relative link against the page', () => {
        const href = addNewHref('post-new.php?post_type=page', BASE, 12, 'abc123');

        assert.equal(new URL(href).pathname, '/wp-admin/post-new.php');
        assert.equal(params(href).get('folderfolio_folder'), '12');
    });

    it('leaves a link that is not Add New as it came', () => {
        const other = 'https://example.test/wp-admin/edit.php?post_type=page&page=import';

        assert.equal(addNewHref(other, BASE, 12, 'abc123'), other);
    });

    it('is not the parameter core reads as a REST nonce', () => {
        assert.notEqual(NEW_POST_NONCE_VAR, '_wpnonce');
        assert.equal(params(addNewHref(ADD, BASE, 12, 'abc123')).has('_wpnonce'), false);
    });
});
