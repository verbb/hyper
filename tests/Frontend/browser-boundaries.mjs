// Real Chromium and production Hyper functions. Synthetic DOM, queued Craft requests,
// and a minimal form parser keep these tests independent of a running CP/database.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {build} from 'esbuild';
import {chromium, firefox, webkit} from 'playwright';
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..');
const craftPath = process.env.HYPER_CRAFT_PATH || [
    path.join(root, 'vendor/craftcms/cms'),
    path.join(root, '.cache/verbb-tests/app/vendor/craftcms/cms'),
].find(candidate => fs.existsSync(path.join(candidate, 'src/web/assets/cp/dist/cp.js.map')));
if (!craftPath) throw new Error('Run ddev test first or set HYPER_CRAFT_PATH to an installed Craft package.');
const cpMap = JSON.parse(fs.readFileSync(path.join(craftPath, 'src/web/assets/cp/dist/cp.js.map'), 'utf8'));
const editorSource = cpMap.sourcesContent[cpMap.sources.findIndex(name => name.endsWith('/ElementEditor.js'))];
const serializeStart = editorSource.indexOf('serializeForm: function (');
assert(serializeStart >= 0, 'Locate the installed Craft serializer rather than substituting a test implementation.');
const nativeSerializeForm = editorSource.slice(serializeStart, editorSource.indexOf('\n    /**', serializeStart))
    .trim().replace(/^serializeForm: /, '').replace(/,$/, '');
