import { expect, test, type Page } from '@playwright/test';

import { createFolder, resetFolders } from './helpers/folders';

/**
 * The roles matrix, from each role's own chair.
 *
 * The integration suite holds `Capabilities` to the matrix; this is what each
 * role is actually shown. It was the part of the manual test (27 Sep) that
 * could not be run by hand from a browser signed in as the administrator, so
 * it runs here: the rig and Playground answer a request carrying the
 * `ff_e2e_as` cookie as that user (tests/e2e/rig/e2e-as.php).
 *
 * The default matrix (Settings::defaultRoles()): Administrator all six;
 * Editor all but Lock; Author Create, Assign files and Download; Contributor
 * Assign files; Subscriber nothing. Above it, rule 1: media folders need
 * `upload_files`, post folders need `edit_posts` — so a Contributor, who has
 * no `upload_files`, has no media folders whatever the matrix says.
 */

const ROLES = ['editor', 'author', 'contributor', 'subscriber'] as const;
type Role = (typeof ROLES)[number];

const login = (role: Role) => `ff-e2e-${role}`;

async function actAs(page: Page, role: Role | null): Promise<void> {
    const context = page.context();

    await context.clearCookies({ name: 'ff_e2e_as' });

    if (role) {
        await context.addCookies([
            { name: 'ff_e2e_as', value: login(role), url: new URL(page.url()).origin },
        ]);
    }
}

/** The four test users, made by the administrator if they are not there. */
async function ensureUsers(page: Page): Promise<void> {
    await page.evaluate(
        async (roles) => {
            for (const role of roles) {
                const username = `ff-e2e-${role}`;
                const found = await window.wp.apiFetch({ path: `/wp/v2/users?search=${username}&context=edit` });

                if (found.some((u: { username: string }) => u.username === username)) {
                    continue;
                }

                await window.wp.apiFetch({
                    path: '/wp/v2/users',
                    method: 'POST',
                    data: {
                        username,
                        email: `${username}@example.test`,
                        // Never typed anywhere: the user acts through the cookie.
                        password: crypto.randomUUID(),
                        roles: [role],
                    },
                });
            }
        },
        [...ROLES]
    );
}

/**
 * A REST call as whoever the page is acting as: its HTTP status.
 *
 * Through `page.request`, which shares the context's cookies, with a nonce
 * from core's own `rest-nonce` action — so the answer is for that user, on
 * any screen, including one with no `wp.apiFetch` on it (a Subscriber's).
 * `?rest_route=` works with or without pretty permalinks.
 */
