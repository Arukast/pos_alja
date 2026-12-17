import type { ReactNode } from 'react';

/**
 * Split-pane POS workspace. DOM order is always customer -> catalog -> cart;
 * at xl the customer and cart stack in the right rail while the catalog
 * spans both rows on the left and scrolls internally.
 */
export function PosSplitWorkspace({
    customer,
    catalog,
    cart,
    customerLabel = 'Pelanggan',
    catalogLabel = 'Katalog dan kalkulator',
    cartLabel = 'Keranjang',
}: {
    customer: ReactNode;
    catalog: ReactNode;
    cart: ReactNode;
    customerLabel?: string;
    catalogLabel?: string;
    cartLabel?: string;
}) {
    return (
        <div className="grid gap-6 xl:h-full xl:grid-cols-[minmax(0,1fr)_400px] xl:grid-rows-[auto_minmax(0,1fr)] xl:gap-4 2xl:grid-cols-[minmax(0,1fr)_440px]">
            <section aria-label={customerLabel} className="min-w-0 xl:col-start-2 xl:row-start-1">
                {customer}
            </section>
            <section
                aria-label={catalogLabel}
                className="min-w-0 [scrollbar-width:thin] xl:col-start-1 xl:row-span-2 xl:min-h-0 xl:overflow-y-auto"
            >
                {catalog}
            </section>
            <section
                aria-label={cartLabel}
                className="min-w-0 xl:col-start-2 xl:row-start-2 xl:min-h-0 xl:overflow-hidden"
            >
                {cart}
            </section>
        </div>
    );
}
