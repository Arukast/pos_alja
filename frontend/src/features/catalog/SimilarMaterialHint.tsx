import { useQuery } from '@tanstack/react-query';

import { api } from '../../api/queries';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';

export function SimilarMaterialHint({ name }: { name: string }) {
    const trimmedName = name.trim();
    const debouncedName = useDebouncedValue(trimmedName, 300);
    const query = useQuery({
        queryKey: ['materials', 'similar', debouncedName],
        queryFn: () => api.admin.similarMaterials(debouncedName),
        enabled: debouncedName.length >= 2 && trimmedName.length >= 2,
    });

    if (trimmedName.length < 2 || debouncedName.length < 2) {
        return null;
    }

    const names = (query.data?.data ?? [])
        .slice(0, 5)
        .map((material) => material.name);

    if (names.length === 0) {
        return null;
    }

    return (
        <p role="status" className="text-xs text-amber-700 dark:text-amber-300">
            Bahan serupa sudah ada: {names.join(', ')}
        </p>
    );
}
