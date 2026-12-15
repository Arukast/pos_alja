<?php

declare(strict_types=1);

namespace App\Support;

use Closure;

final class BranchReceiptSettings
{
    public const DEFAULT_PAPER_WIDTH = '80mm';

    public const DEFAULT_FOOTER = 'Terima kasih atas pesanan Anda.';

    /**
     * @return list<string>
     */
    public static function defaultTerms(): array
    {
        return [
            '1. Pesanan ACC & DP tidak dapat dibatalkan.',
            '2. Kesalahan desain/ketik pada file siap cetak di luar tanggung jawab kami.',
            '3. Toleransi perbedaan warna layar & cetak.',
            '4. Komplain maks. 1x24 jam setelah ambil.',
            '5. Batas simpan barang maks. 30 hari.',
            '6. Wajib tunjukkan nota saat pengambilan.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'receipt_paper_width' => ['sometimes', 'string', 'in:80mm,58mm'],
            'receipt_header_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'receipt_payment_info' => ['sometimes', 'nullable', 'string', 'max:500'],
            'receipt_terms' => ['sometimes', 'nullable', 'array', 'max:10'],
            'receipt_terms.*' => [
                'bail',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null || (is_string($value) && trim($value) === '')) {
                        $fail('Setiap baris syarat dan ketentuan tidak boleh kosong.');
                    } elseif (! is_string($value)) {
                        $fail('Setiap baris syarat dan ketentuan harus berupa teks.');
                    }
                },
                'string',
                'max:200',
            ],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'receipt_paper_width.string' => 'Lebar kertas nota harus berupa teks.',
            'receipt_paper_width.in' => 'Lebar kertas nota harus 80mm atau 58mm.',
            'receipt_header_note.string' => 'Catatan header nota harus berupa teks.',
            'receipt_header_note.max' => 'Catatan header nota maksimal 255 karakter.',
            'receipt_payment_info.string' => 'Informasi pembayaran nota harus berupa teks.',
            'receipt_payment_info.max' => 'Informasi pembayaran nota maksimal 500 karakter.',
            'receipt_terms.array' => 'Syarat dan ketentuan harus berupa daftar.',
            'receipt_terms.max' => 'Syarat dan ketentuan maksimal 10 baris.',
            'receipt_terms.*.string' => 'Setiap baris syarat dan ketentuan harus berupa teks.',
            'receipt_terms.*.max' => 'Setiap baris syarat dan ketentuan maksimal 200 karakter.',
            'receipt_footer.string' => 'Footer nota harus berupa teks.',
            'receipt_footer.max' => 'Footer nota maksimal 255 karakter.',
        ];
    }

    /**
     * Merge validated flat receipt keys into the branch settings payload.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function merge(array $existing, array $data): array
    {
        $settings = $existing;

        if (array_key_exists('receipt_paper_width', $data)) {
            $paperWidth = self::normalizeString($data['receipt_paper_width']);

            if ($paperWidth === null) {
                unset($settings['receipt_paper_width']);
            } else {
                $settings['receipt_paper_width'] = $paperWidth;
            }
        }

        if (array_key_exists('receipt_header_note', $data)) {
            self::assignStringSetting($settings, 'receipt_header_note', $data['receipt_header_note']);
        }

        if (array_key_exists('receipt_payment_info', $data)) {
            self::assignStringSetting($settings, 'receipt_payment_info', $data['receipt_payment_info']);
        }

        if (array_key_exists('receipt_terms', $data)) {
            $terms = self::normalizeTerms($data['receipt_terms']);

            if ($terms === []) {
                unset($settings['receipt_terms']);
            } else {
                $settings['receipt_terms'] = $terms;
            }
        }

        if (array_key_exists('receipt_footer', $data)) {
            self::assignStringSetting($settings, 'receipt_footer', $data['receipt_footer']);
        }

        return $settings;
    }

    /**
     * @return array{
     *     paper_width: string,
     *     header_note: string|null,
     *     payment_info: string|null,
     *     terms: list<string>,
     *     footer: string,
     *     has_custom_terms: bool,
     *     has_custom_footer: bool
     * }
     */
    public static function present(mixed $rawSettings): array
    {
        $raw = is_array($rawSettings) ? $rawSettings : [];
        $receipt = self::receipt($raw);

        return [
            ...$receipt,
            'has_custom_terms' => self::normalizeTerms($raw['receipt_terms'] ?? null) !== [],
            'has_custom_footer' => self::normalizeString($raw['receipt_footer'] ?? null) !== null,
        ];
    }

    /**
     * @return array{
     *     paper_width: string,
     *     header_note: string|null,
     *     payment_info: string|null,
     *     terms: list<string>,
     *     footer: string
     * }
     */
    public static function receipt(mixed $rawSettings): array
    {
        $raw = is_array($rawSettings) ? $rawSettings : [];

        $paperWidth = self::normalizeString($raw['receipt_paper_width'] ?? null);

        if (! in_array($paperWidth, ['80mm', '58mm'], true)) {
            $paperWidth = self::DEFAULT_PAPER_WIDTH;
        }

        $terms = self::normalizeTerms($raw['receipt_terms'] ?? null);
        $footer = self::normalizeString($raw['receipt_footer'] ?? null);

        return [
            'paper_width' => $paperWidth,
            'header_note' => self::normalizeString($raw['receipt_header_note'] ?? null),
            'payment_info' => self::normalizeString($raw['receipt_payment_info'] ?? null),
            'terms' => $terms === [] ? self::defaultTerms() : $terms,
            'footer' => $footer ?? self::DEFAULT_FOOTER,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private static function assignStringSetting(array &$settings, string $key, mixed $value): void
    {
        $normalized = self::normalizeString($value);

        if ($normalized === null) {
            unset($settings[$key]);
        } else {
            $settings[$key] = $normalized;
        }
    }

    private static function normalizeString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return list<string>
     */
    private static function normalizeTerms(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $terms = [];

        foreach ($value as $term) {
            if (! is_string($term)) {
                continue;
            }

            $trimmed = trim($term);

            if ($trimmed !== '') {
                $terms[] = $trimmed;
            }
        }

        return $terms;
    }
}
