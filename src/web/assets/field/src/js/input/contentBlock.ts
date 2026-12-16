import { matrixEntryData } from './matrix';

const nativeAction = 'elements/update-field-layout';

// Craft's editor class is untyped, like its Matrix input, so overrides can call `this.base()`.
let JsonContentBlockEditor: any = null;

// Content Blocks inside a link remain part of its JSON value. Hyper stops them saving, so
// Craft renders them without an element ID, and Craft's editor posts that empty ID to
// `elements/update-field-layout` on every change, which fails. Their conditional fields
// then never show or hide until the entry is saved and reloaded.
export function createContentBlockEditor(...args: unknown[]): unknown {
    const nativeEditor = (Craft as any).ContentBlockEditor;

    // Craft's editor class is internal. If it changes, keep native behaviour rather
    // than throwing for every Content Block field inside a link.
    if (typeof nativeEditor?.extend !== 'function') {
        console.warn('[Hyper] Craft.ContentBlockEditor is unavailable; Content Block fields inside links use native requests.');
        return new nativeEditor(...args);
    }

    if (!JsonContentBlockEditor) {
        JsonContentBlockEditor = nativeEditor.extend({
            updateFieldLayout(data: string) {
                const root = this.$container.closest('[data-hyper-input]')[0] as HTMLElement | undefined;
                const context = root ? JSON.parse(root.dataset.hyperInputConfig || '{}').settings || {} : {};
                const hyperData = {
                    hyperFieldId: context.fieldId,
                    elementId: context.elementId,
                    inputContext: context.inputContext,
                    fieldId: this.settings.fieldId,
                    siteId: this.settings.siteId,
                    namespace: this.settings.baseInputName,
                    blockData: matrixEntryData(this.$container[0], this.settings.baseInputName),
                    visibleLayoutElements: this.settings.visibleLayoutElements,
                    staticLayoutElements: this.settings.staticLayoutElements,
                };

                // Craft sends its request before its first `await`, so redirect only that request
                // to Hyper, which rebuilds the block from the link's values. Craft's editor still
                // cancels superseded requests and applies the response as it does for other blocks.
                const craft = Craft as any;
                const sendActionRequest = craft.sendActionRequest;
                craft.sendActionRequest = (method: string, action: string, options: Record<string, any> = {}) => {
                    if (action !== nativeAction) return sendActionRequest.call(craft, method, action, options);
                    return sendActionRequest.call(craft, method, 'hyper/fields/content-block-field-layout', {
                        cancelToken: options.cancelToken,
                        data: hyperData,
                    });
                };

                try {
                    return this.base(data);
                } finally {
                    craft.sendActionRequest = sendActionRequest;
                }
            },
        });
    }

    return new JsonContentBlockEditor(...args);
}
