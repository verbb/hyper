// Craft's own Content Block editor and form observer in Chromium, with queued Craft requests.
// Checks the layout refresh a Content Block inside a link sends, natively and through Hyper.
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
].find(candidate => fs.existsSync(path.join(candidate, 'src/web/assets/cp/dist/cp.js.map')));
if (!craftPath) throw new Error('Run ddev test first or set HYPER_CRAFT_PATH to an installed Craft package.');
const assets = path.join(craftPath, 'src/web/assets');
const cpMap = JSON.parse(fs.readFileSync(path.join(assets, 'cp/dist/cp.js.map'), 'utf8'));
const craftSource = (file) => {
    const index = cpMap.sources.findIndex(name => name.endsWith(`/${file}`));
    assert(index >= 0, `Locate the installed Craft ${file} rather than substituting a test implementation.`);
    return cpMap.sourcesContent[index];
};
// Craft's own helpers for posted names, sliced from Craft.js.
const craftMethod = (name) => {
    const source = craftSource('Craft.js');
    const start = source.indexOf(`\n  ${name}: function (`);
    assert(start >= 0, `Locate Craft.${name}()`);
    return source.slice(start, source.indexOf('\n  },\n', start) + 4).trim().replace(/^\w+: /, '');
};
const bundle = await build({
    stdin: {contents: `export * from './src/web/assets/field/src/js/globals';`, resolveDir: root},
    bundle: true, format: 'iife', globalName: 'Audit', write: false,
});

const browserType = {chromium, firefox, webkit}[process.env.HYPER_BROWSER || 'chromium'];
if (!browserType) throw new Error('Unsupported HYPER_BROWSER');
const browser = await browserType.launch({headless: true});

const namespace = 'fields[hyperData][123][fields][block]';
const blockHtml = (id) => `<div id="${id}"><div class="flex-fields">
    <div data-layout-element="toggle-uid"><input type="hidden" name="${namespace}[fields][toggle]" value=""><input type="checkbox" id="${id}-toggle" name="${namespace}[fields][toggle]" value="1"></div>
    <div data-layout-element="secret-uid" data-layout-element-placeholder class="hidden"></div>
</div></div>`;

