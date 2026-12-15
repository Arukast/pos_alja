import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api, type BranchSettingsPayload } from '../../api/queries';
import type { Branch } from '../../api/types';
import { PageBanner } from '../../components/PageBanner';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { Textarea } from '../../components/ui/Textarea';
import { Toast } from '../../components/ui/Toast';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { DEFAULT_RECEIPT_SETTINGS, formatTermsText, parseTermsText } from '../../lib/receiptSettings';

export interface BranchSettingsForm {
    phone: string;
    address: string;
    reseller_discount_percent: string;
    min_dp_percent: string;
    priority_high_fee_type: 'percent' | 'flat';
    priority_high_fee_value: string;
    priority_urgent_fee_type: 'percent' | 'flat';
    priority_urgent_fee_value: string;
    receipt_paper_width: '80mm' | '58mm';
    receipt_header_note: string;
    receipt_payment_info: string;
    receipt_terms: string;
    receipt_footer: string;
}

const priorityTypeOptions = [
    { value: 'percent', label: 'Persen (%)' },
    { value: 'flat', label: 'Nominal (Rp)' },
];

const receiptPaperWidthOptions = [
    { value: '80mm', label: '80mm' },
    { value: '58mm', label: '58mm' },
];

const formFromBranch = (branch: Branch): BranchSettingsForm => {
    const receipt = branch.receipt_settings;

    return {
        phone: branch.phone ?? '',
        address: branch.address ?? '',
        reseller_discount_percent: branch.reseller_discount_percent,
        min_dp_percent: branch.min_dp_percent,
        priority_high_fee_type: branch.priority_high_fee_type,
        priority_high_fee_value: branch.priority_high_fee_value,
        priority_urgent_fee_type: branch.priority_urgent_fee_type,
        priority_urgent_fee_value: branch.priority_urgent_fee_value,
        receipt_paper_width: receipt?.paper_width ?? '80mm',
        receipt_header_note: receipt?.header_note ?? '',
        receipt_payment_info: receipt?.payment_info ?? '',
        receipt_terms: receipt?.has_custom_terms ? formatTermsText(receipt.terms) : '',
        receipt_footer: receipt?.has_custom_footer ? receipt.footer : '',
    };
};

/** Whitelist: name, code, and active status stay owner-managed. */
export function branchSettingsPayload(form: BranchSettingsForm): BranchSettingsPayload {
    const receiptTerms = parseTermsText(form.receipt_terms);
    const receiptHeaderNote = form.receipt_header_note.trim();
    const receiptPaymentInfo = form.receipt_payment_info.trim();
    const receiptFooter = form.receipt_footer.trim();

    return {
        phone: form.phone,
        address: form.address,
        reseller_discount_percent:
            form.reseller_discount_percent === '' ? '0' : form.reseller_discount_percent,
        min_dp_percent: form.min_dp_percent === '' ? '70' : form.min_dp_percent,
        priority_high_fee_type: form.priority_high_fee_type,
        priority_high_fee_value: form.priority_high_fee_value === '' ? '0' : form.priority_high_fee_value,
        priority_urgent_fee_type: form.priority_urgent_fee_type,
        priority_urgent_fee_value:
            form.priority_urgent_fee_value === '' ? '0' : form.priority_urgent_fee_value,
        receipt_paper_width: form.receipt_paper_width === '58mm' ? '58mm' : '80mm',
        receipt_header_note: receiptHeaderNote === '' ? null : receiptHeaderNote,
        receipt_payment_info: receiptPaymentInfo === '' ? null : receiptPaymentInfo,
        receipt_terms: receiptTerms.length > 0 ? receiptTerms : null,
        receipt_footer: receiptFooter === '' ? null : receiptFooter,
    };
}

