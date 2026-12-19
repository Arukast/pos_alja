import { cn } from '../../lib/cn';
import { Badge } from '../ui/Badge';

const extensionLabels: Record<string, string> = {
    pdf: 'PDF',
    cdr: 'CDR',
    tiff: 'TIFF',
    tif: 'TIFF',
    ai: 'AI',
    jpg: 'JPG',
    jpeg: 'JPG',
    png: 'PNG',
    psd: 'PSD',
    eps: 'EPS',
    svg: 'SVG',
    zip: 'ZIP',
};

export function fileTypeFromName(fileName: string): string {
    const trimmed = fileName.trim();
    const dotIndex = trimmed.lastIndexOf('.');

    if (dotIndex <= 0 || dotIndex === trimmed.length - 1) {
        return 'FILE';
    }

    const extension = trimmed.slice(dotIndex + 1).toLowerCase();

    return extensionLabels[extension] ?? extension.toUpperCase().slice(0, 5);
}

export function truncateFileName(fileName: string, maxLength = 44): string {
    if (fileName.length <= maxLength) {
        return fileName;
    }

    const dotIndex = fileName.lastIndexOf('.');
    const ext = dotIndex > 0 ? fileName.slice(dotIndex) : '';
    const avail = maxLength - ext.length - 1;

    if (avail < 0) {
        return maxLength > 0 ? `${fileName.slice(0, maxLength - 1)}…` : '…';
    }

    const head = Math.ceil(avail / 2);
    const tail = avail - head;
    const tailText =
        tail > 0 ? fileName.slice(fileName.length - ext.length - tail) : ext;

    return `${fileName.slice(0, head)}…${tailText}`;
}

export function FileProofCard({
    fileName,
    compact = false,
    className,
}: {
    fileName: string;
    compact?: boolean;
    className?: string;
}) {
    if (!fileName.trim()) {
        return null;
    }

    // Compact cells are narrow: middle-truncate earlier so CSS end-truncation
    // cannot clip the extension (full name stays in title/DOM).
    const displayName = truncateFileName(fileName, compact ? 24 : 44);
    const truncated = displayName !== fileName;

    return (
        <div className={cn('flex min-w-0 items-center', compact ? 'gap-2' : 'gap-3', className)}>
            <Badge tone="neutral" className="shrink-0 font-mono uppercase">
                {fileTypeFromName(fileName)}
            </Badge>
            <span
                title={fileName}
                className="block min-w-0 truncate font-mono text-mono-sm text-on-surface"
            >
                {displayName}
                {truncated ? <span className="sr-only">{fileName}</span> : null}
            </span>
        </div>
    );
}
