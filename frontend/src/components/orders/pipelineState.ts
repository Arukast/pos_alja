import { formatDate } from '../../lib/dates';

export type PipelineStageKey = 'queue' | 'design' | 'production' | 'pickup' | 'done';
export type PipelineStageState = 'completed' | 'active' | 'pending' | 'skipped' | 'blocked' | 'failed';

export interface PipelineStage {
    key: PipelineStageKey;
    label: string;
    state: PipelineStageState;
    timestamp: string | null;
    note: string | null;
}

export interface PipelineOrderInput {
    status: number;
    requires_design: boolean;
    design_status: number;
    design_approved_at?: string | null;
    ordered_at: string;
    pickup_status: number;
    is_outsourced?: boolean;
    outsource_status?: string | null;
    outsource_sent_at?: string | null;
    outsource_received_at?: string | null;
    blocked_reasons?: readonly string[];
}

export interface PipelineContextInput {
    pickupAt?: string | null;
    invoiceStatus?: number;
    cancelReason?: string | null;
}

export interface PipelineResult {
    stages: PipelineStage[];
    terminal: { state: 'failed' | 'cancelled'; label: string; note: string | null } | null;
    blockedNotes: string[];
}

const stageLabels: Record<PipelineStageKey, string> = {
    queue: 'Antrean',
    design: 'Desain / Prepress',
    production: 'Cetak & Finishing',
    pickup: 'Siap Diambil',
    done: 'Selesai',
};

function stage(
    key: PipelineStageKey,
    state: PipelineStageState,
    timestamp: string | null = null,
    note: string | null = null
): PipelineStage {
    return { key, label: stageLabels[key], state, timestamp, note };
}

function formatted(value: string | null | undefined): string | null {
    return value ? formatDate(value) : null;
}

function designStageForCompleted(order: PipelineOrderInput): PipelineStage {
    if (!order.requires_design) {
        return stage('design', 'skipped', null, 'Tidak diperlukan');
    }

    return stage('design', 'completed', formatted(order.design_approved_at));
}

function blockedNotesFor(order: PipelineOrderInput): string[] {
    if (order.status !== 0 || !order.blocked_reasons) {
        return [];
    }

    const notes: string[] = [];

    if (order.blocked_reasons.includes('payment')) {
        notes.push('Menunggu pembayaran');
    }

    if (order.blocked_reasons.includes('design')) {
        notes.push('Menunggu desain');
    }

    return notes;
}

export function buildPipelineStages(
    order: PipelineOrderInput,
    context: PipelineContextInput = {}
): PipelineResult {
    if (order.status === 4 || context.invoiceStatus === 3) {
        return {
            stages: [
                stage('queue', 'pending'),
                order.requires_design
                    ? stage('design', 'pending')
                    : stage('design', 'skipped', null, 'Tidak diperlukan'),
                stage('production', 'pending'),
                stage('pickup', 'pending'),
                stage('done', 'pending'),
            ],
            terminal: {
                state: 'cancelled',
                label: 'Dibatalkan',
                note: context.cancelReason ? `Alasan: ${context.cancelReason}` : null,
            },
            blockedNotes: [],
        };
    }

    if (order.status === 3) {
        const design =
            order.design_status === 2
                ? stage('design', 'completed', formatted(order.design_approved_at))
                : order.requires_design
                  ? stage('design', 'pending')
                  : stage('design', 'skipped', null, 'Tidak diperlukan');

        return {
            stages: [
                stage('queue', 'completed', formatted(order.ordered_at)),
                design,
                stage('production', 'failed', null, 'Gagal'),
                stage('pickup', 'pending'),
                stage('done', 'pending'),
            ],
            terminal: { state: 'failed', label: 'Gagal', note: null },
            blockedNotes: [],
        };
    }

    if (order.status === 0) {
        const design = !order.requires_design
            ? stage('design', 'skipped', null, 'Tidak diperlukan')
            : order.design_status === 1
              ? stage('design', 'active', null, 'Sedang Desain')
              : order.design_status === 2
                ? stage('design', 'completed', formatted(order.design_approved_at))
                : stage('design', 'pending', null, 'Menunggu desain');

        return {
            stages: [
                stage('queue', 'active', formatted(order.ordered_at)),
                design,
                stage('production', 'pending'),
                stage('pickup', 'pending'),
                stage('done', 'pending'),
            ],
            terminal: null,
            blockedNotes: blockedNotesFor(order),
        };
    }

    if (order.status === 1) {
        const productionNote =
            order.is_outsourced && order.outsource_status === 'at_vendor'
                ? order.outsource_sent_at
                    ? `Di makloon · ${formatDate(order.outsource_sent_at)}`
                    : 'Di makloon'
                : null;

        return {
            stages: [
                stage('queue', 'completed', formatted(order.ordered_at)),
                designStageForCompleted(order),
                stage('production', 'active', null, productionNote),
                stage('pickup', 'pending'),
                stage('done', 'pending'),
            ],
            terminal: null,
            blockedNotes: blockedNotesFor(order),
        };
    }

    if (order.status === 2) {
        const productionNote = order.outsource_received_at
            ? `Diterima dari makloon · ${formatDate(order.outsource_received_at)}`
            : null;
        const pickedUp = order.pickup_status === 1;

        return {
            stages: [
                stage('queue', 'completed', formatted(order.ordered_at)),
                designStageForCompleted(order),
                stage('production', 'completed', null, productionNote),
                pickedUp
                    ? stage('pickup', 'completed', formatted(context.pickupAt))
                    : stage('pickup', 'active'),
                pickedUp ? stage('done', 'completed') : stage('done', 'pending'),
            ],
            terminal: null,
            blockedNotes: blockedNotesFor(order),
        };
    }

    return {
        stages: [
            stage('queue', 'active', formatted(order.ordered_at)),
            stage('design', 'pending'),
            stage('production', 'pending'),
            stage('pickup', 'pending'),
            stage('done', 'pending'),
        ],
        terminal: null,
        blockedNotes: blockedNotesFor(order),
    };
}
