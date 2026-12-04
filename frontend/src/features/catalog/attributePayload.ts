import type { FormValues } from '../../components/admin/CrudPage';

export function attributePayload(values: FormValues) {
    return {
        name: values.name,
        type: values.type,
        price: Number(values.price || 0),
        cost: Number(values.cost || 0),
        is_active: Boolean(values.is_active),
        material_id: values.material_id ? String(values.material_id) : null,
        pricing_unit: values.pricing_unit ? String(values.pricing_unit) : 'per_pcs',
        material_usage_per_unit:
            values.material_usage_per_unit === '' || values.material_usage_per_unit === undefined
                ? null
                : Number(values.material_usage_per_unit),
    };
}
