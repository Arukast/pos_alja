import { api } from '../../api/queries';
import type { Customer } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { CrudPage } from '../../components/admin/CrudPage';
import { canEditCustomer } from './customerAccess';
import { CUSTOMER_FIELDS, createCustomerWithDuplicateCheck } from './customerForm';

export function CustomerManagementPage() {
    const { user } = useAuth();
    const editable = canEditCustomer(user?.role);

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
            fields={CUSTOMER_FIELDS}
            create={editable ? createCustomerWithDuplicateCheck : undefined}
            update={editable ? (id, values) => api.updateCustomer(id, values) : undefined}
            canEditRow={() => editable}
            createLabel="Tambah Pelanggan"
        />
    );
}
