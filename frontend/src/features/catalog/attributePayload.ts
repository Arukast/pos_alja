import type { FormValues } from '../../components/admin/CrudPage';

export function attributePayload(values: FormValues) {
    return {
        name: values.name,
        type: values.type,
        price: Number(values.price || 0),
        cost: Number(values.cost || 0),
        is_active: Boolean(values.is_active),
        material_id: values.material_id ? String(values.material_id) : null,
    };
}
