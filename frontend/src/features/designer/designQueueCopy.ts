/** The claimant may be a deactivated user, so name is optional. */
export function releaseDescription(designer?: { name: string } | null): string {
    return `Lepas desain dari ${designer?.name ?? 'desainer ini'}? Pesanan kembali ke antrean menunggu desain.`;
}
