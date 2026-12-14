import { useState } from 'react';

import type { ToastTone } from '../components/ui/Toast';
import { errorMessage } from '../lib/errors';

export type TableExportFormat = 'xlsx' | 'csv';

export interface ExportNotice {
    message: string;
    tone: ToastTone;
}

export function useTableExport() {
    const [exporting, setExporting] = useState<TableExportFormat | null>(null);
    const [notice, setNotice] = useState<ExportNotice | null>(null);

    const clearNotice = () => setNotice(null);

    const runExport = async (
        format: TableExportFormat,
        task: () => Promise<string>
    ): Promise<void> => {
        if (exporting !== null) {
            return;
        }

        setExporting(format);
        setNotice(null);

        try {
            const filename = await task();

            setNotice({
                message: `Berkas ${filename} berhasil diunduh.`,
                tone: 'success',
            });
        } catch (error) {
            setNotice({
                message: errorMessage(error),
                tone: 'error',
            });
        } finally {
            setExporting(null);
        }
    };

    return {
        exporting,
        notice,
        clearNotice,
        runExport,
    };
}