try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('http://localhost/**', route => route.fulfill({contentType: 'text/html', body: `<!DOCTYPE html><html><body>
        <form id="main-form"><div data-hyper-input data-hyper-input-config='{"settings":{"fieldId":9,"elementId":42,"inputContext":"signed"}}'>
            ${blockHtml('native')}${blockHtml('hyper')}
        </div></form>
    </body></html>`}));
    await page.goto('http://localhost/synthetic');
    for (const script of ['jquery/dist/jquery.js', 'velocity/dist/velocity.js', 'garnish/dist/garnish.js', 'axios/dist/axios.js']) {
        await page.addScriptTag({path: path.join(assets, script)});
    }
    await page.evaluate(([namespaceInputName, expandPostArray]) => {
        window.requests = [];
        window.Craft = {
            t: (_category, message) => message,
            namespaceInputName: eval(`(${namespaceInputName})`),
            expandPostArray: eval(`(${expandPostArray})`),
            initUiElements() {},
            appendHeadHtml: async () => {},
            appendBodyHtml: async () => {},
            cp: {displayError(message) { window.requests.push({error: String(message)}); }},
            sendActionRequest(method, action, options = {}) {
                return new Promise((resolve, reject) => {
                    window.requests.push({method, action, options, resolve, reject});
                    options.cancelToken?.promise.then(reject);
                });
            },
        };
        window.nativeSendActionRequest = Craft.sendActionRequest;
        $('#main-form').data('elementEditor', {
            submittingForm: false,
            getDraftElementId: id => id,
            handleDismissibleTips() {},
        });
    }, [craftMethod('namespaceInputName'), craftMethod('expandPostArray')]);
    for (const file of ['FormObserver.js', 'ContentBlockEditor.js']) {
        await page.addScriptTag({content: craftSource(file)});
    }
    await page.addScriptTag({content: bundle.outputFiles[0].text});

    // The settings Craft renders for a Content Block inside a link, whose save Hyper cancels.
    const settings = {
        baseInputName: namespace, ownerElementType: 'verbb\\hyper\\links\\Url', ownerId: 123, fieldId: 7, siteId: 1,
        elementId: null, visibleLayoutElements: {'tab-uid': ['toggle-uid']},
    };
    await page.evaluate((settings) => {
        Audit.registerHyperGlobals();
        window.nativeEditor = new Craft.ContentBlockEditor($('#native'), settings);
        window.hyperEditor = new Craft.Hyper.ContentBlockEditor($('#hyper'), settings);
    }, settings);
    const request = (index) => page.evaluate((index) => {
        const {method, action, options} = requests[index];
        return {method, action, data: options.data, headers: options.headers, cancelToken: !!options.cancelToken};
    }, index);
    const respond = (index, elements) => page.evaluate(([index, elements]) => requests[index].resolve({data: {
        missingElements: [{uid: 'tab-uid', elements}], headHtml: '', bodyHtml: '',
    }}), [index, elements]);

    // Craft's own editor posts the block's empty element ID with the link's temporary ID as its
    // owner, and `elements/update-field-layout` fails with a server error the editor doesn't handle.
    await page.locator('#native-toggle').check();
    await page.waitForFunction(() => requests.length === 1);
    const native = await request(0);
    assert.equal(native.action, 'elements/update-field-layout');
    assert.equal(native.headers['X-Craft-Namespace'], namespace);
    const nativeParams = new URLSearchParams(native.data);
    assert.equal(nativeParams.get(`${namespace}[elementId]`), '');
    assert.equal(nativeParams.get(`${namespace}[ownerId]`), '123');
    await page.evaluate(() => requests[0].reject(new Error('Request failed with status code 500')));
    await page.waitForTimeout(50);
    assert.deepEqual(errors.splice(0), ['Request failed with status code 500']);

    // Hyper's editor posts the link's owner context and the block's values to Hyper instead.
    await page.locator('#hyper-toggle').check();
    await page.waitForFunction(() => requests.length === 2);
    const hyper = await request(1);
    assert.equal(hyper.action, 'hyper/fields/content-block-field-layout');
    assert.equal(hyper.headers, undefined);
    assert.equal(hyper.cancelToken, true);
    assert.deepEqual(hyper.data, {
        hyperFieldId: 9, elementId: 42, inputContext: 'signed', fieldId: 7, siteId: 1, namespace,
        blockData: {fields: {toggle: '1'}}, visibleLayoutElements: {'tab-uid': ['toggle-uid']}, staticLayoutElements: {},
    });
    assert.equal(await page.evaluate(() => Craft.sendActionRequest === nativeSendActionRequest), true, 'Craft.sendActionRequest is restored');

    // Craft's editor applies the response, so the conditional field appears without saving.
    await respond(1, [
        {uid: 'toggle-uid', html: true, static: false},
        {uid: 'secret-uid', html: `<div data-layout-element="secret-uid"><input id="secret" name="${namespace}[fields][secret]" value="Shown"></div>`, static: false},
    ]);
    await page.waitForSelector('#hyper #secret');

    // ...and hides it again, posting the now-visible element and the revealed field's value.
    await page.locator('#hyper-toggle').uncheck();
    await page.waitForFunction(() => requests.length === 3);
    const hide = await request(2);
    assert.deepEqual(hide.data.blockData, {fields: {toggle: '', secret: 'Shown'}});
    assert.deepEqual(hide.data.visibleLayoutElements, {'tab-uid': ['toggle-uid', 'secret-uid']});
    await respond(2, [{uid: 'toggle-uid', html: true, static: false}, {uid: 'secret-uid', html: false, static: false}]);
    await page.waitForFunction(() => !document.querySelector('#hyper #secret'));
    assert.equal(await page.locator('#hyper [data-layout-element="secret-uid"][data-layout-element-placeholder]').count(), 1);

    // A newer change still cancels the superseded request, through the redirected request.
    await page.evaluate(() => { hyperEditor.updateFieldLayout(''); hyperEditor.updateFieldLayout(''); });
    await page.waitForFunction(() => requests.length === 5);
    assert.equal((await request(3)).action, 'hyper/fields/content-block-field-layout');
    await respond(4, [{uid: 'toggle-uid', html: true, static: false}, {uid: 'secret-uid', html: false, static: false}]);
    await page.waitForTimeout(50);

    // Craft's request function is never left redirected.
    assert.equal(await page.evaluate(() => Craft.sendActionRequest === nativeSendActionRequest), true);
    assert.deepEqual(errors, []);
    assert.deepEqual(await page.evaluate(() => requests.filter(request => request.error)), []);
    console.log(JSON.stringify({ok: true, scenarios: ['native Content Block refresh', 'Content Block inside a link', 'superseded refresh']}));
} finally {
    await browser.close();
}
