import { Check, Clock, TriangleAlert } from 'lucide-react';

import { cn } from '../../lib/cn';
import { Badge } from '../ui/Badge';
import {
    buildPipelineStages,
    type PipelineContextInput,
    type PipelineOrderInput,
    type PipelineStage,
    type PipelineStageState,
} from './pipelineState';

const srOnlyStateText: Record<PipelineStageState, string> = {
    completed: 'Selesai',
    active: 'Aktif',
    pending: 'Menunggu',
    skipped: 'Tidak diperlukan',
    blocked: 'Menunggu',
    failed: 'Gagal',
};

const iconContainerClasses: Record<PipelineStageState, string> = {
    completed: 'border-success bg-success-container text-on-success-container',
    active: 'border-primary bg-primary-container text-on-primary-container ring-2 ring-primary',
    pending: 'border-outline-variant bg-surface text-on-surface-variant',
    skipped: 'border-dashed border-outline-variant bg-surface text-on-surface-variant',
    blocked: 'border-outline-variant bg-warning-container text-on-warning-container',
    failed: 'border-error bg-error-container text-on-error-container',
};

const labelClasses: Record<PipelineStageState, string> = {
    completed: 'text-on-surface',
    active: 'text-on-surface',
    pending: 'text-on-surface-variant',
    skipped: 'text-on-surface-variant',
    blocked: 'text-on-warning-container',
    failed: 'text-error',
};

function StageIcon({ state }: { state: PipelineStageState }) {
    if (state === 'completed') {
        return <Check className="h-3.5 w-3.5" aria-hidden="true" />;
    }

    if (state === 'failed' || state === 'blocked') {
        return state === 'failed' ? (
            <TriangleAlert className="h-3.5 w-3.5" aria-hidden="true" />
        ) : (
            <Clock className="h-3.5 w-3.5" aria-hidden="true" />
        );
    }

    if (state === 'active') {
        return <Clock className="h-3.5 w-3.5" aria-hidden="true" />;
    }

    return <span aria-hidden="true" className="h-1.5 w-1.5 rounded-pill bg-current" />;
}

function StageItem({ stage }: { stage: PipelineStage }) {
    return (
        <li
            aria-current={stage.state === 'active' ? 'step' : undefined}
            className={cn(
                'flex min-w-0 items-start gap-2',
                stage.state === 'active' && 'rounded-control'
            )}
        >
            <span
                aria-hidden="true"
                className={cn(
                    'inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-pill border',
                    iconContainerClasses[stage.state]
                )}
            >
                <StageIcon state={stage.state} />
            </span>
            <span className="min-w-0">
                <span className={cn('block text-sm font-medium', labelClasses[stage.state])}>
                    {stage.label}
                    <span className="sr-only">{` (${srOnlyStateText[stage.state]})`}</span>
                </span>
                {stage.timestamp ? (
                    <span className="block font-mono text-mono-sm text-on-surface-variant">
                        {stage.timestamp}
                    </span>
                ) : null}
                {stage.note ? (
                    <span className="block text-label-sm text-on-surface-variant">{stage.note}</span>
                ) : null}
            </span>
        </li>
    );
}

export function PipelineStepper({
    order,
    context,
    variant = 'full',
    className,
}: {
    order: PipelineOrderInput;
    context?: PipelineContextInput;
    variant?: 'full' | 'compact';
    className?: string;
}) {
    const result = buildPipelineStages(order, context);
    const isCompact = variant === 'compact';

    return (
        <div className={className} data-variant={variant}>
            {result.terminal?.state === 'cancelled' ? (
                <p className="mb-2 rounded-control border border-outline-variant bg-error-container px-3 py-2 text-sm text-on-error-container">
                    <span className="font-semibold">{result.terminal.label}</span>
                    {result.terminal.note ? <span>{` — ${result.terminal.note}`}</span> : null}
                </p>
            ) : null}
            <ol
                aria-label="Tahap produksi"
                className={
                    isCompact
                        ? 'grid grid-cols-2 gap-x-3 gap-y-2'
                        : 'grid grid-cols-2 gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5'
                }
            >
                {result.stages.map((stage) => (
                    <StageItem key={stage.key} stage={stage} />
                ))}
            </ol>
            {result.blockedNotes.length > 0 ? (
                <div className="mt-2 flex flex-wrap gap-2">
                    {result.blockedNotes.map((note) => (
                        <Badge key={note} tone="warning">
                            {note}
                        </Badge>
                    ))}
                </div>
            ) : null}
        </div>
    );
}
