import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it } from 'vitest';

import { PrintHeader } from './PrintHeader';

it('orders swatches C M Y K and keeps the wordmark', () => {
    const html = renderToStaticMarkup(<PrintHeader />);
    const cmyk = [
        'bg-print-cyan h-2 w-2',
        'bg-print-magenta h-2 w-2',
        'bg-print-yellow h-2 w-2',
        'bg-print-ink h-2 w-2',
    ];
    const positions = cmyk.map((needle) => html.indexOf(needle));

    expect(positions.every((position) => position >= 0)).toBe(true);
    expect(positions).toEqual([...positions].sort((a, b) => a - b));
    expect(html).toContain('Alja Digital Printing');
});
