// Exercise the real HyperInput while Craft holds widget initialization open.
// A parent reads the hidden store in the same bubbling event, without a save hook.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {build} from 'esbuild';
import {chromium, firefox, webkit} from 'playwright';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const craftPath = process.env.HYPER_CRAFT_PATH || [
    path.join(root, 'vendor/craftcms/cms'),
    path.join(root, '.cache/verbb-tests/app/vendor/craftcms/cms'),
].find(candidate => fs.existsSync(path.join(candidate, 'src/web/assets/jquery/dist/jquery.js')));
assert(craftPath, 'Run ddev test first or set HYPER_CRAFT_PATH.');
const bundle = await build({
    stdin: {contents: "export {HyperInput} from './src/web/assets/field/src/js/input/HyperInput';", resolveDir: root},
    bundle: true, format: 'iife', globalName: 'ImmediateInput', write: false,
});
const browser = await ({chromium, firefox, webkit}[process.env.HYPER_BROWSER || 'chromium']).launch({headless: true});
try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setContent('<form id="owner"></form>');
    await page.addScriptTag({path: path.join(craftPath, 'src/web/assets/jquery/dist/jquery.js')});
    await page.evaluate(() => {
        window.samples = [];
        window.resumedChecks = [];
        window.Craft = {
            formatInputId: name => name.replace(/^[^A-Za-z]+/, '').replace(/[^A-Za-z0-9_.]+/g, '-').replace(/-+$/, ''),
            initUiElements() {},
            randomString: () => 'abcdefghij',
            expandPostArray(flat) {
                const tree = {};
                for (const [name, value] of Object.entries(flat)) {
                    const keys = name.match(/[^\[\]]+/g);
                    let node = tree;
                    keys.forEach((key, i) => { if (i === keys.length - 1) node[key] = value; else node = node[key] ||= {}; });
                }
                return tree;
            },
        };
        window.Garnish = {getPostData: node => Object.fromEntries($(node).find(':input').serializeArray().map(({name, value}) => [name, value]))};
        const pause = new Promise(resolve => { window.finishPause = resolve; });
        $('#owner').data('elementEditor', {
            pauseLevel: 0,
            async pause() { this.pauseLevel++; await pause; },
            resume() { this.pauseLevel--; window.resumed = true; },
            serializeForm() { return $('#owner').serialize(); },
            async checkForm() {
                resumedChecks.push(JSON.parse(document.querySelector('#edited [data-hyper-store]').value));
            },
            formObserver: {_serialize() {}},
        });
        for (const id of ['edited', 'untouched', 'sameTurn', 'debounced']) {
            const value = [{linkTypeHandle: 'url', linkValue: 'https://example.test/original', fields: {unrendered: 'retain'}}];
            const field = document.createElement('section');
            field.className = 'hyper-input-component';
            field.id = id;
            field.innerHTML = `<input type="hidden" data-hyper-store name="fields[${id}]"><div data-hyper-input><div data-hyper-links><div data-hyper-link data-link-id="${id}" data-link-handle="url"><div data-hyper-portal><input class="url" name="fields[hyperData][${id}][linkValue]" value="https://example.test/original"></div></div></div><div data-hyper-link-templates></div></div>`;
            field.querySelector('[data-hyper-store]').value = JSON.stringify(value);
            field.querySelector('[data-hyper-input]').dataset.hyperInputConfig = JSON.stringify({
                initialValue: [{id, handle: 'url', ...value[0]}],
                settings: {fieldId: id, handle: id, defaultLinkType: 'url', linkTypes: []},
            });
            document.querySelector('#owner').append(field);
        }

        const queued = document.createElement('section');
        queued.className = 'hyper-input-component';
        queued.id = 'queued';
        queued.innerHTML = `<input type="hidden" data-hyper-store name="fields[queued]" value="[]"><div data-hyper-input><div data-hyper-links></div><div data-hyper-add-link inert aria-busy="true"><button type="button" data-hyper-add-type="url">Add URL</button></div><div data-hyper-link-templates><template data-link-type="url" data-link-label="URL" data-link-tab-count="0" data-link-show-header-new-window="1"><input class="url" name="fields[hyperData][__LINK_ID__][linkValue]" value=""></template></div></div>`;
        queued.querySelector('[data-hyper-input]').dataset.hyperInputConfig = JSON.stringify({
            initialValue: [],
            settings: {
                fieldId: 'queued',
                handle: 'queued',
                defaultLinkType: 'url',
                multipleLinks: false,
                linkTypes: [{handle: 'url', label: 'URL', type: 'url'}],
            },
        });
        document.querySelector('#owner').append(queued);

        for (const type of ['input', 'change']) document.querySelector('#owner').addEventListener(type, event => {
            if (!event.isTrusted) return;
            const field = event.target.closest('.hyper-input-component');
            samples.push({expected: event.target.value, stored: JSON.parse(field.querySelector('[data-hyper-store]').value)[0]});
        });
    });
    await page.addScriptTag({content: bundle.outputFiles[0].text});
    assert.equal(await page.locator('#queued [data-hyper-add-link]').getAttribute('inert'), '', 'SSR add control starts inert');
    await page.evaluate(() => {
        window.instances = [...document.querySelectorAll('[data-hyper-input]')].map(host => new ImmediateInput.HyperInput(host));
        instances.forEach(instance => instance.init());
    });
    const queuedAddRoot = page.locator('#queued [data-hyper-add-link]');
    assert.equal(await queuedAddRoot.getAttribute('inert'), null, 'Hyper enables the control only after binding it');
    assert.equal(await queuedAddRoot.getAttribute('aria-busy'), 'true');
    await page.locator('#queued [data-hyper-add-type]').click();
    assert.equal(await page.locator('#queued [data-hyper-link]').count(), 0, 'Add waits for deferred initialization');
    const untouched = await page.locator('#untouched [data-hyper-store]').inputValue();
    // Widget initialization may emit synthetic changes. They must leave SSR bytes intact.
    await page.locator('#untouched .url').evaluate(input => {
        input.value = 'initialization noise';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        input.dispatchEvent(new Event('change', {bubbles: true}));
    });
    assert.equal(await page.locator('#untouched [data-hyper-store]').inputValue(), untouched);
    for (const value of ['https://example.test/early', '', 'https://example.test/original']) {
        await page.locator('#edited .url').fill(value);
        await page.locator('#edited .url').blur();
    }
    await page.locator('#edited .url').fill('https://example.test/retained-during-init');
    // Finish real block initialization, then repeat after portal watches are attached.
    await page.evaluate(() => finishPause());
    await page.waitForFunction(() => window.resumed);
    assert.equal(await page.evaluate(() => resumedChecks[0]?.[0].linkValue), 'https://example.test/retained-during-init', 'Resuming initialization must check a retained early edit against Craft’s persisted baseline');
    await page.locator('#queued [data-hyper-input].hyper-input--interactive').waitFor();
    assert.equal(
        await page.locator('#queued [data-hyper-link]').count(),
        1,
        `Queued add runs after initialization resumes (page errors: ${errors.join('; ') || 'none'})`,
    );
    assert.equal(await queuedAddRoot.getAttribute('aria-busy'), null);
    assert.equal(JSON.parse(await page.locator('#queued [data-hyper-store]').inputValue()).length, 1);
    await page.locator('#edited .url').fill('https://example.test/ready');
    await page.locator('#edited .url').blur();
    const samples = await page.evaluate(() => window.samples);
    assert(samples.length >= 4);
    for (const {expected, stored} of samples) {
        assert.equal(stored.linkValue ?? '', expected, 'Parent reads the current edit before the event returns');
        assert.equal(stored.fields.unrendered, 'retain');
    }
    assert.equal(await page.locator('#untouched [data-hyper-store]').inputValue(), untouched);
    // A widget can change its submitted controls without firing input or change.
    // Capture the form both before observer delivery and during the debounce.
    for (const id of ['sameTurn', 'debounced']) {
        const posted = await page.evaluate(async id => {
            const input = document.querySelector('#' + id + ' .url');
            const replacement = input.cloneNode();
            replacement.value = '/updated-' + id;
            input.replaceWith(replacement);
            if (id === 'debounced') await Promise.resolve();
            const data = new URLSearchParams($('#owner').data('elementEditor').serializeForm());
            return JSON.parse(data.get('fields[' + id + ']'))[0];
        }, id);
        assert.equal(posted.linkValue, '/updated-' + id);
        assert.equal(posted.fields.unrendered, 'retain');
    }
    assert.equal(await page.locator('#untouched [data-hyper-store]').inputValue(), untouched);
    await page.evaluate(() => instances.forEach(instance => instance.destroy()));

    // Global Sets use an ordinary form and never acquire an ElementEditor. The
    // header controls must bind without waiting for the missing editor timeout.
    const globalStore = await page.evaluate(() => {
        const form = document.createElement('form');
        form.id = 'global-set';
        form.innerHTML = '<input type="hidden" name="action" value="globals/save-content">' + document.querySelector('#untouched').outerHTML;
        document.body.append(form);
        const host = form.querySelector('[data-hyper-input]');
        host.classList.remove('hyper-input--ready', 'hyper-input--interactive');
        const block = host.querySelector('[data-hyper-link]');
        const portal = block.querySelector('[data-hyper-portal]');
        portal.innerHTML = '<div class="flex-fields"><input name="fields[hyperData][untouched][linkValue]" value="https://example.test/original"></div><div class="flex-fields hidden"><input name="fields[hyperData][untouched][linkText]" value="Saved text"></div>';
        const wrapper = document.createElement('div');
        wrapper.className = 'hyper-wrapper';
        wrapper.innerHTML = '<div class="hyper-header"><button type="button" data-hyper-action="select-tab" data-hyper-tab-index="0" aria-selected="true">Content</button><button type="button" data-hyper-action="select-tab" data-hyper-tab-index="1" aria-selected="false">Advanced</button><button type="button" data-hyper-action="toggle-new-window" data-hyper-new-window-switch aria-pressed="false">Open in new window</button></div><div data-hyper-body></div>';
        wrapper.querySelector('[data-hyper-body]').append(portal);
        block.append(wrapper);
        window.globalInput = new ImmediateInput.HyperInput(host);
        globalInput.init();
        return form.querySelector('[data-hyper-store]').value;
    });
    const globalForm = page.locator('#global-set');
    await globalForm.locator('[data-hyper-input].hyper-input--interactive').waitFor({timeout: 1500});
    await globalForm.getByRole('button', {name: 'Advanced', exact: true}).click();
    assert.equal(await globalForm.locator('[data-hyper-tab-index="1"]').getAttribute('aria-selected'), 'true');
    await globalForm.getByRole('button', {name: 'Content', exact: true}).click();
    assert.equal(await globalForm.locator('[data-hyper-tab-index="0"]').getAttribute('aria-selected'), 'true');
    assert.equal(await globalForm.locator('[data-hyper-store]').inputValue(), globalStore, 'Tab changes must preserve the saved payload');
    await globalForm.getByRole('button', {name: 'Open in new window'}).click();
    assert.equal(JSON.parse(await globalForm.locator('[data-hyper-store]').inputValue())[0].newWindow, true);
    await page.evaluate(() => { globalInput.destroy(); document.querySelector('#global-set').remove(); });

    // Static revision rows may represent deleted Matrix entries. Mount their display
    // widgets without waking Craft's form/layout refresh or projecting disabled inputs.
    const revision = await page.evaluate(async () => {
        const form = document.createElement('form');
        form.innerHTML = document.querySelector('#untouched').outerHTML;
        document.body.append(form);
        const host = form.querySelector('[data-hyper-input]');
        const config = JSON.parse(host.dataset.hyperInputConfig);
        config.settings.isStatic = true;
        host.dataset.hyperInputConfig = JSON.stringify(config);
        host.classList.remove('hyper-input--ready', 'hyper-input--interactive');
        const store = form.querySelector('[data-hyper-store]');
        const original = store.value;
        let pauses = 0;
        let checks = 0;
        const editor = {
            pauseLevel: 0,
            async pause() { pauses++; this.pauseLevel++; },
            resume() { this.pauseLevel--; },
            async checkForm() { checks++; },
            serializeForm() { return $(form).serialize(); },
            on() {},
            formObserver: {_serialize() {}},
        };
        $(form).data('elementEditor', editor);
        const instance = new ImmediateInput.HyperInput(host);
        instance.init();
        const input = form.querySelector('.url');
        input.disabled = true;
        input.setAttribute('value', 'static widget initialization');
        input.dispatchEvent(new Event('change', {bubbles: true}));
        await new Promise(resolve => setTimeout(resolve, 300));
        const result = {
            ready: host.classList.contains('hyper-input--ready'),
            interactive: host.classList.contains('hyper-input--interactive'),
            pauses, checks, hooked: !!editor.__hyperSerializeHook,
            unchanged: store.value === original,
        };
        instance.destroy();
        form.remove();
        return result;
    });
    assert.deepEqual(revision, {ready: true, interactive: false, pauses: 0, checks: 0, hooked: false, unchanged: true});
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ok: true, scenarios: ['early edit', 'early clear', 'early revert', 'queued add during init', 'ready edit', 'same-event parent read', 'passive startup', 'unrendered fields retained', 'Global Set header readiness', 'static revision display without editor refresh']}));
} finally {
    await browser.close();
}
