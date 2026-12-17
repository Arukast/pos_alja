export const ELEMENT_NODE = 1;
export const TEXT_NODE = 3;
export const COMMENT_NODE = 8;
export const DOCUMENT_NODE = 9;
export const DOCUMENT_FRAGMENT_NODE = 11;

export interface MiniDomEvent {
    type: string;
    bubbles?: boolean;
    cancelable?: boolean;
    defaultPrevented?: boolean;
    cancelBubble?: boolean;
    target?: MiniNode | null;
    currentTarget?: MiniNode | null;
    eventPhase?: number;
    [key: string]: unknown;
}

interface StoredListener {
    listener: (event: MiniDomEvent) => void;
    capture: boolean;
}

class ListenerStore {
    private readonly listeners = new Map<string, StoredListener[]>();

    public add(type: string, listener: unknown, options?: unknown): void {
        if (typeof listener !== 'function') {
            return;
        }

        const capture = typeof options === 'boolean'
            ? options
            : Boolean((options as { capture?: boolean } | null | undefined)?.capture);
        const entries = this.listeners.get(type) ?? [];

        entries.push({ listener: listener as (event: MiniDomEvent) => void, capture });
        this.listeners.set(type, entries);
    }

    public remove(type: string, listener: unknown, options?: unknown): void {
        const entries = this.listeners.get(type);

        if (!entries) {
            return;
        }

        const capture = typeof options === 'boolean'
            ? options
            : Boolean((options as { capture?: boolean } | null | undefined)?.capture);

        this.listeners.set(
            type,
            entries.filter((entry) => entry.listener !== listener || entry.capture !== capture)
        );
    }

    public entries(type: string): StoredListener[] {
        return this.listeners.get(type) ?? [];
    }
}

class MiniStyle {
    public cssText = '';
    [key: string]: unknown;

    public setProperty(name: string, value: string): void {
        this[name] = value;
    }

    public removeProperty(name: string): string {
        const previous = String(this[name] ?? '');
        delete this[name];

        return previous;
    }

    public getPropertyValue(name: string): string {
        return String(this[name] ?? '');
    }
}

export class MiniNode {
    public readonly nodeType: number;
    public readonly nodeName: string;
    public ownerDocument: MiniDocument;
    public parentNode: MiniNode | null = null;
    public childNodes: MiniNode[] = [];
    public nodeValue: string | null = null;
    public readonly listeners = new ListenerStore();

    public constructor(nodeType: number, nodeName: string, ownerDocument: MiniDocument) {
        this.nodeType = nodeType;
        this.nodeName = nodeName;
        this.ownerDocument = ownerDocument;
    }

    public get firstChild(): MiniNode | null {
        return this.childNodes[0] ?? null;
    }

    public get lastChild(): MiniNode | null {
        return this.childNodes[this.childNodes.length - 1] ?? null;
    }

    public get nextSibling(): MiniNode | null {
        if (!this.parentNode) {
            return null;
        }

        const index = this.parentNode.childNodes.indexOf(this);

        return index >= 0 ? (this.parentNode.childNodes[index + 1] ?? null) : null;
    }

    public get previousSibling(): MiniNode | null {
        if (!this.parentNode) {
            return null;
        }

        const index = this.parentNode.childNodes.indexOf(this);

        return index > 0 ? (this.parentNode.childNodes[index - 1] ?? null) : null;
    }

    public get isConnected(): boolean {
        return nodeAncestors(this).some((node) => node.nodeType === DOCUMENT_NODE);
    }

    public get data(): string | null {
        return this.nodeValue;
    }

    public set data(value: string | null) {
        this.nodeValue = value;
    }

    public get textContent(): string {
        if (this.nodeType === TEXT_NODE || this.nodeType === COMMENT_NODE) {
            return this.nodeValue ?? '';
        }

        return this.childNodes.map((child) => child.textContent).join('');
    }

    public set textContent(value: string | null) {
        this.childNodes.forEach((child) => {
            child.parentNode = null;
        });
        this.childNodes = [];

        if (value) {
            this.appendChild(this.ownerDocument.createTextNode(String(value)));
        }
    }

