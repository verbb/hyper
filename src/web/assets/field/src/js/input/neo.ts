type NeoGlobal = {
    // Neo's Garnish class. Untyped, like Craft's, so overrides can call `this.base()`.
    Input?: any;
    inputs?: unknown[];
    createInput(settings?: Record<string, unknown>): unknown;
};

let JsonNeoInput: any = null;

// Neo inputs inside a link remain part of its JSON value, like Matrix entries. Neo takes
// its owner from the page's element editor, so without this it saves new blocks as drafts
// of the entry being edited (which the link then can't save) and looks its field up in
// the entry's own layout on every autosave, which fails.
export function createNeoInput(settings: Record<string, unknown> = {}): unknown {
    const neo = (window as unknown as { Neo: NeoGlobal }).Neo;

    const inputs = neo.inputs;

    // Neo's input class is internal. If it changes, keep native Neo behaviour
    // rather than throwing for every Neo field inside a link.
    if (typeof neo.Input?.extend !== 'function' || !Array.isArray(inputs)) {
        console.warn('[Hyper] Neo.Input is unavailable; Neo fields inside links use native requests.');
        return neo.createInput(settings);
    }

    if (!JsonNeoInput) {
        JsonNeoInput = neo.Input.extend({
            // Pause and resume the parent editor as usual, but never report its element as the
            // blocks' owner, and never draft the link as an element.
            getElementEditor() {
                const editor = this.base();
                if (!editor) return editor;
                this.hyperElementEditor ??= new Proxy(editor, {
                    get(target, property) {
                        if (property === 'settings') return {...target.settings, elementId: null};
                        if (property === 'setFormValue') return async () => {};
                        const value = Reflect.get(target, property, target);
                        return typeof value === 'function' ? value.bind(target) : value;
                    },
                });
                return this.hyperElementEditor;
            },
            // Neo refreshes block field conditions after each autosave by finding its field in the
            // edited element's layout, which fails for a field in a link layout.
            _registerStateUpdate() {},
        });

        // Neo also falls back to the page's entry ID input and to the rendered settings, where a
        // link has no element ID. Without an owner, Neo renders new blocks without saving them.
        Object.defineProperty(JsonNeoInput.prototype, '_ownerId', {
            configurable: true,
            get: () => null,
            set: () => {},
        });
    }

    // Mirrors `Neo.createInput()`, which constructs its own class.
    const input = new JsonNeoInput(settings);
    inputs.push(input);
    input.on('destroy', () => {
        const index = inputs.indexOf(input);
        if (index >= 0) inputs.splice(index, 1);
    });

    return input;
}
