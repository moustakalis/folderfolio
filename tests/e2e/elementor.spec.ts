import { expect, test, type Page } from '@playwright/test';

import { createFolder, resetFolders } from './helpers/folders';

/**
 * The *Folder gallery* widget, in the real Elementor.
 *
 * tests/Integration/Blocks/ElementorGalleryTest.php holds the widget to the
 * block — defaults, ranges, markup byte for byte — against a stub of
 * Elementor. This is the other half: that Elementor 4 itself registers it,
 * offers it in its panel, renders it in its preview, saves it, and that the
 * page a visitor gets is the block's gallery. And that switching Elementor
 * off leaves a gallery behind rather than a hole.
 *
 * **Skips where Elementor is not installed** — CI's Playground has none, and
 * the rest of the suite is written for a site without it. The container's
 * rig installs it inactive with `ELEMENTOR_ZIP=… tests/e2e/rig/setup.sh`, and
 * Playground mounts it with `E2E_ELEMENTOR_DIR=/path/to/elementor`.
 * The spec switches it on for itself and off again afterwards, so every other
 * spec keeps the site it was written for.
 */

const ELEMENTOR = 'elementor/elementor';

interface Seed {
    folderId: number;
    images: number[];
    pageId: number;
}

async function elementorInstalled(page: Page): Promise<boolean> {
    return page.evaluate(async (plugin) => {
        const plugins = await window.wp.apiFetch({ path: '/wp/v2/plugins' });

        return plugins.some((p: { plugin: string }) => p.plugin === plugin);
    }, ELEMENTOR);
}

async function setElementor(page: Page, active: boolean): Promise<void> {
    await page.evaluate(
        async ([plugin, on]) => {
            await window.wp.apiFetch({
                path: `/wp/v2/plugins/${plugin}`,
                method: 'POST',
                data: { status: on ? 'active' : 'inactive' },
            });
        },
        [ELEMENTOR, active] as const
    );
}

/** Two images in a folder, and an empty Elementor page. */
async function seed(page: Page): Promise<Seed> {
    const folder = await createFolder(page, 'Elementor holiday');

    return page.evaluate(async (folderId) => {
        const bytes = Uint8Array.from(
            atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='),
            (c) => c.charCodeAt(0)
        );
        const images: number[] = [];

        for (let i = 1; i <= 2; i++) {
            const form = new FormData();
            form.append('file', new File([bytes], `folderfolio-elementor-${i}.png`, { type: 'image/png' }));
            const media = await window.wp.apiFetch({ path: '/wp/v2/media', method: 'POST', body: form });
            images.push(media.id as number);
        }

        await window.wp.apiFetch({
            path: '/folderfolio/v1/assignments',
            method: 'POST',
            data: { folder_id: folderId, attachment_ids: images },
        });

        const post = await window.wp.apiFetch({
            path: '/wp/v2/pages',
            method: 'POST',
            data: { title: 'FolderFolio Elementor harness', status: 'draft' },
        });

        return { folderId, images, pageId: post.id as number };
    }, folder.id);
}

async function tearDown(page: Page, seeded: Seed): Promise<void> {
    await page.evaluate(async ({ pageId, images }) => {
        await window.wp.apiFetch({ path: `/wp/v2/pages/${pageId}?force=true`, method: 'DELETE' });

        for (const id of images) {
            await window.wp.apiFetch({ path: `/wp/v2/media/${id}?force=true`, method: 'DELETE' });
        }
    }, seeded);

    await resetFolders(page);
}

/** The editor, loaded far enough for its command API and its first document. */
async function openEditor(page: Page, pageId: number): Promise<void> {
    await page.goto(`/wp-admin/post.php?post=${pageId}&action=elementor`);
    await page.waitForFunction(
        () => {
            const w = window as any;

            return !!(w.elementor?.widgetsCache && w.$e && w.elementor.documents?.getCurrent?.());
        },
        null,
        { timeout: 120_000 }
    );
}