const source='./src/web/assets/field/src/js/input/';
const bundle=await build({stdin:{contents:`export * from './src/web/assets/field/src/js/globals';export * from '${source}embed';export * from '${source}clipboard';export * from '${source}serialize';export * from '${source}blockContent';export * from '${source}registry';export * from '${source}matrix';export * from '${source}elementEditor';export * from '${source}hostSerialization';export * from '${source}portalMutations';export * from '${source}craftUi';`,resolveDir:root},bundle:true,format:'iife',globalName:'Audit',write:false});
const browserType = {chromium, firefox, webkit}[process.env.HYPER_BROWSER || 'chromium'];
if (!browserType) throw new Error('Unsupported HYPER_BROWSER');
const browser=await browserType.launch({headless:true});
try {
    const page=await browser.newPage();
    await page.route('http://localhost/**',route=>route.fulfill({contentType:'text/html',body:'<div id="embed" class="hyper-embed-field"><input class="visible" value="https://example.test/old"><input type="hidden" class="link-embed-data" value=\'{"url":"https://example.test/old"}\'><span class="spinner hidden"></span><div class="hyper-embed-response"></div></div><div id="block"><div data-hyper-portal></div></div>'}));
    await page.goto('http://localhost/synthetic');
    await page.addScriptTag({path:path.join(craftPath,'src/web/assets/jquery/dist/jquery.js')});
    await page.evaluate(()=>{
        window.pending=[];window.posted={fields:{main:'edited'}};
        window.Craft={randomString:()=>crypto.randomUUID(),t:(_category,message)=>message,getActionUrl:(a,p)=>p,sendActionRequest:(m,p)=>new Promise((r,j)=>pending.push({p,r,j})),expandPostArray:()=>({hyperData:{row:posted}})};
        window.Garnish={getPostData:()=>({})};
    });
    await page.addScriptTag({content:bundle.outputFiles[0].text});
    const assetUploadBridge = await page.evaluate(() => {
        const original = {base: Garnish.Base, post: Garnish.getPostData, hyper: Craft.Hyper};
        const host = $('<div id="upload-bridge"></div>').appendTo(document.body);
        const site = $('<input id="upload-site">').appendTo(document.body);
        const params = {siteId: 2};
        const events = {};
        try {
            Garnish.Base = {extend(methods) {
                return function(...args) { methods.init.apply(this, args); };
            }};
            Audit.registerHyperGlobals();
            host.data('elementSelect', {
                settings: {uploadFolderId: 42},
                uploader: {setParams(value) { Object.assign(params, value); }},
                on(event, callback) { events[event] = callback; },
            });
            new Craft.Hyper.ElementSelect('#upload-bridge', '#upload-site');
            events.selectElements({elements: [{siteId: 2}]});
            const selectedSite = site.val();
            events.removeElements();
            // Ordinary selectors and permission-disabled uploads have no uploader.
            host.data('elementSelect', {settings: {}, on() {}});
            new Craft.Hyper.ElementSelect('#upload-bridge', '#upload-site');
            return {params, selectedSite, clearedSite: site.val()};
        } finally {
            host.remove(); site.remove();
            Garnish.Base = original.base; Garnish.getPostData = original.post; Craft.Hyper = original.hyper;
        }
    });
    assert.deepEqual(assetUploadBridge, {params: {siteId: 2, folderId: 42}, selectedSite: '2', clearedSite: ''});
    const deferredNamespace = await page.evaluate(() => Audit.resolveDeferredFieldJs(
        '<script id="__HYPER_INPUT_NAMESPACE__-hyper-entry-script">new Craft.BaseElementSelectInput({"id":"__HYPER_INPUT_NAMESPACE__-hyperData-row-entry","name":"__HYPER_INPUT_NAMESPACE__[hyperData][row][linkValue]","other":"fields[title]"});</script><script id="__HYPER_INPUT_NAMESPACE__-hyper-asset-script">new Craft.AssetSelectInput({"id":"__HYPER_INPUT_NAMESPACE__-hyperData-row-asset","name":"__HYPER_INPUT_NAMESPACE__[hyperData][row][assetValue]"});</script>',
        {
            inputNamePrefix: 'fields[contentBlocks][entries][uid:row][fields]',
            inputIdPrefix: 'fields-contentBlocks-entries-uid-row-fields',
        },
    ));
    assert.equal(deferredNamespace, '<script id="fields-contentBlocks-entries-uid-row-fields-hyper-entry-script">new Craft.BaseElementSelectInput({"id":"fields-contentBlocks-entries-uid-row-fields-hyperData-row-entry","name":"fields[contentBlocks][entries][uid:row][fields][hyperData][row][linkValue]","other":"fields[title]"});</script><script id="fields-contentBlocks-entries-uid-row-fields-hyper-asset-script">new Craft.AssetSelectInput({"id":"fields-contentBlocks-entries-uid-row-fields-hyperData-row-asset","name":"fields[contentBlocks][entries][uid:row][fields][hyperData][row][assetValue]"});</script>');
    // Nested Add/Paste controls settle after the parent's observer starts. Their
    // availability must not count as a content edit, but input state still must.
    const portalMutations = await page.evaluate(async () => {
        const portal = document.createElement('div');
        portal.innerHTML = '<button>Paste</button><pk-dropdown-item>Paste</pk-dropdown-item><div aria-busy="true"></div><input name="value" value="saved"><span>Before</span><vizy-editor><span>Loading</span></vizy-editor>';
        document.body.append(portal);
        const records = [];
        const observer = new MutationObserver(items => records.push(...items));
        observer.observe(portal, {attributes:true, childList:true, characterData:true, subtree:true});
        portal.querySelector('button').setAttribute('disabled', '');
        portal.querySelector('button').setAttribute('tabindex', '-1');
        portal.querySelector('pk-dropdown-item').setAttribute('disabled', '');
        portal.querySelector('div').removeAttribute('aria-busy');
        portal.querySelector('input').setAttribute('disabled', '');
        portal.querySelector('input').setAttribute('value', 'edited');
        portal.querySelector('span').firstChild.data = 'After';
        portal.append(document.createElement('input'));
        portal.querySelector('vizy-editor span').firstChild.data = 'Ready';
        portal.querySelector('vizy-editor').append(document.createElement('div'));
        await Promise.resolve();
        observer.disconnect();
        portal.remove();
        const wrapper = document.createElement('vizy-editor');
        wrapper.append(portal);
        return records.map(record => Audit.isPortalContentMutation(record, portal));
    });
    assert.deepEqual(portalMutations, [false, false, false, false, true, true, true, true, false, false]);
    const earlySiblingEdit = await page.evaluate(async () => {
        const form = document.createElement('form');
        form.innerHTML = '<input name="title" value="Saved"><div data-hyper-input></div>';
        document.body.append(form);
        const host = form.querySelector('[data-hyper-input]');
        let rawSnapshot = 'Saved';
        let dirtyChecks = 0;
        const editor = {
            serializeForm: () => $(form).serialize(), on() {}, pauseLevel: 0,
            pause: async function() { this.pauseLevel++; },
            resume: function() { this.pauseLevel--; },
            formObserver: { _serialize() { rawSnapshot = form.querySelector('input').value; } },
            checkForm: async function() {
                if (this.serializeForm() !== $(form).data('initialSerializedValue')) dirtyChecks++;
            },
        };
        $(form).data('elementEditor', editor).data('initialSerializedValue', $(form).serialize());
        await Audit.enqueueHyperFieldInit(host, () => { form.querySelector('input').value = 'Early edit'; });
        const result = {rawSnapshot, dirtyChecks, baseline:$(form).data('initialSerializedValue'), pauseLevel:editor.pauseLevel};
        form.remove();
        return result;
    });
    assert.equal(earlySiblingEdit.rawSnapshot, 'Early edit');
    assert.equal(earlySiblingEdit.dirtyChecks, 1);
    assert.equal(earlySiblingEdit.baseline, 'title=Saved');
    assert.equal(earlySiblingEdit.pauseLevel, 0);
    // Global Sets use Craft's full-page form without an Element Editor serializer.
    // Hyper must supply one early enough for unload checks and delta submissions.
    const globalForm = await page.evaluate(async () => {
        const form = document.createElement('form');
        form.innerHTML = '<input name="action" value="globals/save-content"><input data-hyper-store name="fields[links]" value="saved"><div data-hyper-input><input name="fields[hyperData][row][linkValue]" value="saved"></div>';
        document.body.append(form);
        const host = form.querySelector('[data-hyper-input]');
        const store = form.querySelector('[data-hyper-store]');
        const portal = host.querySelector('input');
        $(form).data('initialSerializedValue', $(form).serialize());
        const unregister = Audit.registerHyperInputSync(host, () => { store.value = portal.value; });
        try {
            const serializerBefore = typeof $(form).data('serializer');
            Audit.sanitizeElementEditorSerializedBaseline(form);
            Audit.wrapFormSerializer(form);
            const serializer = $(form).data('serializer');
            const baseline = $(form).data('initialSerializedValue');
            const untouched = serializer();
            portal.value = 'edited';
            const edited = serializer();

            // A host serializer can still arrive after Hyper's early fallback.
            const hostSerializer = () => `${$(form).serialize()}&extension=retained`;
            $(form).data('serializer', hostSerializer);
            portal.value = 'host-edit';
            await new Promise(resolve => setTimeout(resolve, 100));
            const activeSerializer = $(form).data('serializer');
            const composed = activeSerializer();

            return {serializerBefore, baseline, untouched, edited, composed, wrappedHost: activeSerializer !== hostSerializer};
        } finally {
            unregister();
            form.remove();
        }
    });
    assert.equal(globalForm.serializerBefore, 'undefined');
    assert.equal(globalForm.untouched, globalForm.baseline);
    assert.notEqual(globalForm.edited, globalForm.baseline);
    assert.equal(new URLSearchParams(globalForm.edited).get('fields[links]'), 'edited');
    assert(!new URLSearchParams(globalForm.edited).has('fields[hyperData][row][linkValue]'));
    assert.equal(new URLSearchParams(globalForm.composed).get('fields[links]'), 'host-edit');
    assert.equal(new URLSearchParams(globalForm.composed).get('extension'), 'retained');
    assert(!new URLSearchParams(globalForm.composed).has('fields[hyperData][row][linkValue]'));
    assert.equal(globalForm.wrappedHost, true);
    // Exercise Craft's actual serializer: it reads the form before emitting its event.
    // Direct save/autosave calls bypass the jQuery data('serializer') callback.
    const directSave = await page.evaluate((nativeSource) => {
        const form = document.createElement('form');
        form.innerHTML = '<input name="title" value="Untouched"><input name="action" value="entries/save-entry"><input name="redirect" value="destination"><input data-hyper-store name="fields[links]" value="old"><div data-hyper-input><input name="fields[hyperData][row][linkValue]" value="latest"></div>';
        document.body.append(form);
        const host = form.querySelector('[data-hyper-input]');
        const store = form.querySelector('[data-hyper-store]');
        const portal = host.querySelector('input');
        const listeners = new Map();
        let flushes = 0;
        const editor = {
            $container: $(form),
            settings: { isUnpublishedDraft: false },
            namespaceInputName: name => name,
            on(name, handler) {
                listeners.set(name, [...(listeners.get(name) || []), handler]);
            },
            trigger(name, event) {
                for (const handler of listeners.get(name) || []) handler(event);
            },
            serializeForm: (0, eval)(`(${nativeSource})`),
        };
        const oldEscapeRegex = Craft.escapeRegex;
        Craft.escapeRegex = value => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        $(form).data('elementEditor', editor);
        $(form).data('initialSerializedValue', 'baseline');
        editor.lastSerializedValue = 'last-saved';
        const unregister = Audit.registerHyperInputSync(host, () => {
            flushes++;
            store.value = portal.value;
        });
        try {
            Audit.ensureElementEditorSerializeHook(host);
            Audit.ensureElementEditorSerializeHook(host);
            editor.on('serializeForm', event => { event.data.serialized += '&extension=retained'; });
            const save = editor.serializeForm(false);
            portal.value = 'latest-autosave';
            const autosave = editor.serializeForm(true);
            return { save, autosave, flushes, baseline: $(form).data('initialSerializedValue'), lastSaved: editor.lastSerializedValue };
        } finally {
            unregister();
            form.remove();
            Craft.escapeRegex = oldEscapeRegex;
        }
    }, nativeSerializeForm);
    for (const [name, expected] of [['save', 'latest'], ['autosave', 'latest-autosave']]) {
        const params = new URLSearchParams(directSave[name]);
        assert.equal(params.get('fields[links]'), expected);
        assert.equal(params.get('title'), 'Untouched');
        assert.equal(params.get('extension'), 'retained');
        assert(!params.has('fields[hyperData][row][linkValue]'));
        assert.equal(params.has('action'), name === 'save');
        assert.equal(params.has('redirect'), name === 'save');
    }
    assert.equal(directSave.flushes, 2);
    assert.equal(directSave.baseline, 'baseline');
    assert.equal(directSave.lastSaved, 'last-saved');
    // Simulate an edit before deferred widget initialization, then a submit flush.
    await page.locator('.visible').fill('https://example.test/before-mount');
    await page.evaluate(()=>Audit.syncEmbedWidgets());
    assert.equal(JSON.parse(await page.locator('.link-embed-data').inputValue()).url,'https://example.test/before-mount');
    await page.locator('.visible').fill('https://example.test/first');
    assert.equal(JSON.parse(await page.locator('.link-embed-data').inputValue()).url,'https://example.test/first');
    await page.waitForFunction(()=>pending.length===1);
    await page.locator('.visible').fill('https://example.test/second');
    await page.evaluate(()=>pending[0].r({data:{data:{url:'https://example.test/first',title:'stale'},preview:'<iframe title="stale"></iframe>'}}));
    assert.equal(await page.locator('.hyper-embed-response iframe').count(),0);
    assert.equal(JSON.parse(await page.locator('.link-embed-data').inputValue()).url,'https://example.test/second');
    await page.waitForFunction(()=>pending.length===2);
    await page.evaluate(()=>pending[1].r({data:{data:{url:'https://example.test/second',title:'Current'},preview:'<iframe title="Current preview" sandbox="allow-scripts allow-same-origin allow-presentation" src="data:text/html,%3Cp%3EPreview%3C%2Fp%3E"></iframe>'}}));
    await page.waitForFunction(()=>JSON.parse(document.querySelector('.link-embed-data').value).title==='Current');
    assert.equal(await page.locator('.hyper-embed-response iframe').count(),1);
    assert.equal(await page.locator('.hyper-embed-response iframe').getAttribute('title'),'Current preview');
    assert.equal(await page.locator('.hyper-embed-response iframe').getAttribute('sandbox'),'allow-scripts allow-same-origin allow-presentation');
    await page.locator('.visible').fill('https://example.test/failed');
    assert.equal(await page.locator('.hyper-embed-response iframe').count(),0);
    await page.waitForFunction(()=>pending.length===3);
    await page.evaluate(()=>pending[2].j({response:{data:{message:'Provider unavailable'}}}));
    await page.waitForFunction(()=>document.querySelector('.hyper-embed-response pk-alert')?.getAttribute('heading')==='Preview unavailable');
    assert.equal(await page.locator('.hyper-embed-response pk-alert').textContent(),'Hyper couldn’t generate a preview for this URL. You can keep the link, or try another URL.Provider unavailable');
    assert.equal(await page.locator('.hyper-embed-response [slot="details"]').textContent(),'Provider unavailable');
    await page.locator('.visible').fill('https://example.test/retry');
    await page.waitForFunction(()=>pending.length===4);
    await page.evaluate(()=>pending[3].r({data:{data:{url:'https://example.test/retry'},preview:'<iframe title="Retry preview"></iframe>'}}));
    await page.waitForFunction(()=>document.querySelector('.hyper-embed-response iframe')?.title==='Retry preview');
    await page.locator('.visible').fill('https://example.test/clear');
    await page.waitForFunction(()=>pending.length===5);
    await page.locator('.visible').fill('');
    await page.evaluate(()=>pending[4].r({data:{data:{url:'https://example.test/clear'},preview:'<iframe title="Cleared preview"></iframe>'}}));
    assert.deepEqual(JSON.parse(await page.locator('.link-embed-data').inputValue()),{});
    assert.equal(await page.locator('.hyper-embed-response').textContent(),'');
    assert.equal(await page.locator('.hyper-embed-response iframe').count(),0);
    // Submit synchronization sees programmatic/widget changes even without input events.
    await page.evaluate(()=>{document.querySelector('.visible').value='https://example.test/submit';Audit.syncEmbedWidgets();});
    assert.equal(JSON.parse(await page.locator('.link-embed-data').inputValue()).url,'https://example.test/submit');
    const result=await page.evaluate(()=>{
        const link={id:'row',fields:{main:'old',advanced:'retain',related:[1,2]}};
        posted={fields:{main:'',related:[]}};
        const merged=Audit.mergeLinkWithBlockContent(link,document.querySelector('#block'));
        const opaque={linkTypeHandle:'gone',fields:{empty:[],zero:'00123'},extension:{null:null}};
        return {merged,opaque:Audit.serializeLinksForStore([{id:'row',unsupportedPayload:opaque}])[0]};
    });
    assert.deepEqual(result.merged.fields,{main:'',advanced:'retain',related:[]});
    assert.deepEqual(result.opaque,{linkTypeHandle:'gone',fields:{empty:[],zero:'00123'},extension:{null:null}});
    const nested = await page.evaluate(() => {
        const host = document.createElement('section');
        host.dataset.hyperInput = '';
        host.innerHTML = `<div data-hyper-links><div data-hyper-link data-link-id="outer"><div data-hyper-portal>
            <input name="fields[hyperData][outer][linkValue]" value="https://example.test/outer">
            <input id="nested-store" name="fields[hyperData][outer][fields][nested]" value="stale">
            <div data-hyper-input><div data-hyper-links><div data-hyper-link data-link-id="inner"><div data-hyper-portal>
                <input name="fields[hyperData][outer][fields][hyperData][inner][linkValue]" value="child edit">
            </div></div></div></div>
        </div></div></div>`;
        document.body.append(host);
        const getPost = Garnish.getPostData, expand = Craft.expandPostArray;
        Garnish.getPostData = node => Object.fromEntries([...node.querySelectorAll('input[name]')].map(n => [n.name,n.value]));
        Craft.expandPostArray = flat => {
            const tree = {};
            for (const [name,value] of Object.entries(flat)) {
                const keys = name.match(/[^\[\]]+/g);
                let node = tree;
                keys.forEach((key,i) => { if(i === keys.length-1) node[key]=value; else node=node[key] ||= {}; });
            }
            return tree;
        };
        const order=[];
        const inner=host.querySelector('[data-hyper-input]');
        const offOuter=Audit.registerHyperInputSync(host,()=>order.push(document.querySelector('#nested-store').value));
        const offInner=Audit.registerHyperInputSync(inner,()=>{document.querySelector('#nested-store').value='fresh';});
        Audit.syncAllHyperInputStores();
        const values=Audit.mergeLinksWithBlockContent(host.querySelector('[data-hyper-links]'),[{id:'outer'}]);
        const childValues=Audit.mergeLinksWithBlockContent(inner.querySelector('[data-hyper-links]'),[{id:'inner'}]);
        offOuter();offInner();host.remove();Garnish.getPostData=getPost;Craft.expandPostArray=expand;
        return {order,values,childValues};
    });
    assert.deepEqual(nested.order,['fresh']);
    assert.equal(nested.values.length,1);
    assert.equal(nested.childValues[0].linkValue,'child edit');
    assert.deepEqual(nested.values[0].fields,{nested:'fresh'});
    const initialization = await page.evaluate(async () => {
        const form=document.createElement('form');const host=document.createElement('div');form.append(host);document.body.append(form);
        const store = document.createElement('input'); store.value = 'old'; form.append(store);
        const editor={serializeForm(){return store.value;},on(){},pauseLevel:0,pause:async function(){this.pauseLevel++;},resume:function(){this.pauseLevel--;},formObserver:{_serialize(){}}};
        // Field scripts can run before Craft installs the editor on the form.
        Audit.ensureElementEditorSerializeHook(host);
        setTimeout(() => $(form).data('elementEditor',editor), 20);
        const unregister = Audit.registerHyperInputSync(host, () => { store.value = 'fresh'; });
        const calls=[];
        await Audit.enqueueHyperFieldInit(host,async()=>{calls.push('parent');setTimeout(()=>Audit.enqueueHyperFieldInit(host,()=>calls.push('late child')),20);});
        const serialized = editor.serializeForm();
        unregister();form.remove();return {calls,pauseLevel:editor.pauseLevel,serialized};
    });
    assert.deepEqual(initialization,{calls:['parent','late child'],pauseLevel:0,serialized:'fresh'});
    const matrixSnapshot = await page.evaluate(() => {
        const host=document.createElement('div');host.dataset.hyperInput='';
        host.innerHTML=`<div id="matrix-entry" data-base-input-name="hyperData[1000000000][fields][matrix][entries][uid:entry]">
            <input name="fields[hyperData][1000000000][fields][matrix][entries][uid:entry][type]" value="block">
            <input data-hyper-store name="fields[hyperData][1000000000][fields][matrix][entries][uid:entry][fields][nested]" value="canonical">
            <div data-hyper-input><input name="fields[hyperData][1000000000][fields][matrix][entries][uid:entry][fields][hyperData][1000000000][linkValue]" value="authoring"></div>
        </div>`;document.body.append(host);
        const post=Garnish.getPostData,expand=Craft.expandPostArray;
        Garnish.getPostData=node=>Object.fromEntries([...node.querySelectorAll('input[name]')].map(n=>[n.name,n.value]));
        Craft.expandPostArray=flat=>{const tree={};for(const [name,value] of Object.entries(flat)){const keys=name.match(/[^\[\]]+/g);let node=tree;keys.forEach((key,i)=>{if(i===keys.length-1)node[key]=value;else node=node[key]||={};});}return tree;};
        const result=Audit.matrixEntryData(host.firstElementChild);
        Garnish.getPostData=post;Craft.expandPostArray=expand;host.remove();return result;
    });
    assert.deepEqual(matrixSnapshot,{type:'block',fields:{nested:'canonical'}});
    const parentSerialization=await page.evaluate(()=>{
        const host=document.createElement('div');
        host.innerHTML='<input name="native" value="keep"><input data-hyper-store name="links" value="canonical"><div data-hyper-input><div data-hyper-portal><input name="hyperData[1000000000][linkValue]" value="authoring"><input name="hyperData[1000000000][assets][]" value="42"></div></div>';
        document.body.append(host);
        const original=Garnish.getPostData;
        Garnish.getPostData=node=>Object.fromEntries([...node.querySelectorAll('input[name]')].map(n=>[n.name.replace(/\[\]$/, '[0]'),n.value]));
        Audit.registerHostSerialization();
        const parent=Garnish.getPostData(host),own=Garnish.getPostData(host.querySelector('[data-hyper-portal]'));
        Garnish.getPostData=original;host.remove();return {parent,own};
    });
    assert.deepEqual(parentSerialization.parent,{native:'keep',links:'canonical'});
    assert.equal(parentSerialization.own['hyperData[1000000000][linkValue]'],'authoring');
    assert.equal(parentSerialization.own['hyperData[1000000000][assets][0]'],'42');
    const pasted=await page.evaluate(async()=>{
        const original={uid:'source',linkTypeHandle:'url',linkValue:'https://example.test'};
        let clip=Audit.buildClipboardPayload(original,'Url');Audit.writeClipboard(clip);
        const copies=await Promise.all([Audit.reserveClipboardPaste(clip),Audit.reserveClipboardPaste(clip)]);
        clip=Audit.buildClipboardPayload(original,'Url',{preserveUid:true});Audit.writeClipboard(clip);
        const cuts=await Promise.all([Audit.reserveClipboardPaste(clip),Audit.reserveClipboardPaste(clip)]);
        // An old failed reservation must not restore a move consumed by a later paste.
        await cuts[0].rollback();
        const third=await Audit.reserveClipboardPaste(clip);
        return {copyUids:copies.map(x=>x.seed.uid),cutUids:[...cuts.map(x=>x.seed.uid),third.seed.uid]};
    });
    assert.equal(new Set(pasted.copyUids).size,2);assert(!pasted.copyUids.includes('source'));
    assert.equal(new Set(pasted.cutUids).size,3);assert.equal(pasted.cutUids.filter(x=>x==='source').length,1);
    // Copy keeps the native single/bulk selection behavior on both Craft API shapes.
    const matrixCopies = await page.evaluate(() => {
        let entryMethods;
        const original = {matrix:Craft.MatrixInput,cp:Craft.cp,t:Craft.t,post:Garnish.getPostData,expand:Craft.expandPostArray};
        const host=document.createElement('div');
        host.innerHTML='<div data-base-input-name="entries[a]" data-type-id="1" data-copy-id="a"></div><div data-base-input-name="entries[b]" data-type-id="1" data-copy-id="b"></div><button data-action="copy"></button>';
        document.body.append(host);
        const [a,b]=host.querySelectorAll('[data-copy-id]');
        Craft.MatrixInput={Entry:{extend(methods){entryMethods=methods;return this;}},extend(methods){return class {constructor(){Object.assign(this,methods);}base(){}on(){}};}};
        Craft.cp={displaySuccess(){},displayError(message){throw new Error(message);}};
        Craft.t=(_category,message)=>message;
        Garnish.getPostData=node=>({id:node.dataset.copyId});
        Craft.expandPostArray=({id})=>({entries:{[id]:{title:id}}});
        const matrix=Audit.createMatrixInput();
        matrix.entrySelect={totalSelected:2,isSelected:()=>true,getSelectedItems:()=>$( [a,b] )};
        const entry={matrix,$container:$(a),actionDisclosure:{hide(){}}};
        const copy=()=>{entryMethods.onActionSelect.call(entry,host.querySelector('button'));return JSON.parse(localStorage.getItem('hyper.matrixClipboard.v1')).map(row=>row.data.title);};
        try {
            const legacyBulk=copy();
            matrix.entrySelect.isSelected=()=>false;
            const legacySingle=copy();
            entry.bulkActionMode=()=>true;
            const currentBulk=copy();
            entry.bulkActionMode=()=>false;
            const currentSingle=copy();
            return {legacyBulk,legacySingle,currentBulk,currentSingle};
        } finally {
            matrix.destroy();host.remove();localStorage.removeItem('hyper.matrixClipboard.v1');
            Craft.MatrixInput=original.matrix;Craft.cp=original.cp;Craft.t=original.t;Garnish.getPostData=original.post;Craft.expandPostArray=original.expand;
        }
    });
    assert.deepEqual(matrixCopies,{legacyBulk:['a','b'],legacySingle:['a'],currentBulk:['a','b'],currentSingle:['a']});
    // Removal cancels the pending debounce; remount creates one request, no stale handler.
    const before=await page.evaluate(()=>{window.removed=document.querySelector('#embed');removed.remove();return pending.length;});
    await page.waitForTimeout(600);
    assert.equal(await page.evaluate(()=>pending.length),before);
    await page.evaluate(()=>{document.body.append(removed);Audit.mountEmbed(removed);});
    await page.locator('.visible').fill('https://example.test/remount');
    await page.waitForFunction(n=>pending.length===n+1,before);
    assert.equal(await page.evaluate(()=>pending.length),before+1);
    console.log(JSON.stringify({ok:true,scenarios:['deferred Matrix namespace','nested initialization chrome','Global Set form serialization','direct Craft save and autosave','immediate URL','response race','live preview','preview failure and recovery','clear race','submit sync','partial fields','opaque record','concurrent copy/cut','removed debounce','remount','nested namespace','child-before-parent submit','late nested initialization','Matrix clipboard portal filtering','parent editor canonical-store isolation']}));
} finally {await browser.close();}

await import('./input-lifecycle.mjs');

await import('./settings-layout.mjs');

await import('./immediate-input.mjs');

await import('./deferred-portal.mjs');

await import('./nested-templates.mjs');

await import('./nested-input.mjs');

await import('./nested-widgets.mjs');

await import('./editable-table-order.mjs');

await import('./input-capacity.mjs');

await import('./sortable-lifecycle.mjs');

await import('./bulk-recovery.mjs');

await import("./conditional-layout.mjs");

await import('./serialize-empty-values.mjs');

await import('./neo-input.mjs');
await import('./content-block-editor.mjs');
