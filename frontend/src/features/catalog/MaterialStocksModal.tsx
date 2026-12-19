import type { Material } from '../../api/types';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { formatMoney } from '../../lib/money';
import { quantityWithUnit } from '../../lib/units';
import { MaterialActiveToggle } from './MaterialActiveToggle';
import { MinimumStockInline } from './MinimumStockInline';

export function MaterialStocksModal({
    material,
    onClose,
}: {
    material: Material;
    onClose: () => void;
}) {
    return (
        <Modal
            open
            onClose={onClose}
            size="lg"
            title="Kelola stok"
            description={`Stok per cabang untuk ${material.name}.`}
            footer={
                <Button variant="secondary" onClick={onClose}>
                    Tutup
                </Button>
            }
        >
            {material.stocks.length === 0 ? (
                <p>Belum ada stok cabang.</p>
            ) : (
                <ul aria-label="Stok per cabang" className="divide-y divide-outline-variant">
                    {material.stocks.map((stock) => (
                        <li key={stock.branch_id} className="py-3 first:pt-0 last:pb-0">
                            <div className="min-w-0">
                                <span className="block font-medium break-words">{stock.branch_name ?? '-'}</span>
                                <span className="block tabular-nums">
                                    {quantityWithUnit(stock.current_stock, material.unit)}
                                </span>
                                {stock.price !== null || stock.cost !== null ? (
                                    <div className="mt-1 space-y-0.5 text-xs tabular-nums">
                                        {stock.price !== null ? (
                                            <span className="block">Harga: {formatMoney(stock.price)}</span>
                                        ) : null}
                                        {stock.cost !== null ? (
                                            <span className="block">Biaya: {formatMoney(stock.cost)}</span>
                                        ) : null}
                                        <Badge tone="neutral" className="mt-1">
                                            Override
                                        </Badge>
                                    </div>
                                ) : null}
                                <div className="mt-1 flex flex-wrap items-center gap-2">
                                    <Badge tone={stock.is_active ? 'success' : 'danger'}>
                                        {stock.is_active ? 'Aktif' : 'Nonaktif'}
                                    </Badge>
                                    {stock.is_low_stock ? <Badge tone="warning">Menipis</Badge> : null}
                                    <MaterialActiveToggle
                                        scope="branch"
                                        materialId={material.id}
                                        isActive={stock.is_active}
                                        branchId={stock.branch_id}
                                        branchName={stock.branch_name ?? 'cabang'}
                                        materialName={material.name}
                                    />
                                </div>
                                <div className="text-on-surface-variant mt-1 flex flex-wrap items-center gap-1 text-xs">
                                    <span>min</span>
                                    <MinimumStockInline
                                        materialId={material.id}
                                        branchId={stock.branch_id}
                                        label={stock.branch_name ?? 'cabang'}
                                        value={stock.min_stock}
                                        unit={material.unit}
                                    />
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Modal>
    );
}
