export function PrintHeader({ className = '' }: { className?: string }) {
    return (
        <div className={`flex items-center gap-2 print-color-exact ${className}`}>
            <span className="flex gap-1" aria-hidden="true">
                <span className="bg-print-cyan h-2 w-2 rounded-[1.5px]" />
                <span className="bg-print-magenta h-2 w-2 rounded-[1.5px]" />
                <span className="bg-print-yellow h-2 w-2 rounded-[1.5px]" />
                <span className="bg-print-ink h-2 w-2 rounded-[1.5px]" />
            </span>
            <span className="text-xs font-bold uppercase tracking-[0.2em]">
                Alja Digital Printing
            </span>
        </div>
    );
}
