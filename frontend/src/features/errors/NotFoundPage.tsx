import { useNavigate } from 'react-router';

import { Button } from '../../components/ui/Button';

export function NotFoundPage() {
    const navigate = useNavigate();

    return (
        <main className="bg-surface-dim text-on-surface flex min-h-screen items-center justify-center px-4">
            <section className="border-outline-variant bg-surface w-full max-w-md rounded-2xl border px-6 py-10 text-center">
                <img
                    src="/images/logo-alja.webp"
                    alt="Alja Digital Printing"
                    width={673}
                    height={371}
                    className="mx-auto h-auto w-40"
                />
                <p className="text-primary mt-5 text-sm font-semibold uppercase tracking-[0.3em]">
                    404
                </p>
                <h1 className="text-on-surface mt-2 text-3xl font-extrabold tracking-tight">
                    Halaman Tidak Ditemukan
                </h1>
                <p className="text-on-surface-variant mt-2 text-sm">
                    Halaman yang Anda minta tidak ada.
                </p>
                <Button className="mt-6" onClick={() => navigate('/')}>
                    Kembali ke dasbor
                </Button>
            </section>
        </main>
    );
}
