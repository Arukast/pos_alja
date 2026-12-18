import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Material, MaterialStock } from '../../api/types';
import { clickElement, installMiniDom, type MiniDom, type MiniElement, type MiniNode } from '../../test/miniDom';
import { MaterialStocksModal } from './MaterialStocksModal';
import { MaterialStocksSummary } from './MaterialStocksSummary';

const branchNames: Record<string, string> = {
    b1: 'Cabang Satu',
    b2: 'Cabang Dua',
};

const stock = (branchId: string, overrides: Partial<MaterialStock> = {}): MaterialStock => ({
    branch_id: branchId,
    branch_name: branchNames[branchId] ?? `Cabang ${branchId}`,
    current_stock: '10',
    min_stock: '2',
    price: null,
    cost: null,
    is_active: true,
    is_low_stock: false,
    ...overrides,
});

const material = (overrides: Partial<Material> = {}): Material => ({
    id: 'm1',
    name: 'Kain Katun',
    type: 'roll',
    dimensions: '120 cm',
    unit: 'm2',
    cost: '150000',
    price: '100000',
    is_active: true,
    category: { id: 'c1', name: 'Kertas', is_active: true },
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
    ...overrides,
});

function render(node: React.ReactNode): string {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(<QueryClientProvider client={client}>{node}</QueryClientProvider>);
}

describe('MaterialStocksSummary', () => {
    it('renders a dash with no button for zero stocks', () => {
        const html = render(<MaterialStocksSummary material={material({ stocks: [] })} />);

        expect(html).toContain('-');
        expect(html).not.toContain('Kelola stok');
        expect(html).not.toContain('<ul');
    });

    it('renders the single-branch summary without currency or branch count', () => {
        const html = render(
            <MaterialStocksSummary
                material={material({ stocks: [stock('b1', { current_stock: '2.50' })] })}
            />
        );

        expect(html).toContain('Cabang Satu');
        expect(html).toContain('2,5 m²');
        expect(html).toContain('aria-label="Kelola stok Kain Katun"');
        expect(html).toContain('>Kelola stok</button>');
        // Button stacks below the text on phones and sits beside it from sm up.
        expect(html).toContain('flex-col');
        expect(html).toContain('sm:flex-row');
        expect(html).toContain('self-start');
        expect(html).toContain('block tabular-nums whitespace-nowrap');
        expect(html).not.toContain('1 cabang');
        expect(html).not.toContain('Override');
        expect(html).not.toContain('Menipis');
        expect(html).not.toContain('Nonaktif');
        expect(html).not.toContain('Rp');
    });

    it('shows only non-default badges for a single low, inactive, overridden stock', () => {
        const html = render(
            <MaterialStocksSummary
                material={material({
                    stocks: [stock('b1', { is_low_stock: true, is_active: false, price: '90000' })],
                })}
            />
        );

        expect(html).toContain('Menipis');
        expect(html).toContain('Nonaktif');
        expect(html).toContain('Override');
        expect(html).not.toContain('Rp 90.000');
        expect(html).not.toContain('Harga:');
        expect(html).not.toContain('Biaya:');
    });

    it('renders a safe total and aggregate counts for two stocks without a branch list', () => {
        const html = render(
            <MaterialStocksSummary
                material={material({
                    stocks: [
                        stock('b1', { current_stock: '0.1', is_low_stock: true }),
                        stock('b2', { current_stock: '0.2', is_active: false, price: '90000' }),
                    ],
                })}
            />
        );

        expect(html).toContain('0,3');
        expect(html).toContain('2 cabang');
        expect(html).toContain('1 menipis');
        expect(html).toContain('1 nonaktif');
        expect(html).toContain('1 override');
        expect(html).not.toContain('Cabang Dua');
        expect(html).not.toContain('<ul');
        expect(html).not.toContain('Rp');
    });

    it('renders branch count and aggregate badges for ten stocks with no branch list', () => {
        const stocks = Array.from({ length: 10 }, (_, index) =>
            stock(`b${index + 1}`, {
                is_low_stock: index === 0,
                is_active: index !== 1,
                price: index === 2 ? '90000' : null,
            })
        );
        const html = render(<MaterialStocksSummary material={material({ stocks })} />);

        expect(html).toContain('10 cabang');
        expect(html).toContain('1 menipis');
        expect(html).toContain('1 nonaktif');
        expect(html).toContain('1 override');
        expect(html).toContain('Kelola stok');
        expect(html).not.toContain('<ul');
    });
});

