import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { FileProofCard, fileTypeFromName, truncateFileName } from './FileProofCard';

const forbidden = ['Unduh', 'Pratinjau', 'Siap Cetak', 'Perlu Revisi', 'href'];

describe('fileTypeFromName', () => {
    it('maps known extensions case-insensitively', () => {
        expect(fileTypeFromName('a.PDF')).toBe('PDF');
        expect(fileTypeFromName('a.pdf')).toBe('PDF');
        expect(fileTypeFromName('b.cdr')).toBe('CDR');
        expect(fileTypeFromName('b.tif')).toBe('TIFF');
        expect(fileTypeFromName('b.tiff')).toBe('TIFF');
        expect(fileTypeFromName('c.ai')).toBe('AI');
        expect(fileTypeFromName('c.jpg')).toBe('JPG');
        expect(fileTypeFromName('c.jpeg')).toBe('JPG');
        expect(fileTypeFromName('d.png')).toBe('PNG');
        expect(fileTypeFromName('d.psd')).toBe('PSD');
        expect(fileTypeFromName('e.eps')).toBe('EPS');
        expect(fileTypeFromName('e.svg')).toBe('SVG');
        expect(fileTypeFromName('f.zip')).toBe('ZIP');
    });

    it('uppercases unknown extensions capped at five characters', () => {
        expect(fileTypeFromName('d.xyz123')).toBe('XYZ12');
        expect(fileTypeFromName('archive.tar.gz')).toBe('GZ');
    });

    it('falls back to FILE for no extension, leading dot, trailing dot, and empty names', () => {
        expect(fileTypeFromName('noext')).toBe('FILE');
        expect(fileTypeFromName('.hidden')).toBe('FILE');
        expect(fileTypeFromName('file.')).toBe('FILE');
        expect(fileTypeFromName('')).toBe('FILE');
    });
});

describe('truncateFileName', () => {
    it('leaves names at or below maxLength unchanged', () => {
        expect(truncateFileName('spanduk.pdf')).toBe('spanduk.pdf');
        const exactly44 = `${'a'.repeat(40)}.pdf`;
        expect(exactly44).toHaveLength(44);
        expect(truncateFileName(exactly44)).toBe(exactly44);
    });

    it('middle-truncates long names preserving extension, head, and tail within 44 chars', () => {
        const longName = 'desain-spanduk-promosi-toko-baru-final-revisi-2.pdf';
        const result = truncateFileName(longName);

        expect(longName.length).toBeGreaterThan(44);
        expect(result).toHaveLength(44);
        expect(result.length).toBeLessThanOrEqual(44);
        expect(result.endsWith('.pdf')).toBe(true);
        expect(result).toContain('…');
        expect(result.startsWith(longName.slice(0, 5))).toBe(true);
        expect(result.endsWith(longName.slice(-4))).toBe(true);
    });

    it('middle-truncates long names without extension within maxLength', () => {
        const longName = 'desain-spanduk-promosi-toko-baru-final-revisi-2';
        const result = truncateFileName(longName, 20);

        expect(result).toHaveLength(20);
        expect(result).toContain('…');
        expect(result.startsWith(longName.slice(0, 3))).toBe(true);
    });

    it('respects small maxLength values at or above 8', () => {
        const result = truncateFileName('desain-final.pdf', 8);

        expect(result.length).toBeLessThanOrEqual(8);
        expect(result).toContain('…');
    });
});

describe('FileProofCard', () => {
    it('renders nothing for empty or whitespace file names', () => {
        expect(renderToStaticMarkup(<FileProofCard fileName="" />)).toBe('');
        expect(renderToStaticMarkup(<FileProofCard fileName="   " />)).toBe('');
    });

    it('renders a neutral mono type badge and full title for short names without sr-only duplication', () => {
        const html = renderToStaticMarkup(<FileProofCard fileName="spanduk-final.pdf" />);

        expect(html).toContain('PDF');
        expect(html).toContain('title="spanduk-final.pdf"');
        expect(html).toContain('font-mono');
        expect(html).toContain('uppercase');
        expect(html).toContain('shrink-0');
        expect(html).toContain('truncate');
        expect(html).toContain('spanduk-final.pdf');
        expect(html).not.toContain('sr-only');
        for (const word of forbidden) {
            expect(html).not.toContain(word);
        }
        expect(html).not.toContain('MB');
        expect(html).not.toContain('KB');
        expect(html).not.toContain('<button');
        expect(html).not.toContain('<a');
    });

    it('renders sr-only full name only when truncated', () => {
        const longName = 'desain-spanduk-promosi-toko-baru-final-revisi-2.pdf';
        const html = renderToStaticMarkup(<FileProofCard fileName={longName} compact />);

        expect(html).toContain(`title="${longName}"`);
        expect(html).toContain('sr-only');
        expect(html).toContain(longName);
        expect(html).toContain('…');
        expect(html).toContain('gap-2');
        for (const word of forbidden) {
            expect(html).not.toContain(word);
        }
    });

    it('middle-truncates compact names at 24 chars so the extension survives narrow cells', () => {
        const longName = 'desain-spanduk-promosi-toko-baru-final-revisi-2.pdf';
        const html = renderToStaticMarkup(<FileProofCard fileName={longName} compact />);
        const expected = truncateFileName(longName, 24);

        expect(expected.length).toBeLessThanOrEqual(24);
        expect(expected.endsWith('.pdf')).toBe(true);
        expect(html).toContain(expected);
        expect(html).toContain(`title="${longName}"`);
        // Short QA names stay whole in compact contexts.
        expect(renderToStaticMarkup(<FileProofCard fileName="qa-QA-BDG-0006.pdf" compact />)).toContain(
            'qa-QA-BDG-0006.pdf'
        );
    });

    it('uses gap-3 by default and merges className', () => {
        const html = renderToStaticMarkup(<FileProofCard fileName="a.png" className="extra-card" />);

        expect(html).toContain('gap-3');
        expect(html).toContain('extra-card');
        expect(html).toContain('PNG');
    });
});
