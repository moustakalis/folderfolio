/**
 * Add New from inside a folder — what the link has to say.
 *
 * On a post list the rail rewrites *Add New* so that the post it makes is
 * filed in the folder being viewed (Admin\PostFolders::fileNewPost). The
 * folder alone is not enough: opening that address is a GET, and a link on
 * another site could carry a folder just as well (security audit, G1). So
 * the link carries a nonce beside it, made for this person and this type by
 * Admin\PostFolders::nonceFor(), and the server files nothing without it.
 *
 * Its own parameter and its own nonce — never the REST nonce, which must not
 * be in an address.
 *
 * Pure, so the rule can be tested without a page (tests/js/rail/add-new.test.ts).
 */

/** Must match MediaLibraryFilter::QUERY_VAR. Repeated here to keep this file free of the DOM. */
const FOLDER_VAR = 'folderfolio_folder';

/** Must match Admin\PostFolders::NONCE_VAR. */
export const NEW_POST_NONCE_VAR = 'folderfolio_nonce';

/**
 * The address *Add New* should have while `folderId` is being viewed.
 *
 * A real folder and a nonce: both go in. Anything else — All, Unassigned, a
 * smart folder, or a person with no nonce because they cannot file — and
 * both come out, so a link never names a folder it cannot file into and
 * never keeps a nonce it has no use for.
 *
 * A link that is not `post-new.php` is returned as it came.
 */
export function addNewHref(href: string, base: string, folderId: number | null, nonce: string | null | undefined): string {
    const url = new URL(href, base);

    if (!url.pathname.endsWith('post-new.php')) {
        return href;
    }

    if (folderId !== null && folderId > 0 && typeof nonce === 'string' && nonce !== '') {
        url.searchParams.set(FOLDER_VAR, String(folderId));
        url.searchParams.set(NEW_POST_NONCE_VAR, nonce);
    } else {
        url.searchParams.delete(FOLDER_VAR);
        url.searchParams.delete(NEW_POST_NONCE_VAR);
    }

    return url.toString();
}
