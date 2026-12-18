import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../lib/api', () => ({
    API_BASE: '/api/v1',
    apiFetch: vi.fn(),
}));

import { api, fetchAllAttributeTypes, fetchAllCategories } from './queries';
import { apiFetch } from '../lib/api';

const paginatedPage = <T,>(data: T[], currentPage: number, lastPage: number) => ({
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: currentPage, last_page: lastPage, per_page: 100, total: data.length },
});

describe('api.products and admin product mutations', () => {
    const mockedApiFetch = vi.mocked(apiFetch);

    beforeEach(() => {
        mockedApiFetch.mockReset();
        mockedApiFetch.mockResolvedValue({});
    });

    it('requests paginated products and omits empty filter values', async () => {
        await api.products({ page: 1, search: '', category_id: '', is_active: '' });

        expect(mockedApiFetch).toHaveBeenCalledWith('/products?page=1');
    });

    it('serializes page and active filters for incremental product pagination', async () => {
        await api.products({
            page: 2,
            search: 'banner',
            category_id: 'cat-1',
            is_active: '1',
        });

        expect(mockedApiFetch).toHaveBeenCalledWith(
            '/products?page=2&search=banner&category_id=cat-1&is_active=1'
        );
    });

    it('serializes sort parameters for category and attribute type lists', async () => {
        await api.categories({ sort: 'name', direction: 'desc', page: 2 });
        expect(mockedApiFetch).toHaveBeenCalledWith(
            '/categories?sort=name&direction=desc&page=2'
        );

        await api.categories();
        expect(mockedApiFetch).toHaveBeenCalledWith('/categories');

        await api.attributeTypes({ sort: 'name', direction: 'desc', page: 2 });
        expect(mockedApiFetch).toHaveBeenCalledWith(
            '/attribute-types?sort=name&direction=desc&page=2'
        );

        await api.attributeTypes({ sort: 'name', direction: 'asc' });
        expect(mockedApiFetch).toHaveBeenCalledWith(
            '/attribute-types?sort=name&direction=asc'
        );

        await api.attributeTypes();
        expect(mockedApiFetch).toHaveBeenCalledWith('/attribute-types');

        const urls = mockedApiFetch.mock.calls.map(([url]) => url);
        expect(
            urls.some((url) => url.includes('[object Object]') || url.includes('%5Bobject'))
        ).toBe(false);
    });

    it('fetchAllCategories requests pages with per_page 100 until last_page and concatenates in order', async () => {
        const first = { id: 'c1', name: 'Banner', description: null, is_active: true };
        const second = { id: 'c2', name: 'Kertas', description: null, is_active: true };
        const third = { id: 'c3', name: 'Stiker', description: null, is_active: true };
        mockedApiFetch
            .mockResolvedValueOnce(paginatedPage([first, second], 1, 2))
            .mockResolvedValueOnce(paginatedPage([third], 2, 2));

        const rows = await fetchAllCategories();

        expect(rows).toEqual([first, second, third]);
        expect(mockedApiFetch.mock.calls.map(([url]) => url)).toEqual([
            '/categories?page=1&per_page=100',
            '/categories?page=2&per_page=100',
        ]);
    });

    it('fetchAllAttributeTypes stops on empty data and when page exceeds last_page', async () => {
        const first = { id: 'at1', name: 'Finishing', slug: 'finishing', sort_order: 1, is_active: true };
        mockedApiFetch
            .mockResolvedValueOnce(paginatedPage([first], 1, 5))
            .mockResolvedValueOnce(paginatedPage([], 2, 5));

        await expect(fetchAllAttributeTypes()).resolves.toEqual([first]);
        expect(mockedApiFetch.mock.calls.map(([url]) => url)).toEqual([
            '/attribute-types?page=1&per_page=100',
            '/attribute-types?page=2&per_page=100',
        ]);

        mockedApiFetch.mockReset();
        mockedApiFetch
            .mockResolvedValueOnce(paginatedPage([first], 1, 3))
            .mockResolvedValueOnce(paginatedPage([], 2, 1));

        await expect(fetchAllAttributeTypes()).resolves.toEqual([first]);
        expect(mockedApiFetch).toHaveBeenCalledTimes(2);
    });

    it('fetchAllCategories terminates when a later page reports a smaller last_page', async () => {
        const first = { id: 'c1', name: 'Banner', description: null, is_active: true };
        const second = { id: 'c2', name: 'Kertas', description: null, is_active: true };
        mockedApiFetch
            .mockResolvedValueOnce(paginatedPage([first], 1, 3))
            .mockResolvedValueOnce(paginatedPage([second], 2, 1));

        await expect(fetchAllCategories()).resolves.toEqual([first, second]);
        expect(mockedApiFetch).toHaveBeenCalledTimes(2);
    });

    it('calls create, update, delete, and restore product endpoints with expected payloads', async () => {
        const createBody = {
            name: 'Banner Vinyl',
            product_category_id: 'cat-1',
            selling_unit: 'm2',
            is_active: true,
            material_ids: ['mat-1'],
        };
        await api.admin.createProduct(createBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/products', {
            method: 'POST',
            body: JSON.stringify(createBody),
        });

        const updateBody = { ...createBody, is_active: false };
        await api.admin.updateProduct('prod-1', updateBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/products/prod-1', {
            method: 'PUT',
            body: JSON.stringify(updateBody),
        });

        await api.admin.deleteProduct('prod-1');
        expect(mockedApiFetch).toHaveBeenCalledWith('/products/prod-1', {
            method: 'DELETE',
            body: undefined,
        });

        await api.admin.restoreProduct('prod-1');
        expect(mockedApiFetch).toHaveBeenCalledWith('/products/prod-1/restore', {
            method: 'POST',
            body: undefined,
        });
    });

    it('calls create and update category endpoints with description and active status', async () => {
        const createCategoryBody = {
            name: 'Print Lembaran',
            description: 'Cetak lembaran',
            is_active: true,
        };
        await api.admin.createCategory(createCategoryBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/categories', {
            method: 'POST',
            body: JSON.stringify(createCategoryBody),
        });

        const updateCategoryBody = {
            name: 'Print Lembaran Updated',
            description: null,
            is_active: false,
        };
        await api.admin.updateCategory('cat-1', updateCategoryBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/categories/cat-1', {
            method: 'PUT',
            body: JSON.stringify(updateCategoryBody),
        });
    });

    it('calls the material minimum-stock endpoint with a branch-scoped payload', async () => {
        const body = { branch_id: 'br-1', min_stock: 4.5 };

        await api.admin.setMaterialMinimumStock('mat-1', body);

        expect(mockedApiFetch).toHaveBeenCalledWith('/materials/mat-1/min-stock', {
            method: 'PATCH',
            body: JSON.stringify(body),
        });
    });

    it('calls material active and branch availability endpoints', async () => {
        await api.admin.setMaterialActive('mat-1', { is_active: false });
        expect(mockedApiFetch).toHaveBeenCalledWith('/materials/mat-1/active', {
            method: 'PATCH',
            body: JSON.stringify({ is_active: false }),
        });

        await api.admin.setMaterialBranchAvailability('mat-1', {
            branch_id: 'br-1',
            is_active: true,
        });
        expect(mockedApiFetch).toHaveBeenCalledWith('/materials/mat-1/branch-availability', {
            method: 'PATCH',
            body: JSON.stringify({ branch_id: 'br-1', is_active: true }),
        });
    });

    it('calls attribute type endpoints', async () => {
        await api.attributeTypes();
        expect(mockedApiFetch).toHaveBeenCalledWith('/attribute-types');

        await api.admin.createAttributeType({ name: 'Packaging', is_active: true });
        expect(mockedApiFetch).toHaveBeenCalledWith('/attribute-types', {
            method: 'POST',
            body: JSON.stringify({ name: 'Packaging', is_active: true }),
        });

        await api.admin.updateAttributeType('packaging', {
            name: 'Packaging Baru',
            is_active: false,
        });
        expect(mockedApiFetch).toHaveBeenCalledWith('/attribute-types/packaging', {
            method: 'PUT',
            body: JSON.stringify({ name: 'Packaging Baru', is_active: false }),
        });
    });

    it('serializes the include_inactive_attributes flag for quote options', async () => {
        await api.quoteOptions({ include_inactive_attributes: 1 });
        expect(mockedApiFetch).toHaveBeenCalledWith(
            '/quotes/options?include_inactive_attributes=1'
        );

        await api.quoteOptions();
        expect(mockedApiFetch).toHaveBeenCalledWith('/quotes/options');
    });

    it('calls attribute and branch admin endpoints with active status, and reseller discount', async () => {
        const attributeBody = {
            name: 'Laminasi Glossy',
            type: 'finishing',
            branch_id: null,
            price: 5000,
            cost: 2000,
            is_active: true,
        };
        await api.admin.createAttribute(attributeBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/attributes', {
            method: 'POST',
            body: JSON.stringify(attributeBody),
        });

        const attributeUpdate = { ...attributeBody, is_active: false };
        await api.admin.updateAttribute('attr-1', attributeUpdate);
        expect(mockedApiFetch).toHaveBeenCalledWith('/attributes/attr-1', {
            method: 'PUT',
            body: JSON.stringify(attributeUpdate),
        });

        const branchBody = {
            name: 'Cabang Pusat',
            code: 'PST',
            is_active: true,
            reseller_discount_percent: 12.5,
        };
        await api.admin.createBranch(branchBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/branches', {
            method: 'POST',
            body: JSON.stringify(branchBody),
        });

        const branchUpdate = { ...branchBody, reseller_discount_percent: 15 };
        await api.admin.updateBranch('br-1', branchUpdate);
        expect(mockedApiFetch).toHaveBeenCalledWith('/branches/br-1', {
            method: 'PUT',
            body: JSON.stringify(branchUpdate),
        });
    });

    it('calls the tier endpoints with no branch dimension', async () => {
        await api.productQuantityDiscounts({ page: 1 });
        expect(mockedApiFetch).toHaveBeenCalledWith('/product-quantity-discounts?page=1');

        const tierBody = { product_id: 'p', min_qty: 10, discount_percent: 5 };
        await api.admin.createProductQuantityDiscount(tierBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/product-quantity-discounts', {
            method: 'POST',
            body: JSON.stringify(tierBody),
        });
    });

    it('test_product_mutations_serialize_nested_tiers', async () => {
        const body = {
            name: 'Banner Vinyl', product_category_id: 'cat-1', selling_unit: 'm2',
            is_active: true, requires_material: true, uses_attributes: true,
            material_ids: ['mat-1'], attribute_type_ids: [], attribute_ids: [],
            tiers: [{ id: 't1', min_qty: 10, discount_percent: '5.00' }],
        };

        await api.admin.createProduct(body);
        expect(mockedApiFetch).toHaveBeenCalledWith('/products', { method: 'POST', body: JSON.stringify(body) });

        await api.admin.updateProduct('prod-1', body);
        expect(mockedApiFetch).toHaveBeenCalledWith('/products/prod-1', { method: 'PUT', body: JSON.stringify(body) });
    });

    it('exposes copy and branch-price catalog mutations', () => {
        expect(api.copyProduct).toBeTypeOf('function');
        expect(api.copyAttribute).toBeTypeOf('function');
        expect(api.copyMaterial).toBeTypeOf('function');
        expect(api.setMaterialBranchPrice).toBeTypeOf('function');
    });

    it('calls the copy endpoints with their target branch payloads', async () => {
        const productBody = { branch_id: 'br-1' };
        await api.copyProduct('prod-1', productBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/products/prod-1/copy', {
            method: 'POST',
            body: JSON.stringify(productBody),
        });

        const attributeBody = { branch_id: 'br-2' };
        await api.copyAttribute('attr-1', attributeBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/attributes/attr-1/copy', {
            method: 'POST',
            body: JSON.stringify(attributeBody),
        });

        const materialBody = { branch_id: 'br-3', source_branch_id: 'br-4' };
        await api.copyMaterial('mat-1', materialBody);
        expect(mockedApiFetch).toHaveBeenCalledWith('/materials/mat-1/copy', {
            method: 'POST',
            body: JSON.stringify(materialBody),
        });
    });

    it('calls the material branch-price endpoint with a PATCH payload', async () => {
        const body = { branch_id: 'br-1', price: 12000, cost: 7000 };
        await api.setMaterialBranchPrice('mat-1', body);
        expect(mockedApiFetch).toHaveBeenCalledWith('/materials/mat-1/branch-price', {
            method: 'PATCH',
            body: JSON.stringify(body),
        });
    });
});