describe('MaterialStocksModal', () => {
    it('renders title, description, and Tutup footer', () => {
        const html = render(
            <MaterialStocksModal material={material({ stocks: [stock('b1')] })} onClose={vi.fn()} />
        );

        expect(html).toContain('Kelola stok');
        expect(html).toContain('Stok per cabang untuk Kain Katun.');
        expect(html).toContain('>Tutup</button>');
    });

    it('renders every branch name and quantity for ten rows', () => {
        const stocks = Array.from({ length: 10 }, (_, index) =>
            stock(`b${index + 1}`, { current_stock: `${index + 1}` })
        );
        const html = render(<MaterialStocksModal material={material({ stocks })} onClose={vi.fn()} />);

        stocks.forEach((branchStock, index) => {
            expect(html).toContain(branchStock.branch_name as string);
            expect(html).toContain(`${index + 1} m²`);
        });
        expect(html).toContain('<ul aria-label="Stok per cabang"');
        // Long unbroken branch names wrap instead of overflowing the modal row.
        expect(html).toContain('break-words');
    });

    it('renders override lines conditionally without Biaya for price-only rows', () => {
        const both = render(
            <MaterialStocksModal
                material={material({ stocks: [stock('b1', { price: '90000', cost: '60000' })] })}
                onClose={vi.fn()}
            />
        );
        expect(both).toContain('Harga: Rp 90.000');
        expect(both).toContain('Biaya: Rp 60.000');
        expect(both).toContain('Override');

        const priceOnly = render(
            <MaterialStocksModal
                material={material({ stocks: [stock('b1', { price: '90000' })] })}
                onClose={vi.fn()}
            />
        );
        expect(priceOnly).toContain('Harga: Rp 90.000');
        expect(priceOnly).not.toContain('Biaya:');

        const costOnly = render(
            <MaterialStocksModal
                material={material({ stocks: [stock('b1', { cost: '60000' })] })}
                onClose={vi.fn()}
            />
        );
        expect(costOnly).toContain('Biaya: Rp 60.000');
        expect(costOnly).not.toContain('Harga:');

        const plain = render(
            <MaterialStocksModal material={material({ stocks: [stock('b1')] })} onClose={vi.fn()} />
        );
        expect(plain).not.toContain('Harga:');
        expect(plain).not.toContain('Biaya:');
        expect(plain).not.toContain('Override');
    });

    it('shows active badges, low-stock badge, branch toggle, and minimum controls', () => {
        const html = render(
            <MaterialStocksModal
                material={material({
                    stocks: [
                        stock('b1', { is_low_stock: true }),
                        stock('b2', { is_active: false }),
                    ],
                })}
                onClose={vi.fn()}
            />
        );

        expect(html).toContain('Aktif');
        expect(html).toContain('Nonaktif');
        expect(html).toContain('Menipis');
        expect(html).toContain('aria-label="Nonaktifkan Cabang Satu: Kain Katun"');
        expect(html).toContain('aria-label="Aktifkan Cabang Dua: Kain Katun"');
        expect(html).toContain('aria-label="Ubah stok minimum Cabang Satu"');
        expect(html).toContain('>min</span>');
        expect(html).toContain('2 m²');
    });

    it('renders the empty defensive state', () => {
        const html = render(<MaterialStocksModal material={material({ stocks: [] })} onClose={vi.fn()} />);

        expect(html).toContain('Belum ada stok cabang.');
    });

    it('does not render a price editor', () => {
        const html = render(
            <MaterialStocksModal
                material={material({ stocks: [stock('b1', { price: '90000' })] })}
                onClose={vi.fn()}
            />
        );

        expect(html).not.toContain('Reset ke harga global');
        expect(html).not.toContain('Atur harga');
    });
});

// Interaction coverage via the repo miniDom harness (same pattern as RowActions.test.tsx):
// miniDom implements dialog.showModal()/close() via the `open` property, so open/close
// state can be asserted without a real browser. Static-markup tests above remain the
// source for copy/props assertions.
describe('MaterialStocksSummary modal interaction (miniDom)', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: import('react-dom/client').Root;
    let createRootFn: typeof import('react-dom/client').createRoot;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
        for (const child of [...dom.document.body.childNodes]) {
            dom.document.body.removeChild(child);
        }
    });

    function walk(node: MiniNode, predicate: (element: MiniElement) => boolean): MiniElement[] {
        const matches: MiniElement[] = [];
        const queue: MiniNode[] = [node];

        while (queue.length > 0) {
            const current = queue.shift();

            if (!current) {
                continue;
            }

            if (current instanceof Object && 'tagName' in current && (current as MiniElement).localName) {
                const element = current as MiniElement;

                if (predicate(element)) {
                    matches.push(element);
                }
            }

            queue.push(...current.childNodes);
        }

        return matches;
    }

    async function renderInteractive(node: React.ReactNode): Promise<void> {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

        await act(async () => {
            root.render(<QueryClientProvider client={client}>{node}</QueryClientProvider>);
        });
    }

    function findButton(predicate: (element: MiniElement) => boolean): MiniElement | undefined {
        return walk(container, (element) => element.localName === 'button' && predicate(element))[0];
    }

    function dialogs(): MiniElement[] {
        return walk(container, (element) => element.localName === 'dialog');
    }

    function isOpen(element: MiniElement): boolean {
        return (element as unknown as { open?: boolean }).open === true;
    }

    it('opens the Kelola stok modal from the summary button and closes it via Tutup', async () => {
        await renderInteractive(
            <MaterialStocksSummary material={material({ stocks: [stock('b1'), stock('b2')] })} />
        );

        expect(dialogs().filter(isOpen)).toHaveLength(0);

        const openButton = findButton(
            (element) => element.getAttribute('aria-label') === 'Kelola stok Kain Katun'
        );
        expect(openButton).toBeDefined();

        await act(async () => {
            clickElement(openButton as MiniElement);
        });

        const openDialogs = dialogs().filter(isOpen);
        expect(openDialogs).toHaveLength(1);
        expect(openDialogs[0].textContent).toContain('Kelola stok');
        expect(openDialogs[0].textContent).toContain('Stok per cabang untuk Kain Katun.');

        const tutupButton = findButton((element) => element.textContent.trim() === 'Tutup');
        expect(tutupButton).toBeDefined();

        await act(async () => {
            clickElement(tutupButton as MiniElement);
        });

        expect(dialogs().filter(isOpen)).toHaveLength(0);
    });

    it('invokes onClose when the modal Tutup button is clicked', async () => {
        const onClose = vi.fn();

        await renderInteractive(
            <MaterialStocksModal material={material({ stocks: [stock('b1')] })} onClose={onClose} />
        );

        const tutupButton = findButton((element) => element.textContent.trim() === 'Tutup');
        expect(tutupButton).toBeDefined();

        await act(async () => {
            clickElement(tutupButton as MiniElement);
        });

        expect(onClose).toHaveBeenCalledTimes(1);
    });
});