    public appendChild<T extends MiniNode>(child: T): T {
        if (child.parentNode) {
            child.parentNode.removeChild(child);
        }

        child.parentNode = this;
        this.childNodes.push(child);

        return child;
    }

    public insertBefore<T extends MiniNode>(child: T, reference: MiniNode | null): T {
        if (!reference) {
            return this.appendChild(child);
        }

        if (child.parentNode) {
            child.parentNode.removeChild(child);
        }

        const index = this.childNodes.indexOf(reference);

        if (index < 0) {
            return this.appendChild(child);
        }

        child.parentNode = this;
        this.childNodes.splice(index, 0, child);

        return child;
    }

    public removeChild<T extends MiniNode>(child: T): T {
        const index = this.childNodes.indexOf(child);

        if (index >= 0) {
            this.childNodes.splice(index, 1);
            child.parentNode = null;
        }

        return child;
    }

    public replaceChild<T extends MiniNode>(newChild: T, oldChild: MiniNode): T {
        const index = this.childNodes.indexOf(oldChild);

        if (index < 0) {
            return this.appendChild(newChild);
        }

        if (newChild.parentNode) {
            newChild.parentNode.removeChild(newChild);
        }

        oldChild.parentNode = null;
        newChild.parentNode = this;
        this.childNodes[index] = newChild;

        return oldChild as unknown as T;
    }

    public contains(other: MiniNode | null): boolean {
        let current = other;

        while (current) {
            if (current === this) {
                return true;
            }

            current = current.parentNode;
        }

        return false;
    }

    public getRootNode(): MiniNode {
        const ancestors = nodeAncestors(this);

        return ancestors[ancestors.length - 1] ?? this;
    }

    public remove(): void {
        this.parentNode?.removeChild(this);
    }

    public addEventListener(type: string, listener: unknown, options?: unknown): void {
        this.listeners.add(type, listener, options);
    }

    public removeEventListener(type: string, listener: unknown, options?: unknown): void {
        this.listeners.remove(type, listener, options);
    }

    public dispatchEvent(event: MiniDomEvent): boolean {
        if (!event.preventDefault) {
            event.preventDefault = () => {
                event.defaultPrevented = true;
            };
        }

        if (!event.stopPropagation) {
            event.stopPropagation = () => {
                event.cancelBubble = true;
            };
        }

        const path = nodeAncestors(this);

        event.target = this;

        const invoke = (node: MiniNode, capture: boolean): void => {
            event.currentTarget = node;

            for (const entry of node.listeners.entries(event.type)) {
                if (entry.capture !== capture) {
                    continue;
                }

                entry.listener(event);

                if (event.cancelBubble) {
                    return;
                }
            }
        };

        for (let index = path.length - 1; index >= 0; index -= 1) {
            const node = path[index];

            if (node) {
                invoke(node, true);
            }

            if (event.cancelBubble) {
                return !event.defaultPrevented;
            }
        }

        for (const node of path) {
            invoke(node, false);

            if (event.cancelBubble) {
                break;
            }
        }

        return !event.defaultPrevented;
    }
}

function nodeAncestors(node: MiniNode): MiniNode[] {
    const path: MiniNode[] = [];
    let current: MiniNode | null = node;

    while (current) {
        path.push(current);
        current = current.parentNode;
    }

    return path;
}

export class MiniElement extends MiniNode {
    public readonly tagName: string;
    public readonly localName: string;
    public namespaceURI: string | null = null;
    public attributes = new Map<string, string>();
    public className = '';
    public id = '';
    public title = '';
    public href = '';
    public src = '';
    public rel = '';
    public type = '';
    public name = '';
    public value = '';
    public defaultValue = '';
    public checked = false;
    public defaultChecked = false;
    public selected = false;
    public disabled = false;
    public multiple = false;
    public required = false;
    public open = false;
    public tabIndex = -1;
    public readOnly = false;
    public placeholder = '';
    public style = new MiniStyle();
    public dataset: Record<string, string> = {};

    public constructor(tagName: string, ownerDocument: MiniDocument) {
        super(ELEMENT_NODE, tagName.toUpperCase(), ownerDocument);
        this.tagName = tagName.toUpperCase();
        this.localName = tagName.toLowerCase();
    }

