// Real Neo input and Garnish in Chromium, with a synthetic element editor and queued Craft
// requests. Checks the requests a Neo field inside a link sends, natively and through Hyper.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {build} from 'esbuild';
import {chromium, firefox, webkit} from 'playwright';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const vendor = [path.join(root, 'vendor'), path.join(root, '.cache/verbb-tests/app/vendor')]
    .find(candidate => fs.existsSync(path.join(candidate, 'spicyweb/craft-neo/src/web/assets/input/dist/scripts/input.js')));
if (!vendor) throw new Error('Run ddev test first so the Neo development dependency is installed.');
const craftAssets = path.join(process.env.HYPER_CRAFT_PATH || path.join(vendor, 'craftcms/cms'), 'src/web/assets');
const bundle = await build({
    stdin: {contents: `export * from './src/web/assets/field/src/js/globals';`, resolveDir: root},
    bundle: true, format: 'iife', globalName: 'Audit', write: false,
});

const browserType = {chromium, firefox, webkit}[process.env.HYPER_BROWSER || 'chromium'];
if (!browserType) throw new Error('Unsupported HYPER_BROWSER');
const browser = await browserType.launch({headless: true});

try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('http://localhost/**', route => route.fulfill({contentType: 'text/html', body: '<!DOCTYPE html><html><body></body></html>'}));
    await page.goto('http://localhost/synthetic');
    for (const script of ['jquery/dist/jquery.js', 'velocity/dist/velocity.js', 'garnish/dist/garnish.js']) {
        await page.addScriptTag({path: path.join(craftAssets, script)});
    }
    await page.evaluate(() => {
        window.requests = [];
        window.Craft = {
            t: (_category, message) => message,
            Preview: Garnish.Base.extend({}),
            cp: {displayError(message) { window.requests.push({error: String(message)}); }},
            sendActionRequest(_method, action, {data}) {
                window.requests.push({action, data: JSON.parse(JSON.stringify(data))});
                return Promise.reject(new Error('Synthetic request'));
            },
        };
    });
    await page.addScriptTag({path: path.join(vendor, 'spicyweb/craft-neo/src/web/assets/input/dist/scripts/input.js')});
    await page.addScriptTag({content: bundle.outputFiles[0].text});
    await page.evaluate(() => Audit.registerHyperGlobals());

    // Adds one block, then lets the element editor report an autosave.
    const run = async (factory) => page.evaluate(async (factory) => {
        window.requests = [];
        const form = $('<form><input type="hidden" name="entryId" value="99"><div id="neo-link"><div data-neo="container.blocks"></div><div data-neo="container.buttons"></div></div></form>').appendTo(document.body);
        const updates = [];
        const editor = {
            settings: {elementId: 42, draftId: 7, siteId: 1, isProvisionalDraft: true},
            submittingForm: false,
            draftElementIds: {},
            pauseLevel: 0,
            formValues: [],
            pause() { this.pauseLevel++; },
            resume() { this.pauseLevel--; },
            async setFormValue(name, value) { this.formValues.push([name, value]); },
            on(event, handler) { updates.push([event, handler]); },
            off() {},
        };
        form.data('elementEditor', editor);
        const settings = {
            id: 5, siteId: 1, name: 'fields[links][hyperData][row][fields][blocks]',
            namespace: 'fields[links][hyperData][row][fields][blocks][blocks]', inputId: 'neo-link',
            blockTypes: [{id: 3, groupId: null, name: 'Text', handle: 'text', enabled: true, topLevel: true, creatableByUser: true}],
            groups: [], blocks: [], ownerId: 1234,
        };
        const input = factory === 'hyper' ? Craft.Hyper.NeoInput(settings) : Neo.createInput(settings);
        await new Promise(resolve => setTimeout(resolve, 250));
        await input['@newBlock']({blockType: input.getBlockTypes(true)[0], level: 1});
        for (const [, handler] of updates) await handler();
        const result = {
            renderOwners: requests.filter(request => request.action === 'neo/input/render-blocks').map(request => request.data.blocks[0].ownerId),
            visibleElementRequests: requests.filter(request => request.action === 'neo/input/update-visible-elements').length,
            updateHandlers: updates.length,
            formValues: editor.formValues.length,
            pauseLevel: editor.pauseLevel,
            ownerId: input.getOwnerId(),
            registered: Neo.inputs.includes(input),
        };
        input.destroy();
        result.unregistered = !Neo.inputs.includes(input);
        form.remove();
        return result;
    }, factory);

    // Native Neo treats the entry being edited as the owner of blocks inside a link, and its
    // failed visible-elements refresh surfaces as an unhandled error.
    assert.deepEqual(await run('native'), {
        renderOwners: [42], visibleElementRequests: 1, updateHandlers: 1, formValues: 1,
        pauseLevel: 0, ownerId: 42, registered: true, unregistered: true,
    });
    await page.waitForTimeout(50);
    assert.deepEqual(errors.splice(0), ['Synthetic request']);
    // Hyper's input renders new blocks without an owner, skips the visible-elements refresh,
    // and leaves the parent editor's pause state balanced.
    assert.deepEqual(await run('hyper'), {
        renderOwners: [null], visibleElementRequests: 0, updateHandlers: 0, formValues: 0,
        pauseLevel: 0, ownerId: null, registered: true, unregistered: true,
    });
    await page.waitForTimeout(50);
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ok: true, scenarios: ['native Neo owner', 'Neo inside a link']}));
} finally {
    await browser.close();
}
