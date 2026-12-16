import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Checkbox } from './Checkbox';

describe('Checkbox checked and focus states', () => {
    it('renders a visible checked state on the primary token instead of white-on-white', () => {
        const html = renderToStaticMarkup(<Checkbox label="Ingat saya" checked readOnly />);

        expect(html).toContain('checked:bg-primary');
        expect(html).toContain('checked:border-primary');
        expect(html).toContain('checked:text-on-primary');
    });

    it('renders a visible indeterminate state on the primary token', () => {
        const html = renderToStaticMarkup(<Checkbox label="Pilih semua" readOnly />);

        expect(html).toContain('indeterminate:bg-primary');
        expect(html).toContain('indeterminate:border-primary');
        expect(html).toContain('indeterminate:text-on-primary');
    });

    it('keeps the disabled checked state on disabled tokens', () => {
        const html = renderToStaticMarkup(<Checkbox label="Ingat saya" checked disabled readOnly />);

        expect(html).toContain('disabled:checked:bg-disabled-surface');
        expect(html).toContain('disabled:checked:border-disabled-border');
    });

    it('uses the global focus-ring token on plain focus, not the forms plugin blue', () => {
        const html = renderToStaticMarkup(<Checkbox label="Ingat saya" readOnly />);

        expect(html).toContain('focus:ring-2');
        expect(html).toContain('focus:ring-focus-ring');
        expect(html).toContain('focus:ring-offset-surface');
        expect(html).toContain('focus-visible:ring-focus-ring');
    });
});
