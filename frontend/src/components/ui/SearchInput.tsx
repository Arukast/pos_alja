import { Input, type InputProps } from './Input';
import { Kbd } from './Kbd';

export interface SearchInputProps extends InputProps {}

export function SearchInput({ labelAccessory, ...props }: SearchInputProps) {
    return (
        <Input
            {...props}
            labelAccessory={
                <>
                    {labelAccessory}
                    <Kbd label="Pintasan / atau Ctrl+K untuk fokus ke pencarian">/</Kbd>
                </>
            }
            data-shortcut-search="true"
            aria-keyshortcuts="/ Control+K"
        />
    );
}