    public get options(): MiniElement[] {
        return querySelectorAll(this, 'option') as MiniElement[];
    }

    public get classList(): {
        contains: (token: string) => boolean;
        add: (...tokens: string[]) => void;
        remove: (...tokens: string[]) => void;
        toggle: (token: string, force?: boolean) => boolean;
    } {
        const tokens = (): string[] => this.className.split(/\s+/).filter(Boolean);
        const write = (values: string[]): void => {
            this.className = values.join(' ');
        };

        return {
            contains: (token: string): boolean => tokens().includes(token),
            add: (...newTokens: string[]): void => {
                write([...new Set([...tokens(), ...newTokens])]);
            },
            remove: (...removed: string[]): void => {
                write(tokens().filter((token) => !removed.includes(token)));
            },
            toggle: (token: string, force?: boolean): boolean => {
                const present = tokens().includes(token);
                const next = force ?? !present;

                if (next && !present) {
                    write([...tokens(), token]);
                } else if (!next && present) {
                    write(tokens().filter((value) => value !== token));
                }

                return next;
            },
        };
    }

    public get innerHTML(): string {
        return this.textContent;
    }

    public set innerHTML(value: string) {
        this.textContent = value;
    }

    public setAttribute(name: string, value: unknown): void {
        const stringValue = String(value);
        const lower = name.toLowerCase();

        this.attributes.set(lower, stringValue);

        if (lower === 'class') {
            this.className = stringValue;
        } else if (lower === 'id') {
            this.id = stringValue;
        } else if (lower === 'title') {
            this.title = stringValue;
        } else if (lower === 'href') {
            this.href = stringValue;
        } else if (lower === 'src') {
            this.src = stringValue;
        } else if (lower === 'rel') {
            this.rel = stringValue;
        } else if (lower === 'type') {
            this.type = stringValue;
        } else if (lower === 'name') {
            this.name = stringValue;
        } else if (lower === 'value') {
            this.value = stringValue;
        } else if (lower === 'placeholder') {
            this.placeholder = stringValue;
        } else if (lower === 'checked') {
            this.checked = true;
        } else if (lower === 'selected') {
            this.selected = true;
        } else if (lower === 'disabled') {
            this.disabled = true;
        } else if (lower === 'required') {
            this.required = true;
        } else if (lower === 'multiple') {
            this.multiple = true;
        } else if (lower === 'open') {
            this.open = true;
        } else if (lower === 'readonly') {
            this.readOnly = true;
        }
    }

    public getAttribute(name: string): string | null {
        const lower = name.toLowerCase();

        if (this.attributes.has(lower)) {
            return this.attributes.get(lower) ?? null;
        }

        if (lower === 'class') {
            return this.className || null;
        }

        if (lower === 'id') {
            return this.id || null;
        }

        return null;
    }

    public removeAttribute(name: string): void {
        const lower = name.toLowerCase();

        this.attributes.delete(lower);

        if (lower === 'class') {
            this.className = '';
        } else if (lower === 'id') {
            this.id = '';
        } else if (lower === 'checked') {
            this.checked = false;
        } else if (lower === 'selected') {
            this.selected = false;
        } else if (lower === 'disabled') {
            this.disabled = false;
        } else if (lower === 'required') {
            this.required = false;
        } else if (lower === 'multiple') {
            this.multiple = false;
        } else if (lower === 'open') {
            this.open = false;
        } else if (lower === 'readonly') {
            this.readOnly = false;
        }
    }

    public focus(): void {
        this.ownerDocument.activeElement = this;
    }

    public blur(): void {
        if (this.ownerDocument.activeElement === this) {
            this.ownerDocument.activeElement = this.ownerDocument.body;
        }
    }

    public scrollIntoView(): void {
        // Layout is not modelled by the test DOM.
    }

    public getBoundingClientRect(): Record<string, number> {
        return {
            x: 0,
            y: 0,
            top: 0,
            left: 0,
            right: 0,
            bottom: 0,
            width: 0,
            height: 0,
        };
    }

    public showModal(): void {
        this.open = true;
    }

