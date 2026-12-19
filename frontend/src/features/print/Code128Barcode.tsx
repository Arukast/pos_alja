import type { JSX } from 'react';

import { encodeCode128B } from '../../lib/code128';

type BarRun = {
    x: number;
    width: number;
};

function barRuns(modules: string): BarRun[] {
    const runs: BarRun[] = [];
    let runStart = -1;
    for (let index = 0; index < modules.length; index += 1) {
        if (modules[index] === '1') {
            if (runStart === -1) {
                runStart = index;
            }
        } else if (runStart !== -1) {
            runs.push({ x: runStart, width: index - runStart });
            runStart = -1;
        }
    }
    if (runStart !== -1) {
        runs.push({ x: runStart, width: modules.length - runStart });
    }
    return runs;
}

export function Code128Barcode(props: {
    value: string;
    className?: string;
}): JSX.Element | null {
    const encoded = encodeCode128B(props.value);
    if (encoded === null) {
        return null;
    }

    return (
        <svg
            role="img"
            aria-label={`Barcode ${props.value}`}
            data-testid="receipt-barcode"
            shapeRendering="crispEdges"
            preserveAspectRatio="none"
            viewBox={`0 0 ${encoded.modules.length} 40`}
            className={props.className}
        >
            {barRuns(encoded.modules).map((run) => (
                <rect key={run.x} fill="#000" height="40" x={run.x} width={run.width} />
            ))}
        </svg>
    );
}