async function status(page: Page, route: string, method = 'GET', data?: object): Promise<number> {
    const nonce = (await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
    const [path, query] = route.split('?');
    const url = `/?rest_route=${encodeURIComponent(path)}${query ? `&${query}` : ''}`;

    const response = await page.request.fetch(url, {
        method,
        headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
        data: data ? JSON.stringify(data) : undefined,
    });

    return response.status();
}

let folderId = 0;

test.describe('what each role is given', () => {
    test.beforeEach(async ({ page }) => {
        await page.goto('/wp-admin/upload.php?mode=grid');
        await page.locator('#folderfolio-rail').waitFor();
        await resetFolders(page);
        await ensureUsers(page);

        folderId = (await createFolder(page, 'Roles')).id;
        await createFolder(page, 'Inside', folderId);
    });

    test.afterEach(async ({ page }) => {
        await actAs(page, null);
        await page.goto('/wp-admin/upload.php?mode=grid');
        await page.locator('#folderfolio-rail').waitFor();
        await resetFolders(page);
    });

    /** Select Roles in the wide tree and open its ⋮. */
    async function openMenu(page: Page) {
        await page.locator('.folderfolio-tree .folderfolio-row', { hasText: 'Roles' }).locator('.folderfolio-row__name').click();
        await page.getByRole('button', { name: 'Folder actions' }).click();

        const menu = page.locator('.folderfolio-menu--row');
        await expect(menu).toBeVisible();

        return menu;
    }

    test('an Editor organises everything but locks', async ({ page }) => {
        await actAs(page, 'editor');
        await page.goto('/wp-admin/upload.php?mode=grid');
        await page.locator('.folderfolio-tree .folderfolio-row', { hasText: 'Roles' }).waitFor();

        await expect(page.locator('.folderfolio-rail__primary'), 'New folder').toBeVisible();

        const menu = await openMenu(page);

        await expect(menu.getByRole('menuitem', { name: 'Rename' })).toBeVisible();
        await expect(menu.getByRole('menuitem', { name: 'Delete' })).toBeVisible();
        await expect(menu.getByRole('menuitemcheckbox', { name: 'Pin' })).toBeVisible();
        await expect(menu.getByRole('menuitemcheckbox', { name: 'Star' })).toBeVisible();
        await expect(menu.getByRole('menuitemcheckbox', { name: 'Lock' }), 'hidden, not greyed').toHaveCount(0);

        // And the server agrees with the menu.
        expect(await status(page, `/folderfolio/v1/folders/${folderId}`, 'PATCH', { name: 'Roles 2' })).toBeLessThan(300);
        expect(await status(page, `/folderfolio/v1/folders/${folderId}/lock`, 'POST', { locked: true })).toBe(403);
    });

    test('an Author makes folders, files and downloads, and organises nothing', async ({ page }) => {
        await actAs(page, 'author');
        await page.goto('/wp-admin/upload.php?mode=grid');
        await page.locator('.folderfolio-tree .folderfolio-row', { hasText: 'Roles' }).waitFor();

        await expect(page.locator('.folderfolio-rail__primary'), 'New folder').toBeVisible();

        const menu = await openMenu(page);

        await expect(menu.getByRole('menuitemcheckbox', { name: 'Star' })).toBeVisible();
        await expect(menu.getByRole('menuitem', { name: 'Download as ZIP' })).toBeVisible();
        for (const hidden of ['Rename', 'Delete', 'Cut', 'Copy']) {
            await expect(menu.getByRole('menuitem', { name: hidden, exact: true }), hidden).toHaveCount(0);
        }
        await expect(menu.getByRole('menuitemcheckbox', { name: 'Pin' })).toHaveCount(0);
        await expect(menu.getByRole('menuitemcheckbox', { name: 'Lock' })).toHaveCount(0);

        expect(await status(page, '/folderfolio/v1/folders', 'POST', { name: 'Author made', parent_id: null, object_type: 'attachment' })).toBeLessThan(300);
        expect(await status(page, `/folderfolio/v1/folders/${folderId}`, 'PATCH', { name: 'Renamed' })).toBe(403);
        expect(await status(page, `/folderfolio/v1/folders/${folderId}?children=cascade`, 'DELETE')).toBe(403);
    });

    test('a Contributor has no media folders, and files posts it may edit', async ({ page }) => {
        await actAs(page, 'contributor');

        // Rule 1: no upload_files, no media library — core's own refusal.
        const media = await page.goto('/wp-admin/upload.php');
        expect(media?.status()).toBe(403);

        await page.goto('/wp-admin/edit.php');
        await page.locator('#folderfolio-rail').waitFor();

        // A post tree to see, but no creating in it.
        await expect(page.locator('.folderfolio-rail__primary')).toHaveCount(0);
        expect(await status(page, '/folderfolio/v1/folders?object_type=attachment')).toBe(403);
        expect(await status(page, '/folderfolio/v1/folders?object_type=post')).toBeLessThan(300);
        expect(await status(page, '/folderfolio/v1/folders', 'POST', { name: 'Nope', parent_id: null, object_type: 'post' })).toBe(403);
    });

    test('a Subscriber is given nothing', async ({ page }) => {
        await actAs(page, 'subscriber');

        const posts = await page.goto('/wp-admin/edit.php');
        expect(posts?.status()).toBe(403);

        await page.goto('/wp-admin/profile.php');
        await expect(page.locator('#folderfolio-rail')).toHaveCount(0);
        expect(await status(page, '/folderfolio/v1/folders?object_type=attachment')).toBe(403);
        expect(await status(page, '/folderfolio/v1/folders?object_type=post')).toBe(403);
    });
});
