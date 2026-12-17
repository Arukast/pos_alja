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

    it('renders pill variant label with checked pill classes', () => {
        const html = renderToStaticMarkup(
            <Checkbox label="Laminasi" variant="pill" checked readOnly />
        );

        expect(html).toContain('rounded-control');
        expect(html).toContain('border-control-border');
        expect(html).toContain('bg-surface');
        expect(html).toContain('px-3');
        expect(html).toContain('has-checked:border-primary');
        expect(html).toContain('has-checked:bg-primary-container');
        expect(html).toContain('has-checked:text-on-primary-container');
    });

    it('renders disabled pill container on disabled tokens', () => {
        const html = renderToStaticMarkup(
            <Checkbox label="Laminasi" variant="pill" checked disabled readOnly />
        );

        expect(html).toContain('has-disabled:border-disabled-border');
        expect(html).toContain('has-disabled:bg-disabled-surface');
        expect(html).toContain('has-disabled:text-disabled-text');
    });

    it('keeps default variant markup without pill classes', () => {
        const html = renderToStaticMarkup(<Checkbox label="Ingat saya" checked readOnly />);

        expect(html).toContain('flex min-h-10 items-center gap-3 text-body-md text-on-surface coarse:min-h-11');
        expect(html).not.toContain('has-checked:');
    });

    it('uses the global focus-ring token on plain focus, not the forms plugin blue', () => {
        const html = renderToStaticMarkup(<Checkbox label="Ingat saya" readOnly />);

        expect(html).toContain('focus:ring-2');
        expect(html).toContain('focus:ring-focus-ring');
        expect(html).toContain('focus:ring-offset-surface');
        expect(html).toContain('focus-visible:ring-focus-ring');
    });
});
