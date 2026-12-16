import { cn } from '../../lib/cn';

export function TruncatedText({
    text,
    className,
    as = 'span',
}: {
    text: string;
    className?: string;
    as?: 'span' | 'p' | 'div';
}) {
    const classes = cn('block min-w-0 overflow-hidden text-ellipsis whitespace-nowrap', className);

    if (as === 'p') {
        return (
            <p title={text} className={classes}>
                {text}
            </p>
        );
    }

    if (as === 'div') {
        return (
            <div title={text} className={classes}>
                {text}
            </div>
        );
    }

    return (
        <span title={text} className={classes}>
            {text}
        </span>
    );
}
