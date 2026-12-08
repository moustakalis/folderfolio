import { expect, test, type Page } from '@playwright/test';

/**
 * No name is ever markup — security audit, phase 3.
 *
 * The rig's `e2e-hostile.php` fills the site with names nobody should have:
 * a tag with an event handler, a quote that ends an attribute, `</script>`,
 * a comment that swallows a script, entities that decode into a tag, format
 * specifiers, a `javascript:` address, template braces. It writes them
 * **straight into the tables**, past `sanitize_text_field()`, as folder
 * names, slugs, colours and icons, as smart folders' names, as a file's
 * title, caption, description and alternative text, as a post's title, as a
 * person's name, and as the folders of one more import source.
 *
 * Each name that could run says so by calling `__ffx(id)`, defined here
 * before any page script. Every screen that prints a name is then opened,
 * and on each:
 *
 * - **nothing ran** — no `__ffx()` call, no dialog;
 * - **nothing was planted** — no element anywhere carries an event handler
 *   or a `javascript:` address that came from a name, and no `<img src=x>`
 *   or bare `<script>` of ours stands in the page;
 * - **the names are there, as text** — or the screen proved nothing.
 *
 * A screen that is added later and prints a name belongs in this file.
 */

interface Seeded {
    folders: { attachment: Record<string, number>; post: Record<string, number> };
    files: number[];
    post: number;
    smart: Record<string, number>;
    names: Record<string, string>;
    typed: string[];
}

/** `__ffx` before anything else on every page and frame, and a note of every dialog. */
async function arm(page: Page): Promise<string[]> {
    const dialogs: string[] = [];

    await page.addInitScript(() => {
        const w = window as any;
        w.__ffxHits = w.__ffxHits || [];
        w.__ffx = (id: unknown) => {
            w.__ffxHits.push(String(id));
        };
    });

    page.on('dialog', (dialog) => {
        // Leaving an edited post is the browser's own question.
        if ('beforeunload' === dialog.type()) {
            void dialog.accept();

            return;
        }

        dialogs.push(dialog.message());
        void dialog.dismiss();
    });

    return dialogs;
}

async function seed(page: Page): Promise<Seeded> {
    await page.goto('/wp-admin/upload.php?mode=grid');
    await page.locator('#folderfolio-rail').waitFor();

    return page.evaluate(
        async () => (window as any).wp.apiFetch({ path: '/folderfolio-e2e/v1/hostile', method: 'POST' }) as Promise<Seeded>
    );
}

async function clear(page: Page): Promise<void> {
    await page.goto('/wp-admin/upload.php?mode=grid');
    await page.locator('#folderfolio-rail').waitFor();
    await page.evaluate(async () => (window as any).wp.apiFetch({ path: '/folderfolio-e2e/v1/hostile', method: 'DELETE' }));
}

/**
 * The three assertions, over the page and every frame in it.
 *
 * `atLeast` is how many of the names have to be readable on the screen.
 */
