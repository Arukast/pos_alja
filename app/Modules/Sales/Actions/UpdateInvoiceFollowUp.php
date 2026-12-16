<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;

/** Sets the manual follow-up flag and note without touching money, production, or order status. */
final class UpdateInvoiceFollowUp
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{follow_up: bool, follow_up_note?: string|null}  $data
     */
    public function execute(Invoice $invoice, array $data, User $actor): Invoice
    {
        $updated = DB::transaction(function () use ($invoice, $data, $actor): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $before = [
                'follow_up' => (bool) $locked->follow_up,
                'follow_up_note' => $locked->follow_up_note,
            ];

            $followUp = (bool) $data['follow_up'];

            if (! $followUp) {
                $note = null;
            } elseif (array_key_exists('follow_up_note', $data)) {
                $trimmed = trim((string) $data['follow_up_note']);
                $note = $trimmed === '' ? null : $trimmed;
            } else {
                $note = $locked->follow_up_note;
            }

            $locked->follow_up = $followUp;
            $locked->follow_up_note = $note;
            $locked->save();

            $this->audit->record(
                $actor,
                'FOLLOW_UP',
                'Memperbarui tindak lanjut invoice '.$locked->invoice_number,
                $locked,
                [
                    'before' => $before,
                    'after' => [
                        'follow_up' => (bool) $locked->follow_up,
                        'follow_up_note' => $locked->follow_up_note,
                    ],
                ],
                $locked->branch_id,
            );

            return $locked->load(['customer', 'branch', 'designer', 'orders.invoice', 'payments']);
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $actor);

        return $updated;
    }
}
