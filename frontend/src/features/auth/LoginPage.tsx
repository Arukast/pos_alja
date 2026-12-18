import { CircleAlert, Eye, EyeOff } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Navigate, useNavigate } from 'react-router';

import { useAuth } from '../../auth/useAuth';
import { roleHome } from '../../auth/roleHome';
import { Button } from '../../components/ui/Button';
import { Checkbox } from '../../components/ui/Checkbox';
import { Input } from '../../components/ui/Input';
import { errorMessage } from '../../lib/errors';

export function LoginPage() {
    const { user, login } = useAuth();
    const navigate = useNavigate();
    const [username, setUsername] = useState('');
    const [password, setPassword] = useState('');
    const [remember, setRemember] = useState(false);
    const [error, setError] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [showPassword, setShowPassword] = useState(false);

    if (user) {
        return <Navigate to={roleHome(user.role)} replace />;
    }

    const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (submitting) {
            return;
        }

        setError('');

        if (username.trim() === '' || password.trim() === '') {
            setError('Masukkan nama pengguna dan kata sandi untuk melanjutkan.');

            return;
        }

        setSubmitting(true);

        try {
            const authenticated = await login(username, password, remember);
            navigate(roleHome(authenticated.role), { replace: true });
        } catch (caught) {
            setError(errorMessage(caught));
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <main className="flex min-h-dvh items-center justify-center bg-surface-dim px-4 py-8 text-on-surface sm:py-12">
            <div className="w-full max-w-[420px]">
                <section className="w-full overflow-hidden rounded-panel border border-outline-variant bg-surface text-on-surface">
                    <div className="grid h-1 grid-cols-4" aria-hidden="true">
                        <div className="bg-brand-reference-cyan" />
                        <div className="bg-brand-reference-magenta" />
                        <div className="bg-brand-reference-yellow" />
                        <div className="bg-brand-reference-ink" />
                    </div>
                    <div className="space-y-6 p-6 sm:p-8">
                        <div className="space-y-4">
                            <div className="flex items-center justify-between gap-4">
                                <img
                                    src="/images/logo-alja.webp"
                                    alt=""
                                    width={673}
                                    height={371}
                                    className="h-12 w-auto shrink-0 object-contain"
                                />
                                <span className="inline-flex shrink-0 items-center rounded-control bg-surface-container px-2.5 py-1 font-mono text-mono-sm text-on-surface-variant">
                                    POS v1.0
                                </span>
                            </div>
                            <div className="space-y-1">
                                <h1 className="font-sans text-headline-lg text-on-surface">
                                    Masuk ke Alja POS
                                </h1>
                                <p className="font-sans text-body-md text-pretty text-on-surface-variant">
                                    Gunakan nama pengguna dan kata sandi yang diberikan oleh
                                    manajer cabang Anda.
                                </p>
                            </div>
                        </div>

                        {error ? (
                            <div
                                role="alert"
                                className="flex items-start gap-2.5 rounded-control border border-error/20 bg-error-container p-3 text-on-error-container"
                            >
                                <CircleAlert
                                    className="mt-0.5 h-[18px] w-[18px] shrink-0"
                                    aria-hidden="true"
                                />
                                <p className="text-body-sm">{error}</p>
                            </div>
                        ) : null}

                        <form
                            noValidate
                            className="space-y-4"
                            aria-busy={submitting}
                            onSubmit={(event) => void handleSubmit(event)}
                        >
                            <Input
                                label="Nama Pengguna"
                                name="username"
                                type="text"
                                autoComplete="username"
                                autoFocus
                                placeholder="Contoh: maya.kasir"
                                value={username}
                                onChange={(event) => setUsername(event.target.value)}
                                required
                            />
                            <Input
                                label="Kata Sandi"
                                id="password"
                                name="password"
                                type={showPassword ? 'text' : 'password'}
                                autoComplete="current-password"
                                placeholder="Masukkan kata sandi"
                                value={password}
                                onChange={(event) => setPassword(event.target.value)}
                                required
                                endAdornment={
                                    <button
                                        type="button"
                                        aria-label={
                                            showPassword
                                                ? 'Sembunyikan kata sandi'
                                                : 'Tampilkan kata sandi'
                                        }
                                        aria-pressed={showPassword}
                                        aria-controls="password"
                                        onClick={() => setShowPassword((visible) => !visible)}
                                        className="inline-flex h-8 w-8 items-center justify-center rounded-control mr-1 text-on-surface-variant transition duration-100 ease-state hover:bg-surface-container hover:text-on-surface focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
                                    >
                                        {showPassword ? (
                                            <EyeOff
                                                className="h-[18px] w-[18px]"
                                                aria-hidden="true"
                                            />
                                        ) : (
                                            <Eye
                                                className="h-[18px] w-[18px]"
                                                aria-hidden="true"
                                            />
                                        )}
                                    </button>
                                }
                            />
                            <div className="pt-1">
                                <Checkbox
                                    label="Ingat saya di perangkat ini"
                                    checked={remember}
                                    onChange={(event) => setRemember(event.target.checked)}
                                />
                            </div>
                            <div className="pt-2">
                                <Button type="submit" className="w-full min-h-11" loading={submitting}>
                                    Masuk
                                </Button>
                            </div>
                        </form>
                    </div>
                </section>
                <footer className="mt-6 flex flex-col gap-1 px-1 text-body-sm text-on-surface-variant sm:flex-row sm:items-center sm:justify-between">
                    <span>Percetakan Alja Digital Printing</span>
                    <span>Kendala akses? Hubungi Manajer Cabang</span>
                </footer>
            </div>
        </main>
    );
}