    public close(): void {
        this.open = false;
    }

    public querySelector(selector: string): MiniNode | null {
        return querySelector(this, selector);
    }

    public querySelectorAll(selector: string): MiniNode[] {
        return querySelectorAll(this, selector);
    }
}

function matchesSelector(node: MiniNode, selector: string): boolean {
    if (!(node instanceof MiniElement)) {
        return false;
    }

    let rest = selector.trim();

    if (!rest.startsWith('#') && !rest.startsWith('.') && !rest.startsWith('[')) {
        const tagMatch = /^[a-zA-Z][a-zA-Z0-9-]*/.exec(rest);

        if (tagMatch) {
            if (node.localName !== tagMatch[0].toLowerCase()) {
                return false;
            }

            rest = rest.slice(tagMatch[0].length);
        }
    }

    if (rest === '') {
        return true;
    }

    if (rest.startsWith('#')) {
        return node.id === rest.slice(1);
    }

    if (rest.startsWith('.')) {
        return node.className.split(/\s+/).includes(rest.slice(1));
    }

    if (rest.startsWith('[')) {
        const match = /^\[([^=\]]+)(?:=(?:"([^"]*)"|'([^']*)'|([^\]]*)))?\]$/.exec(rest);

        if (!match) {
            return false;
        }

        const name = match[1] ?? '';
        const expected = match[2] ?? match[3] ?? match[4];

        if (expected === undefined) {
            return node.getAttribute(name) !== null;
        }

        if (name.toLowerCase() === 'placeholder') {
            return node.placeholder === expected;
        }

        if (name.toLowerCase() === 'type') {
            return node.type === expected;
        }

        return node.getAttribute(name) === expected;
    }

    return false;
}

function querySelectorAll(root: MiniNode, selector: string): MiniNode[] {
    const matches: MiniNode[] = [];
    const queue = [...root.childNodes];

    while (queue.length > 0) {
        const node = queue.shift();

        if (!node) {
            continue;
        }

        if (matchesSelector(node, selector)) {
            matches.push(node);
        }

        queue.push(...node.childNodes);
    }

    return matches;
}

function querySelector(root: MiniNode, selector: string): MiniNode | null {
    return querySelectorAll(root, selector)[0] ?? null;
}

class MiniDocument extends MiniNode {
    public readonly documentElement: MiniElement;
    public readonly head: MiniElement;
    public readonly body: MiniElement;
    public activeElement: MiniElement;
    public defaultView: MiniWindow | null = null;
    public compatMode = 'CSS1Compat';
    public documentMode: undefined = undefined;
    public oninput: (() => void) | null = null;

    public constructor() {
        super(DOCUMENT_NODE, '#document', undefined as unknown as MiniDocument);
        this.ownerDocument = this;

        this.documentElement = new MiniElement('html', this);
        this.head = new MiniElement('head', this);
        this.body = new MiniElement('body', this);
        this.documentElement.appendChild(this.head);
        this.documentElement.appendChild(this.body);
        this.appendChild(this.documentElement);
        this.activeElement = this.body;
    }

    public createElement(tagName: string): MiniElement {
        return new MiniElement(tagName, this);
    }

    public createElementNS(namespaceURI: string | null, tagName: string): MiniElement {
        const element = new MiniElement(tagName, this);
        element.namespaceURI = namespaceURI;

        return element;
    }

    public createTextNode(text: string): MiniNode {
        const node = new MiniNode(TEXT_NODE, '#text', this);
        node.nodeValue = String(text);

        return node;
    }

    public createComment(text: string): MiniNode {
        const node = new MiniNode(COMMENT_NODE, '#comment', this);
        node.nodeValue = String(text);

        return node;
    }

    public createDocumentFragment(): MiniNode {
        return new MiniNode(DOCUMENT_FRAGMENT_NODE, '#document-fragment', this);
    }

    public querySelector(selector: string): MiniNode | null {
        return querySelector(this, selector);
    }

    public querySelectorAll(selector: string): MiniNode[] {
        return querySelectorAll(this, selector);
    }
}

