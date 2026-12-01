import { api } from '../../api/queries';
import { CUSTOMER_INSTITUTIONS, type Customer } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { CrudPage, type CrudField, type FormValues } from '../../components/admin/CrudPage';
import { canEditCustomer } from './customerAccess';

const DUPLICATE_CONFIRMATION = 'Pelanggan dengan nama atau telepon ini sudah ada. Tetap simpan sebagai pelanggan baru?';

async function createCustomerWithDuplicateCheck(values: FormValues): Promise<unknown> {
    const name = String(values.name ?? '');
    const phone = String(values.phone ?? '');
    let rows: Customer[] = [];

    try {
        const [byName, byPhone] = await Promise.all([
            api.customers({ search: name }),
            phone !== ''
                ? api.customers({ search: phone })
                : Promise.resolve({ data: [] as Customer[] }),
        ]);

        rows = Array.from(
            new Map<string, Customer>(
                [...byName.data, ...byPhone.data].map((row): [string, Customer] => [row.id, row])
            ).values()
        );
    } catch {
        // A failed advisory lookup must not block saving the customer.
    }

    const suspected = rows.some(
        (row) => row.name.toLowerCase() === name.toLowerCase() || (phone !== '' && row.phone === phone)
    );

    if (suspected && !window.confirm(DUPLICATE_CONFIRMATION)) {
        throw new Error(DUPLICATE_CONFIRMATION);
    }

    return api.createCustomer(values);
}

const DEFAULT_INSTITUTION = 'Masyarakat/Retail';
const KNOWN_INSTITUTIONS = new Set<string>(CUSTOMER_INSTITUTIONS);

/** Drop legacy labels the API rejects on write, keeping at least one valid label. */
function institutionValues(customer: Customer): string[] {
    const known = customer.institutions.filter((label) => KNOWN_INSTITUTIONS.has(label));

    return known.length > 0 ? known : [DEFAULT_INSTITUTION];
}

export function CustomerManagementPage() {
    const { user } = useAuth();
    const editable = canEditCustomer(user?.role);

    const fields: Array<CrudField<Customer>> = [
        { key: 'name', label: 'Nama', required: true },
        {
            key: 'institutions',
            label: 'Institusi',
            type: 'multiselect',
            required: true,
            defaultValue: [DEFAULT_INSTITUTION],
            options: CUSTOMER_INSTITUTIONS.map((label) => ({ value: label, label })),
            getValue: institutionValues,
        },
        {
            key: 'type',
            label: 'Tipe',
            type: 'select',
            defaultValue: 'Reguler',
            options: [
                { value: 'Reguler', label: 'Reguler' },
                { value: 'Reseller', label: 'Reseller' },
            ],
            getValue: (customer) => customer.type ?? '',
        },
        { key: 'phone', label: 'Telepon', getValue: (customer) => customer.phone ?? '' },
        { key: 'email', label: 'Email', type: 'email', getValue: (customer) => customer.email ?? '' },
        { key: 'address', label: 'Alamat', getValue: (customer) => customer.address ?? '' },
    ];

    return (
        <CrudPage<Customer>
            eyebrow="Manajemen"
            title="Manajemen Pelanggan"
            description="Daftar pelanggan dan institusinya."
            queryKey={['customers']}
            queryFn={({ page, sort, direction }) => api.customers({ page, sort, direction })}
            columns={[
                { header: 'Nama', sortKey: 'name', cell: (customer) => customer.name },
                { header: 'Institusi', sortKey: 'institution', cell: (customer) => customer.institutions.join(', ') },
                { header: 'Tipe', sortKey: 'type', cell: (customer) => customer.type ?? '-' },
                { header: 'Telepon', sortKey: 'phone', cell: (customer) => customer.phone ?? '-' },
            ]}
            fields={fields}
            create={editable ? createCustomerWithDuplicateCheck : undefined}
            update={editable ? (id, values) => api.updateCustomer(id, values) : undefined}
            canEditRow={() => editable}
            createLabel="Tambah Pelanggan"
        />
    );
}