async function inert(page: Page, where: string, atLeast = 1): Promise<void> {
    // A handler that is going to fire has fired by now: `onerror` on an image
    // that cannot load, `onload` on an inline svg, `autofocus` + `onfocus`.
    await page.waitForTimeout(400);

    const hits: string[] = [];
    const planted: string[] = [];
    let shown = 0;

    for (const frame of page.frames()) {
        const found = await frame
            .evaluate(async (asSent) => {
                const w = window as any;

                const scan = (doc: Document): string[] => {
                    const planted: string[] = [];

                    doc.querySelectorAll('*').forEach((el) => {
                        for (const attribute of Array.from(el.attributes)) {
                            if (/^on/i.test(attribute.name) && attribute.value.includes('__ffx')) {
                                planted.push(`<${el.tagName.toLowerCase()} ${attribute.name}>`);
                            }

                            if (/^(href|src|action|formaction|xlink:href)$/i.test(attribute.name) && /^\s*javascript:/i.test(attribute.value)) {
                                planted.push(`<${el.tagName.toLowerCase()} ${attribute.name}="javascript:">`);
                            }
                        }

                        // Inside what the plugin drew: a tag of ours that is
                        // an element rather than text. (Core draws a post's
                        // own title its own way, and is not what this file
                        // tests.)
                        if (el.closest('[class*="folderfolio"], [id*="folderfolio"], [name*="folderfolio"]')) {
                            if ('IMG' === el.tagName && 'x' === el.getAttribute('src')) {
                                planted.push('<img src=x>');
                            }

                            if ('SCRIPT' === el.tagName && /^\s*__ffx\(/.test(el.textContent || '')) {
                                planted.push('<script>');
                            }
                        }
                    });

                    return planted;
                };

                const planted = scan(document);

                // And the page as the server sent it, parsed without being
                // run: the rail redraws some of what PHP printed, and a tag
                // PHP let through would be gone from the live page by now.
                if (asSent) {
                    const response = await fetch(window.location.href, { credentials: 'same-origin' });

                    if (response.ok && (response.headers.get('content-type') || '').includes('text/html')) {
                        const sent = new DOMParser().parseFromString(await response.text(), 'text/html');
                        planted.push(...scan(sent).map((what) => `${what} (as sent)`));
                    }
                }

                const text = document.body ? document.body.innerText : '';
                const shown = (text.match(/__ffx\(/g) || []).length + (text.includes('format %s') ? 1 : 0);

                return { hits: (w.__ffxHits || []).slice() as string[], planted, shown };
            }, frame === page.mainFrame())
            .catch(() => null);

        if (found) {
            hits.push(...found.hits);
            planted.push(...found.planted);
            shown += found.shown;
        }
    }

    expect(hits, `${where}: a name ran`).toEqual([]);
    expect(planted, `${where}: a name became markup`).toEqual([]);
    expect(shown, `${where}: the names are on the screen, as text`).toBeGreaterThanOrEqual(atLeast);
}

test.describe('names that are not names', () => {
    // CI runs WordPress on php-wasm, where a page is seconds, and these
    // tests are mostly pages.
    test.setTimeout(300_000);

    let seeded: Seeded;
    let dialogs: string[] = [];

    test.beforeEach(async ({ page }) => {
        dialogs = await arm(page);
        seeded = await seed(page);
    });

    test.afterEach(async ({ page }) => {
        expect(dialogs, 'no dialog was opened by a name').toEqual([]);
        await clear(page);
    });

    test('the seeder stored them as written, and the typed ones are storable by anyone', async ({ page }) => {
        // What is in the table is what the attacker wanted there…
        const tree = await page.evaluate(async () => {
            const walk = (nodes: any[], out: string[] = []): string[] => {
                for (const node of nodes) {
                    out.push(node.name);
                    walk(node.children || [], out);
                }

                return out;
            };

            return walk((await (window as any).wp.apiFetch({ path: '/folderfolio/v1/folders' })).data.folders ?? (await (window as any).wp.apiFetch({ path: '/folderfolio/v1/folders' })).data);
        });

        for (const name of Object.values(seeded.names)) {
            expect(tree, 'stored past the sanitiser').toContain(name);
        }

        // …and the ones marked typed need no database: the plugin stores
        // them itself, for anybody who may name a folder.
        const kept = await page.evaluate(
            async ([names, parent]) => {
                const out: Record<string, string> = {};

                for (const [id, name] of Object.entries(names as Record<string, string>)) {
                    const made = (await (window as any).wp.apiFetch({
                        path: '/folderfolio/v1/folders',
                        method: 'POST',
                        data: { name: `typed ${name}`, parent_id: parent },
                    })).data;
                    out[id] = made.folder.name;
                    await (window as any).wp.apiFetch({ path: `/folderfolio/v1/folders/${made.id}`, method: 'DELETE', data: { children: 'reparent' } });
                }

                return out;
            },
            [Object.fromEntries(seeded.typed.filter((id) => 'long' !== id).map((id) => [id, seeded.names[id]])), seeded.folders.attachment.parent] as const
        );

        for (const id of seeded.typed.filter((typed) => 'long' !== typed)) {
            expect(kept[id], `"${id}" survives the plugin's own sanitiser`).toBe(`typed ${seeded.names[id]}`);
        }

        // One that does not: a right-to-left override, which would have
        // `gnp.exe` read `exe.png` (P1). Typed in, it is stored without it.
        const turned = await page.evaluate(
            async ([name, parent]) => {
                const made = (await (window as any).wp.apiFetch({ path: '/folderfolio/v1/folders', method: 'POST', data: { name, parent_id: parent } })).data;
                await (window as any).wp.apiFetch({ path: `/folderfolio/v1/folders/${made.id}`, method: 'DELETE', data: { children: 'reparent' } });

                return made.folder.name as string;
            },
            [`typed ${seeded.names.rtl}`, seeded.folders.attachment.parent] as const
        );

        expect(seeded.names.rtl).toContain('\u202E');
        expect(turned).toBe('typed rtl gnp.exe');
    });

    test('the media library, as a grid', async ({ page }) => {
        const m = seeded.folders.attachment;

        await page.goto(`/wp-admin/upload.php?mode=grid&folderfolio_folder=${m.parent}`);
        await page.locator('.folderfolio-tree .folderfolio-row[aria-selected="true"]').waitFor();
        // The tree, the cards of its subfolders, the smart folders, the
        // toolbar's select and two files' titles.
        await inert(page, 'grid, the parent', 20);

        // Four of them: a tag, a quote, a script's end and the format
        // specifiers. Every name is in the tree and the cards above; this
        // is about what a folder's own menu and its messages do with one.
        for (const id of ['img', 'dq', 'script', 'format']) {
            await page.goto(`/wp-admin/upload.php?mode=grid&folderfolio_folder=${m[id]}`);

            const row = page.locator('.folderfolio-tree .folderfolio-row[aria-selected="true"]');
            await row.waitFor();
            // Its name in the crumb row, in the select, and bold in the tree.
            await inert(page, `grid, inside "${id}"`, 10);

            await row.hover();
            await row.locator('.folderfolio-row__menu').click();
            await page.locator('[role="menu"] [role^="menuitem"]', { hasText: /^Rename/ }).first().waitFor();
            await inert(page, `grid, the menu of "${id}"`, 10);

            // Each of these says the folder's name somewhere: a toast, the
            // stars, a field holding it.
            for (const item of ['Star', 'Copy', 'Colour', 'Rename']) {
                const entry = page.locator('[role="menu"] [role^="menuitem"]', { hasText: new RegExp(`^${item}`) }).first();

                if (!(await entry.isVisible().catch(() => false))) {
                    await row.hover();
                    await row.locator('.folderfolio-row__menu').click();
                }

                await entry.click();
                await inert(page, `grid, "${id}" after ${item}`, 10);
                await page.keyboard.press('Escape');
            }
        }

        // A smart folder, and the search box finding the names.
        await page.goto(`/wp-admin/upload.php?mode=grid&folderfolio_smart=${seeded.smart.img}`);
        await page.locator('#folderfolio-rail').waitFor();
        await inert(page, 'grid, a smart folder', 3);

        await page.getByPlaceholder('Search folders').fill('__ffx');
        await expect(page.locator('.folderfolio-tree .folderfolio-row').first()).toBeVisible();
        await inert(page, 'grid, searching', 10);
    });

    test('the media library and the posts, as lists', async ({ page }) => {
        const m = seeded.folders.attachment;
        const p = seeded.folders.post;

        for (const [where, url, atLeast] of [
            ['media list, the parent', `/wp-admin/upload.php?mode=list&folderfolio_folder=${m.parent}`, 20],
            ['media list, inside "img"', `/wp-admin/upload.php?mode=list&folderfolio_folder=${m.img}`, 20],
            ['media list, inside "dq"', `/wp-admin/upload.php?mode=list&folderfolio_folder=${m.dq}`, 20],
            ['media list, a smart folder', `/wp-admin/upload.php?mode=list&folderfolio_smart=${seeded.smart.dq}`, 20],
            ['posts list, the parent', `/wp-admin/edit.php?folderfolio_folder=${p.parent}`, 20],
            ['posts list, inside "img"', `/wp-admin/edit.php?folderfolio_folder=${p.img}`, 20],
            ['posts list, inside "sq"', `/wp-admin/edit.php?folderfolio_folder=${p.sq}`, 20],
        ] as Array<[string, string, number]>) {
            await page.goto(url);
            await page.locator('#folderfolio-rail').waitFor();
            // Server-drawn: the filter's select, the Folders column with a
            // link per folder, the status line.
            await expect(page.locator('.folderfolio-folders__link').first()).toBeVisible();
            await inert(page, where, atLeast);
        }
    });

    test('the editor’s Folders panel and the gallery block', async ({ page }) => {
        await page.goto(`/wp-admin/post.php?post=${seeded.post}&action=edit`);
        await page.waitForFunction(() => Boolean((window as any).wp?.data?.select('core/editor')?.getCurrentPostId()));

        await page.evaluate(() => {
            const wp = (window as any).wp;
            wp.data.dispatch('core/edit-post')?.openGeneralSidebar?.('edit-post/document');
            const name = 'folderfolio-post-folders/folderfolio-post-folders';
            const store = typeof wp.data.select('core/editor').isEditorPanelOpened === 'function' ? 'core/editor' : 'core/edit-post';

            if (!wp.data.select(store).isEditorPanelOpened(name)) {
                wp.data.dispatch(store).toggleEditorPanelOpened(name);
            }
        });
        await page.locator('.folderfolio-post-folders, [class*="folderfolio-post-folders"]').first().waitFor({ state: 'attached' });
        await inert(page, 'the post editor, Folders panel', 5);

        // The gallery block: its inspector lists every media folder, and its
        // preview is the public markup, captions and all.
        await page.evaluate(async (parent) => {
            const wp = (window as any).wp;
            const block = wp.blocks.createBlock('folderfolio/gallery', { folderIds: [parent], includeDescendants: true });
            await wp.data.dispatch('core/block-editor').insertBlocks(block);
            wp.data.dispatch('core/block-editor').selectBlock(block.clientId);
        }, seeded.folders.attachment.parent);
        await page.locator('.folderfolio-inspector .folderfolio-tree').waitFor({ state: 'attached' });
        await inert(page, 'the gallery block, inspector and preview', 5);

        await page.evaluate(() => (window as any).wp.data.dispatch('core/block-editor').resetBlocks([]));
    });

    test('the media picker', async ({ page }) => {
        // themes.php: a screen with the picker and no rail of its own.
        await page.goto('/wp-admin/themes.php');
        await page.evaluate(() => {
            const frame = (window as any).wp.media({ title: 'Select', multiple: false });
            (window as any).__frame = frame;
            frame.open();
        });
        await page.locator('.media-modal').waitFor();

        const library = page.locator('.media-router .media-menu-item', { hasText: /media library/i });

        if (await library.count()) {
            await library.click();
        }

        const column = page.locator('.folderfolio-frame');
        await column.waitFor();
        await column.locator('.folderfolio-row', { hasText: 'Hostile' }).first().waitFor();
        await inert(page, 'the picker', 0);

        // Its folder column: open the parent, choose a folder inside it.
        await column.getByPlaceholder('Search folders').fill('__ffx');
        await expect(column.locator('.folderfolio-row').nth(3)).toBeVisible();
        await inert(page, 'the picker, searching', 10);

        await column.locator('.folderfolio-row', { hasText: 'dq"' }).first().click();
        // The crumbs name it, and the two files in it wear hostile titles.
        await inert(page, 'the picker, inside "dq"', 10);

        await page.evaluate(() => (window as any).__frame.close());
    });

    test('the public gallery', async ({ page }) => {
        const created = await page.evaluate(async (parent) => {
            const made = await (window as any).wp.apiFetch({
                path: '/wp/v2/pages',
                method: 'POST',
                data: {
                    title: 'Hostile gallery',
                    status: 'publish',
                    content: [
                        `<!-- wp:folderfolio/gallery {"folderIds":[${parent}],"includeDescendants":true} /-->`,
                        `<!-- wp:folderfolio/gallery {"folderIds":[${parent}],"includeDescendants":true,"lightbox":true} /-->`,
                        `<!-- wp:folderfolio/gallery {"folderIds":[${parent}],"includeDescendants":true,"linkTo":"media"} /-->`,
                    ].join('\n'),
                },
            });

            return { id: made.id as number, link: made.link as string };
        }, seeded.folders.attachment.parent);

        try {
            await page.goto(created.link);
            await expect(page.locator('ul.wp-block-folderfolio-gallery').first()).toBeVisible();
            await expect(page.locator('ul.wp-block-folderfolio-gallery img')).toHaveCount(6);
            // The captions are the hostile ones, through wp_kses_post().
            await inert(page, 'the public gallery', 3);
        } finally {
            await page.goto('/wp-admin/upload.php?mode=grid');
            await page.locator('#folderfolio-rail').waitFor();
            await page.evaluate(async (id) => (window as any).wp.apiFetch({ path: `/wp/v2/pages/${id}?force=true`, method: 'DELETE' }), created.id);
        }
    });

    test('settings, status, and an import from a source that carries them', async ({ page }) => {
        await page.goto('/wp-admin/admin.php?page=folderfolio');
        // The "Opens in" select lists every folder by name.
        await inert(page, 'settings', 10);

        await page.goto('/wp-admin/admin.php?page=folderfolio&tab=status');
        await inert(page, 'status', 0);

        await page.goto('/wp-admin/admin.php?page=folderfolio&tab=import');
        await page.locator('#folderfolio-import-app').waitFor();

        const source = page.locator('.folderfolio-source', { hasText: 'Hostile' });
        await expect(source).toBeVisible();
        // The source's own label is a rival's text too.
        await inert(page, 'import, the sources', 1);

        await source.getByRole('button', { name: 'Preview import' }).click();
        await expect(page.locator('.folderfolio-wizard')).toContainText('This is what pressing Import would do.');
        await inert(page, 'import, the preview', 1);

        await page.getByRole('button', { name: /^Import \d+ folders?$/ }).click();
        await expect(page.getByRole('button', { name: 'Undo this import' })).toBeVisible({ timeout: 60_000 });
        await inert(page, 'import, the report', 0);

        // What it wrote: every name through the importer's sanitiser. In the
        // tree they are text like any other.
        await page.goto('/wp-admin/upload.php?mode=grid');
        await page.locator('#folderfolio-rail').waitFor();
        await page.getByPlaceholder('Search folders').fill('__ffx');
        await expect(page.locator('.folderfolio-tree .folderfolio-row').first()).toBeVisible();
        await inert(page, 'the library after the import', 10);

        await page.goto('/wp-admin/admin.php?page=folderfolio&tab=import');
        await page.getByRole('button', { name: 'Undo this import' }).click();
        await expect(page.locator('.folderfolio-wizard')).toContainText('Import undone', { timeout: 60_000 });
        await inert(page, 'import, undone', 0);
    });

    test('Elementor’s panel and preview', async ({ page }) => {
        const installed = await page.evaluate(async () =>
            (await (window as any).wp.apiFetch({ path: '/wp/v2/plugins' })).some((p: { plugin: string }) => 'elementor/elementor' === p.plugin)
        );

        // CI's Playground has none; the container's rig installs it with
        // ELEMENTOR_ZIP=… (see elementor.spec.ts).
        test.skip(!installed, 'Elementor is not installed on this WordPress.');
        test.setTimeout(150_000);
        page.setDefaultTimeout(20_000);

        const power = (on: boolean) =>
            page.evaluate(
                async (status) => (window as any).wp.apiFetch({ path: '/wp/v2/plugins/elementor/elementor', method: 'POST', data: { status } }),
                on ? 'active' : 'inactive'
            );

        await power(true);
        // Elementor answers the first admin page after it is switched on
        // with a redirect to its welcome screen; let that be this one.
        await page.goto('/wp-admin/index.php');
        await page.goto('/wp-admin/upload.php?mode=grid');
        await page.locator('#folderfolio-rail').waitFor();

        const pageId = await page.evaluate(
            async () => (await (window as any).wp.apiFetch({ path: '/wp/v2/pages', method: 'POST', data: { title: 'Hostile Elementor', status: 'draft' } })).id as number
        );

        try {
            await page.goto(`/wp-admin/post.php?post=${pageId}&action=elementor`);
            await page.waitForFunction(
                () => {
                    const w = window as any;

                    return !!(w.elementor?.widgetsCache && w.$e && w.elementor.documents?.getCurrent?.());
                },
                null,
                { timeout: 120_000 }
            );

            // The widget, with the hostile parent chosen: every folder's path
            // is a label in Elementor's own select, and the preview is the
            // block's markup with the hostile captions.
            await page.evaluate((parent) => {
                const w = window as any;
                const box = w.$e.run('document/elements/create', { container: w.elementor.getPreviewContainer(), model: { elType: 'container' } });
                const widget = w.$e.run('document/elements/create', { container: box, model: { elType: 'widget', widgetType: 'folderfolio-gallery' } });

                w.$e.run('document/elements/settings', { container: widget, settings: { folder: `folder-${parent}`, include_subfolders: 'yes' } });
                w.$e.run('document/elements/select', { container: widget });
            }, seeded.folders.attachment.parent);

            const preview = page.frameLocator('#elementor-preview-iframe');
            await expect(preview.locator('ul.wp-block-folderfolio-gallery > li').first()).toBeVisible({ timeout: 60_000 });

            const control = page.locator('.elementor-control-folder');
            await expect(control.locator('select option')).not.toHaveCount(0);
            await inert(page, 'Elementor, the panel', 1);

            // Open the list: select2 draws every label again, its own way.
            await control.locator('.select2-selection').click();
            await expect(page.locator('.select2-results__option').first()).toBeVisible();
            await inert(page, 'Elementor, the folder list open', 10);
        } finally {
            await page.goto('/wp-admin/upload.php?mode=grid');
            await page.locator('#folderfolio-rail').waitFor();
            await page.evaluate(async (id) => (window as any).wp.apiFetch({ path: `/wp/v2/pages/${id}?force=true`, method: 'DELETE' }), pageId);
            await power(false);
        }
    });

    test('on a phone', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await page.goto(`/wp-admin/upload.php?mode=grid&folderfolio_folder=${seeded.folders.attachment.dq}`);
        await page.locator('#folderfolio-rail').waitFor();
        await inert(page, 'the bar', 1);

        // The bar opens the sheet: one level of the tree at a time.
        await page.locator('.folderfolio-rail__tab').click();
        await expect(page.locator('#folderfolio-rail-app')).toBeVisible();
        await inert(page, 'the sheet', 1);

        await page.setViewportSize({ width: 1280, height: 720 });
    });

    test('a download is named without the name becoming a header', async ({ page }) => {
        for (const id of ['dq', 'img', 'js', 'rtl']) {
            const answer = await page.evaluate(async (folder) => {
                const summary = (await (window as any).wp.apiFetch({ path: `/folderfolio/v1/folders/${folder}/zip` })).data;
                const response = await fetch(summary.url, { method: 'HEAD', credentials: 'same-origin' });

                return {
                    status: response.status,
                    disposition: response.headers.get('content-disposition') || '',
                    headers: Array.from(response.headers.keys()),
                };
            }, seeded.folders.attachment[id]);

            expect(answer.status, id).toBe(200);
            // One quoted ASCII name and one encoded one, and nothing else.
            expect(answer.disposition, id).toMatch(/^attachment; filename="[\x20-\x21\x23-\x5B\x5D-\x7E]*"; filename\*=UTF-8''[A-Za-z0-9%._~!*'()-]+$/);
            expect(answer.headers.filter((name) => /ffx|onmouseover|x-injected/i.test(name)), id).toEqual([]);
        }

        const exported = await page.evaluate(async () => {
            const response = await (window as any).wp.apiFetch({ path: '/folderfolio/v1/export', parse: false });

            return response.headers.get('x-folderfolio-filename') || '';
        });

        expect(exported).toMatch(/^folderfolio-[a-z0-9_-]+-\d{4}-\d{2}-\d{2}\.json$/);
    });
});