export function BranchSettingsPage() {
    const queryClient = useQueryClient();
    const query = useQuery({
        queryKey: ['manager', 'branch-settings'],
        queryFn: () => api.branchSettings(),
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [draft, setDraft] = useState<BranchSettingsForm | null>(null);
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(
        null
    );

    const branch = query.data?.branch;
    const form = draft ?? (branch ? formFromBranch(branch) : null);
    const setField = (patch: Partial<BranchSettingsForm>) => {
        if (form) {
            setDraft({ ...form, ...patch });
        }
    };

    const save = useMutation({
        mutationFn: (values: BranchSettingsForm) =>
            api.updateBranchSettings(branchSettingsPayload(values)),
        onMutate: () => setErrors({}),
        onSuccess: (response) => {
            queryClient.setQueryData(['manager', 'branch-settings'], response);
            setDraft(null);
            void queryClient.invalidateQueries({ queryKey: ['manager', 'branch-settings'] });
            void queryClient.invalidateQueries({ queryKey: ['quote-options'] });
            void queryClient.invalidateQueries({ queryKey: ['branches'] });
            setErrors({});
            setNotice({ message: 'Pengaturan cabang disimpan.', tone: 'success' });
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow="Konfigurasi"
                title="Pengaturan Cabang"
                description="Kontak, diskon reseller, minimal DP, biaya prioritas, dan pengaturan nota cabang Anda."
            />

            {notice ? (
                <Toast
                    message={notice.message}
                    tone={notice.tone}
                    onClose={() => setNotice(null)}
                />
            ) : null}

            <Card>
                <CardHeader>
                    <div>
                        <h2 className="font-semibold">Informasi Cabang</h2>
                        <p className="text-light-muted text-sm dark:text-gray-400">
                            Nama, kode, dan status aktif cabang dikelola oleh Pemilik.
                        </p>
                    </div>
                </CardHeader>
                <CardBody>
                    {query.isLoading ? (
                        <div role="status" className="flex justify-center py-6">
                            <Spinner className="text-brand-primary h-5 w-5" />
                        </div>
                    ) : query.isError ? (
                        <EmptyState
                            title="Pengaturan cabang gagal dimuat"
                            description="Periksa koneksi lalu coba lagi."
                            action={
                                <Button variant="secondary" onClick={() => query.refetch()}>
                                    Coba lagi
                                </Button>
                            }
                        />
                    ) : branch && form ? (
                        <div className="space-y-6">
                            <dl className="grid gap-4 sm:grid-cols-2">
                                <div>
                                    <dt className="text-light-muted text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                        Nama Cabang
                                    </dt>
                                    <dd className="mt-1 text-sm font-medium break-words">
                                        {branch.name}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-light-muted text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                        Kode Cabang
                                    </dt>
                                    <dd className="mt-1 text-sm font-medium">{branch.code ?? '-'}</dd>
                                </div>
                            </dl>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <Input
                                    label="Telepon"
                                    value={form.phone}
                                    error={errors.phone}
                                    onChange={(event) => setField({ phone: event.target.value })}
                                />
                                <Input
                                    label="Alamat"
                                    value={form.address}
                                    error={errors.address}
                                    onChange={(event) => setField({ address: event.target.value })}
                                />
                                <Input
                                    label="Diskon Reseller (%)"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value={form.reseller_discount_percent}
                                    error={errors.reseller_discount_percent}
                                    onChange={(event) =>
                                        setField({ reseller_discount_percent: event.target.value })
                                    }
                                />
                                <Input
                                    label="Minimal DP (%)"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value={form.min_dp_percent}
                                    error={errors.min_dp_percent}
                                    onChange={(event) =>
                                        setField({ min_dp_percent: event.target.value })
                                    }
                                />
                            </div>

                            <div>
                                <h3 className="mb-3 font-semibold">Biaya Prioritas</h3>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Select
                                        label="Tipe Biaya Tinggi"
                                        value={form.priority_high_fee_type}
                                        error={errors.priority_high_fee_type}
                                        onChange={(event) =>
                                            setField({
                                                priority_high_fee_type: event.target
                                                    .value as BranchSettingsForm['priority_high_fee_type'],
                                            })
                                        }
                                    >
                                        {priorityTypeOptions.map((option) => (
                                            <option key={option.value} value={option.value}>
                                                {option.label}
                                            </option>
                                        ))}
                                    </Select>
                                    <Input
                                        label="Nilai Biaya Tinggi"
                                        type="number"
                                        min="0"
                                        max={form.priority_high_fee_type === 'percent' ? '100' : undefined}
                                        step="0.01"
                                        value={form.priority_high_fee_value}
                                        error={errors.priority_high_fee_value}
                                        onChange={(event) =>
                                            setField({
                                                priority_high_fee_value: event.target.value,
                                            })
                                        }
                                    />
                                    <Select
                                        label="Tipe Biaya Urgent"
                                        value={form.priority_urgent_fee_type}
                                        error={errors.priority_urgent_fee_type}
                                        onChange={(event) =>
                                            setField({
                                                priority_urgent_fee_type: event.target
                                                    .value as BranchSettingsForm['priority_urgent_fee_type'],
                                            })
                                        }
                                    >
                                        {priorityTypeOptions.map((option) => (
                                            <option key={option.value} value={option.value}>
                                                {option.label}
                                            </option>
                                        ))}
                                    </Select>
                                    <Input
                                        label="Nilai Biaya Urgent"
                                        type="number"
                                        min="0"
                                        max={form.priority_urgent_fee_type === 'percent' ? '100' : undefined}
                                        step="0.01"
                                        value={form.priority_urgent_fee_value}
                                        error={errors.priority_urgent_fee_value}
                                        onChange={(event) =>
                                            setField({
                                                priority_urgent_fee_value: event.target.value,
                                            })
                                        }
                                    />
                                </div>
                            </div>

                            <div>
                                <h3 className="mb-3 font-semibold">Pengaturan Nota</h3>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Select
                                        label="Lebar Kertas Nota"
                                        value={form.receipt_paper_width}
                                        error={errors.receipt_paper_width}
                                        onChange={(event) =>
                                            setField({
                                                receipt_paper_width: event.target
                                                    .value as BranchSettingsForm['receipt_paper_width'],
                                            })
                                        }
                                    >
                                        {receiptPaperWidthOptions.map((option) => (
                                            <option key={option.value} value={option.value}>
                                                {option.label}
                                            </option>
                                        ))}
                                    </Select>
                                    <Input
                                        label="Catatan Header"
                                        value={form.receipt_header_note}
                                        placeholder="Contoh: WA CS 0812-3456-7890 / jam operasional"
                                        error={errors.receipt_header_note}
                                        onChange={(event) =>
                                            setField({ receipt_header_note: event.target.value })
                                        }
                                    />
                                    <div className="sm:col-span-2">
                                        <Textarea
                                            label="Informasi Pembayaran"
                                            value={form.receipt_payment_info}
                                            placeholder="Contoh: Transfer BCA 123456789 a.n. Alja Digital Printing"
                                            error={errors.receipt_payment_info}
                                            onChange={(event) =>
                                                setField({ receipt_payment_info: event.target.value })
                                            }
                                        />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <Textarea
                                            label="Syarat & Ketentuan"
                                            value={form.receipt_terms}
                                            placeholder={formatTermsText(
                                                DEFAULT_RECEIPT_SETTINGS.terms
                                            )}
                                            hint="Satu baris per syarat. Kosongkan untuk memakai teks bawaan."
                                            error={errors.receipt_terms}
                                            onChange={(event) =>
                                                setField({ receipt_terms: event.target.value })
                                            }
                                        />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <Input
                                            label="Footer Nota"
                                            value={form.receipt_footer}
                                            placeholder={DEFAULT_RECEIPT_SETTINGS.footer}
                                            error={errors.receipt_footer}
                                            onChange={(event) =>
                                                setField({ receipt_footer: event.target.value })
                                            }
                                        />
                                    </div>
                                </div>
                            </div>

                            <Button loading={save.isPending} onClick={() => save.mutate(form)}>
                                Simpan pengaturan
                            </Button>
                        </div>
                    ) : null}
                </CardBody>
            </Card>
        </div>
    );
}