test.describe('the Folder gallery widget in Elementor', () => {
    test('is offered, previews, saves, renders the block, and outlives Elementor', async ({ page }) => {
        test.setTimeout(240_000);

        await page.goto('/wp-admin/upload.php?mode=grid');
        await page.locator('#folderfolio-rail').waitFor();

        test.skip(!(await elementorInstalled(page)), 'Elementor is not installed on this WordPress.');

        await resetFolders(page);
        const seeded = await seed(page);

        await setElementor(page, true);

        try {
            // Elementor's first admin page after activation is its onboarding
            // redirect, once. Spend it here.
            await page.goto('/wp-admin/');

            await openEditor(page, seeded.pageId);

            // Registered, with the block's settings and this site's folder.
            const registered = await page.evaluate((folderId) => {
                const widget = (window as any).elementor.widgetsCache['folderfolio-gallery'];

                return {
                    title: widget?.title,
                    controls: Object.keys(widget?.controls ?? {}),
                    folderLabel: widget?.controls?.folder?.options?.[`folder-${folderId}`],
                };
            }, seeded.folderId);

            expect(registered.title).toBe('Folder gallery');
            expect(registered.folderLabel).toBe('Elementor holiday');
            for (const control of ['folder', 'include_subfolders', 'order', 'limit', 'link_to', 'lightbox', 'layout', 'columns', 'gap']) {
                expect(registered.controls).toContain(control);
            }

            // Offered in the panel, found by name the way a person looks.
            const search = page.locator('#elementor-panel-elements-search-input');
            await search.fill('folder gallery');
            await expect(
                page.locator('#elementor-panel-elements .elementor-element', { hasText: 'Folder gallery' })
            ).toBeVisible();

            // Dropped onto the page with no folder: the editor gets a prompt.
            await page.evaluate(() => {
                const w = window as any;
                const box = w.$e.run('document/elements/create', {
                    container: w.elementor.getPreviewContainer(),
                    model: { elType: 'container' },
                });

                w.folderfolioWidget = w.$e.run('document/elements/create', {
                    container: box,
                    model: { elType: 'widget', widgetType: 'folderfolio-gallery' },
                });
            });

            const preview = page.frameLocator('#elementor-preview-iframe');
            const inPreview = preview.locator('.elementor-widget-folderfolio-gallery');

            await expect(inPreview).toContainText('Pick a folder and every image in it becomes this gallery.');

            // A folder chosen: Elementor's own AJAX render, the block's markup.
            await page.evaluate(
                ([folderId]) => {
                    const w = window as any;
                    w.$e.run('document/elements/settings', {
                        container: w.folderfolioWidget,
                        settings: { folder: `folder-${folderId}`, lightbox: 'yes', columns: 2 },
                    });
                },
                [seeded.folderId] as const
            );

            await expect(inPreview.locator('ul.wp-block-folderfolio-gallery > li')).toHaveCount(2);
            await expect(inPreview.locator('.folderfolio-elementor-placeholder')).toHaveCount(0);

            // With Expand on click, core's trigger button is drawn the way
            // core draws it — over the image, out of the flow — not as an
            // empty box under each image, which is what the preview showed
            // before the widget brought core's image styles (27 Sep).
            await expect(inPreview.locator('button.lightbox-trigger').first()).toHaveCSS('position', 'absolute');

            await page.evaluate(() => (window as any).$e.run('document/save/publish'));
            await page.waitForFunction(
                () => !(window as any).elementor.documents.getCurrent().editor.isChanged,
                null,
                { timeout: 60_000 }
            );

            // Back where `wp.apiFetch` is: Elementor's editor does not load it.
            await page.goto('/wp-admin/upload.php?mode=grid');
            await page.locator('#folderfolio-rail').waitFor();

            const saved = await page.evaluate(async (id) => {
                const post = await window.wp.apiFetch({ path: `/wp/v2/pages/${id}?context=edit` });

                return { link: post.link as string, raw: post.content.raw as string };
            }, seeded.pageId);

            // What Elementor keeps in the post for when it is gone: the
            // shortcode, so the gallery stays live rather than a snapshot.
            expect(saved.raw).toContain(`[folderfolio_gallery id="${seeded.folderId}"`);

            const link = saved.link;

            // The page a visitor gets.
            await page.goto(link);

            const gallery = page.locator('ul.wp-block-folderfolio-gallery');

            await expect(gallery.locator('> li')).toHaveCount(2);
            await expect(page.locator('#folderfolio-gallery-css')).toHaveCount(1);
            await expect(page.locator('.folderfolio-elementor-placeholder')).toHaveCount(0);

            const layout = await gallery.evaluate((ul) => ({
                tracks: getComputedStyle(ul).gridTemplateColumns.split(' ').length,
                overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
            }));

            expect(layout.tracks, 'Two columns, as set in the panel').toBe(2);
            expect(layout.overflow).toBeLessThanOrEqual(0);

            // Core's lightbox, on a page Elementor built.
            await gallery.locator('img').first().click();
            await expect(page.locator('.wp-lightbox-overlay.active')).toBeVisible();
            await page.keyboard.press('Escape');

            // And with Elementor gone, the page still has its gallery.
            await page.goto('/wp-admin/upload.php?mode=grid');
            await page.locator('#folderfolio-rail').waitFor();
            await setElementor(page, false);
            await page.goto(link);
            await expect(page.locator('ul.wp-block-folderfolio-gallery > li')).toHaveCount(2);
        } finally {
            await page.goto('/wp-admin/upload.php?mode=grid');
            await page.locator('#folderfolio-rail').waitFor();
            await setElementor(page, false);
            await tearDown(page, seeded);
        }
    });
});
