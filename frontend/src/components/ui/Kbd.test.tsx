import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Kbd } from './Kbd';

describe('Kbd', () => {
    it('renders children in a kbd element with the literal design-system classes', () => {
        const html = renderToStaticMarkup(<Kbd>/</Kbd>);

        expect(html).toMatch(/^<kbd[^>]*>/);
        expect(html).toContain(
            'inline-flex h-5 min-w-5 items-center justify-center rounded-control border border-outline bg-surface-container px-1.5 font-mono text-mono-sm leading-none text-on-surface-variant'
        );
        expect(html).toContain('>/</kbd>');
    });

    it('exposes the label as sr-only text and title, never as aria-label on kbd (axe aria-prohibited-attr)', () => {
        const label = 'Pintasan / atau Ctrl+K untuk fokus ke pencarian';
        const html = renderToStaticMarkup(<Kbd label={label}>/</Kbd>);

        expect(html).not.toContain('aria-label=');
        expect(html).toContain(`title="${label}"`);
        expect(html).toContain('aria-hidden="true">/</span>');
        expect(html).toContain(`<span class="sr-only">${label}</span>`);
    });

    it('merges a caller className', () => {
        const html = renderToStaticMarkup(<Kbd className="text-on-surface">F2</Kbd>);

        expect(html).toContain('text-on-surface');
        expect(html).toContain('>F2</kbd>');
    });
});
