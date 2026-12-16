import type { Order } from '../api/types';
import { formatQuantity } from './money';
import { attributeLabelsWithCounts } from './receipt';

function positiveDimension(value: string | null | undefined): number | null {
    if (value === null || value === undefined || value.trim() === '') {
        return null;
    }

    const numeric = Number.parseFloat(value);

    return Number.isFinite(numeric) && numeric > 0 ? numeric : null;
}

export function ticketDimensions(order: Pick<Order, 'width' | 'length' | 'area'>): string {
    const width = positiveDimension(order.width);
    const length = positiveDimension(order.length);

    if (width !== null && length !== null) {
        return `${formatQuantity(width * 100)} × ${formatQuantity(length * 100)} cm`;
    }

    const area = positiveDimension(order.area);

    return area === null ? '' : `${formatQuantity(area)} m²`;
}

export function ticketFinishingLabels(
    order: Partial<Pick<Order, 'attribute_names' | 'selected_attributes' | 'attribute_quantities'>>,
): string[] {
    return attributeLabelsWithCounts(
        order.attribute_names ?? [],
        order.selected_attributes ?? [],
        order.attribute_quantities ?? {},
    );
}
