export function costNote(
    cost: string | number | null | undefined,
    price: string | number | null | undefined,
): string | null {
    const c = Number(cost ?? 0);
    const p = Number(price ?? 0);

    return Number.isFinite(c) && Number.isFinite(p) && c > p && c > 0
        ? 'Biaya dasar lebih besar dari harga dasar — cek kembali'
        : null;
}