class MiniWindow {
    public readonly document: MiniDocument;
    public readonly navigator = { userAgent: 'mini-dom' };
    public readonly location = { href: 'http://localhost/', pathname: '/', search: '', hash: '' };
    public readonly innerWidth = 1024;
    public readonly innerHeight = 768;
    public readonly scrollX = 0;
    public readonly scrollY = 0;
    public self: MiniWindow = this;
    public top: MiniWindow = this;
    public event: MiniDomEvent | undefined = undefined;
    public readonly HTMLIFrameElement = class MiniHTMLIFrameElement {};
    private readonly listeners = new ListenerStore();

    public constructor(document: MiniDocument) {
        this.document = document;
    }

    public addEventListener(type: string, listener: unknown, options?: unknown): void {
        this.listeners.add(type, listener, options);
    }

    public removeEventListener(type: string, listener: unknown, options?: unknown): void {
        this.listeners.remove(type, listener, options);
    }

    public dispatchEvent(event: MiniDomEvent): boolean {
        for (const entry of this.listeners.entries(event.type)) {
            if (!entry.capture) {
                entry.listener(event);
            }
        }

        return !event.defaultPrevented;
    }

    public getComputedStyle(): MiniStyle {
        return new MiniStyle();
    }

    public setTimeout = globalThis.setTimeout;
    public clearTimeout = globalThis.clearTimeout;
    public setInterval = globalThis.setInterval;
    public clearInterval = globalThis.clearInterval;

    public requestAnimationFrame(callback: (time: number) => void): ReturnType<typeof setTimeout> {
        return setTimeout(() => callback(Date.now()), 0);
    }

    public cancelAnimationFrame(id: ReturnType<typeof setTimeout>): void {
        clearTimeout(id);
    }

    public scrollTo(): void {
        // Layout is not modelled by the test DOM.
    }
}

export interface MiniDom {
    document: MiniDocument;
    window: MiniWindow;
    createContainer: () => MiniElement;
}

export function installMiniDom(): MiniDom {
    const document = new MiniDocument();
    const window = new MiniWindow(document);
    document.defaultView = window;

    const globals = globalThis as unknown as Record<string, unknown>;
    globals.window = window;
    globals.document = document;
    globals.Node = MiniNode;
    globals.Element = MiniElement;
    globals.HTMLElement = MiniElement;
    globals.SVGElement = MiniElement;
    globals.getComputedStyle = () => new MiniStyle();
    globals.IS_REACT_ACT_ENVIRONMENT = true;
    globals.requestAnimationFrame = window.requestAnimationFrame.bind(window);
    globals.cancelAnimationFrame = window.cancelAnimationFrame.bind(window);
    globals.MutationObserver = class {
        public observe(): void {
            // No-op for the test DOM.
        }

        public disconnect(): void {
            // No-op for the test DOM.
        }

        public takeRecords(): [] {
            return [];
        }
    };

    return {
        document,
        window,
        createContainer: () => {
            const container = document.createElement('div');
            document.body.appendChild(container);

            return container;
        },
    };
}

export function fireEvent(
    target: MiniNode,
    type: string,
    init: Partial<MiniDomEvent> = {}
): boolean {
    const event: MiniDomEvent = {
        bubbles: true,
        cancelable: true,
        timeStamp: Date.now(),
        isTrusted: true,
        ...init,
        type,
    };

    event.defaultPrevented = false;
    event.preventDefault = () => {
        event.defaultPrevented = true;
    };
    event.stopPropagation = () => {
        event.cancelBubble = true;
    };
    event.stopImmediatePropagation = () => {
        event.cancelBubble = true;
    };
    event.persist = () => undefined;
    event.isDefaultPrevented = () => Boolean(event.defaultPrevented);
    event.isPropagationStopped = () => Boolean(event.cancelBubble);

    return target.dispatchEvent(event);
}

export function inputValue(element: MiniElement, value: string): boolean {
    element.value = value;

    return fireEvent(element, 'input', { data: value });
}

export function clickElement(element: MiniElement): boolean {
    if (element.localName === 'input' && element.type === 'checkbox') {
        element.checked = !element.checked;
    }

    return fireEvent(element, 'click', { button: 0, detail: 1 });
}
