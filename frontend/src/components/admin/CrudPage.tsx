import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    Fragment,
    useEffect,
    useId,
    useRef,
    useState,
    type KeyboardEvent,
    type ReactNode,
} from 'react';

import type { Paginated } from '../../api/types';
import { PageBanner } from '../PageBanner';
import { Button } from '../ui/Button';
import { Card, CardBody, CardHeader } from '../ui/Card';
import { Checkbox } from '../ui/Checkbox';
import { ConfirmDialog } from '../ui/ConfirmDialog';
import { EmptyState } from '../ui/EmptyState';
import { Input } from '../ui/Input';
import { Modal } from '../ui/Modal';
import { Pagination } from '../ui/Pagination';
import { Select } from '../ui/Select';
import { Spinner } from '../ui/Spinner';
import { Textarea } from '../ui/Textarea';
import { SortableHeader, Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../ui/Table';
import { Toast } from '../ui/Toast';
import type { ResourceColumn } from '../ResourceTable';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { listCardTitle } from '../../lib/labels';
import { invalidateListQueries, nextSort, queryKeySignature, type TableQueryParams, type TableSort } from '../../lib/sorting';

export type FormValue = string | number | boolean | string[] | Array<Record<string, unknown>>;
export type FormValues = Record<string, FormValue>;

export interface CrudField<T> {
    key: string;
    label: string;
    type?: 'text' | 'number' | 'email' | 'password' | 'select' | 'checkbox' | 'multiselect' | 'custom' | 'textarea';
    options?: Array<{ value: string; label: string }> | ((row: T | null, values: FormValues) => Array<{ value: string; label: string }>);
    emptyOptionLabel?: string;
    required?: boolean;
    defaultValue?: FormValue;
    getValue?: (row: T) => FormValue | null | undefined;
    labelFor?: (values: FormValues) => string;
    hint?: string;
    placeholder?: string;
    section?: string;
    disabledWhen?: (values: FormValues) => boolean;
    hideWhen?: (values: FormValues) => boolean;
    onChange?: (value: FormValue, values: FormValues) => FormValues | void;
    render?: (values: FormValues, setValues: (values: FormValues) => void, errors: Record<string, string>, disabled: boolean) => ReactNode;
    hideOnEdit?: boolean;
    min?: string | number;
    max?: string | number;
    step?: string | number;
    group?: string;
}

export interface CrudFieldGroup {
    id: string;
    label: string;
}

export function valuesForFields<T extends { id: string }>(row: T | null, fields: Array<CrudField<T>>): FormValues {
    const next: FormValues = {};

    for (const field of fields) {
        const current = row
            ? (field.getValue?.(row) ?? (row as Record<string, unknown>)[field.key])
            : field.defaultValue;

        if (field.type === 'multiselect' || field.type === 'custom') {
            next[field.key] = Array.isArray(current) ? current : [];
            continue;
        }

        next[field.key] = (current ?? '') as string | number | boolean;
    }

    return next;
}

export function CrudPage<T extends { id: string }>({
    eyebrow,
    title,
    cardTitle,
    cardNote,
    description,
    queryKey,
    queryFn,
    columns,
    fields,
    create,
    update,
    remove,
    canEditRow,
    pageResetKey,
    rowActions,
    rowLabel,
    editTitle,
    createLabel = 'Tambah data',
    summary,
    toolbar,
    rowClassName,
    footer,
    formFooter,
    paginated = true,
    hideBanner = false,
    notice,
    onNoticeChange,
    readOnly = false,
    viewTitle,
    initialSort = null,
    guardSave,
    selectable = false,
    selectedIds = [],
    onSelectionChange,
    fieldGroups,
}: {
    eyebrow: string;
    title: string;
    cardTitle?: string;
    cardNote?: string;
    description?: string;
    queryKey: readonly unknown[];
    queryFn: (params: TableQueryParams) => Promise<Paginated<T>>;
    columns: Array<ResourceColumn<T>>;
    fields: Array<CrudField<T>>;
    create?: (values: FormValues) => Promise<unknown>;
    update?: (id: string, values: FormValues) => Promise<unknown>;
    remove?: (id: string) => Promise<unknown>;
    canEditRow?: (row: T) => boolean;
    pageResetKey?: unknown;
    rowActions?: (row: T) => ReactNode;
    rowLabel?: (row: T) => string;
    editTitle?: (row: T) => string;
    createLabel?: string;
    summary?: ReactNode;
    toolbar?: ReactNode;
    rowClassName?: (row: T) => string | undefined;
    footer?: ReactNode;
    formFooter?: (context: {
        values: FormValues;
        editing: T | null;
        errors: Record<string, string>;
        disabled: boolean;
    }) => ReactNode;
    paginated?: boolean;
    hideBanner?: boolean;
    notice?: { message: string; tone: 'success' | 'error' } | null;
    onNoticeChange?: (notice: { message: string; tone: 'success' | 'error' } | null) => void;
    readOnly?: boolean;
    viewTitle?: string;
    initialSort?: TableSort | null;
    guardSave?: (values: FormValues, row: T | null, save: () => void) => void;
    selectable?: boolean;
    selectedIds?: string[];
    onSelectionChange?: (ids: string[]) => void;
    fieldGroups?: CrudFieldGroup[];
}) {
    const queryClient = useQueryClient();
    const [page, setPage] = useState(1);
    const [sort, setSort] = useState<TableSort | null>(initialSort);
    const keySignature = queryKeySignature(queryKey);

    // initialSort is a fixed default; only the query key drives resets.
    useEffect(() => {
        // eslint-disable-next-line react/set-state-in-effect
        setPage(1);
        setSort(initialSort ?? null);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [keySignature]);

    const [lastReset, setLastReset] = useState(pageResetKey);
    if (lastReset !== pageResetKey) {
        setLastReset(pageResetKey);
        setPage(1);
    }
    const [open, setOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const pendingDeleteId = useRef<string | null>(null);
    const pendingDeleteLabel = useRef<string | null>(null);
    const [editing, setEditing] = useState<T | null>(null);
    const [values, setValues] = useState<FormValues>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    const groups = fieldGroups !== undefined && fieldGroups.length > 0 ? fieldGroups : null;
    const firstGroupId = groups?.[0]?.id ?? '';
    const [activeGroup, setActiveGroup] = useState<string>(firstGroupId);
    const fieldGroupPrefix = useId();
    const [internalNotice, setInternalNotice] = useState<{
        message: string;
        tone: 'success' | 'error';
    } | null>(null);
    const activeNotice = notice !== undefined ? notice : internalNotice;
    const updateNotice = onNoticeChange ?? setInternalNotice;

    const query = useQuery({
        queryKey: [...queryKey, sort?.sort ?? '', sort?.direction ?? '', page],
        queryFn: () => queryFn({ page, sort: sort?.sort, direction: sort?.direction }),
    });

    const valuesFor = (row: T | null): FormValues => valuesForFields(row, fields);

    const invalidate = () => invalidateListQueries(queryClient, queryKey);

    const currentGroupId =
        groups !== null && groups.some((group) => group.id === activeGroup)
            ? activeGroup
            : firstGroupId;
    const tabId = (groupId: string) => `${fieldGroupPrefix}-tab-${groupId}`;
    const panelId = (groupId: string) => `${fieldGroupPrefix}-panel-${groupId}`;
    const groupForError = (key: string): string | null => {
        if (groups === null) {
            return null;
        }

        const exact = fields.find((field) => field.key === key);

        if (exact?.group !== undefined) {
            return exact.group;
        }

        const prefixed = [...fields]
            .filter((field) => key.startsWith(`${field.key}.`))
            .sort((a, b) => b.key.length - a.key.length)[0];

        return prefixed?.group ?? firstGroupId;
    };
    const errorCountsByGroup = new Map<string, number>();

    if (groups !== null) {
        for (const key of Object.keys(errors)) {
            const groupId = groupForError(key);

            if (groupId !== null) {
                errorCountsByGroup.set(groupId, (errorCountsByGroup.get(groupId) ?? 0) + 1);
            }
        }
    }
    const changeGroup = (groupId: string) => {
        setActiveGroup(groupId);
    };
    const handleTabKeyDown = (
        event: KeyboardEvent<HTMLButtonElement>,
        index: number
    ) => {
        if (groups === null) {
            return;
        }

        let nextIndex: number | null = null;

        if (event.key === 'ArrowRight') {
            nextIndex = (index + 1) % groups.length;
        } else if (event.key === 'ArrowLeft') {
            nextIndex = (index - 1 + groups.length) % groups.length;
        } else if (event.key === 'Home') {
            nextIndex = 0;
        } else if (event.key === 'End') {
            nextIndex = groups.length - 1;
        }

        if (nextIndex === null) {
            return;
        }

        event.preventDefault();
        const nextGroup = groups[nextIndex];
        changeGroup(nextGroup.id);
        document.getElementById(tabId(nextGroup.id))?.focus();
    };

    const save = useMutation({
        mutationFn: async () => {
            if (editing && update) {
                return update(editing.id, values);
            }

            if (!create) {
                return null;
            }

            return create(values);
        },
        onSuccess: () => {
            invalidate();
            setOpen(false);
            setEditing(null);
            updateNotice({
                message: editing ? 'Data diperbarui.' : 'Data ditambahkan.',
                tone: 'success',
            });
        },
        onError: (error) => {
            const nextErrors = mapApiErrors(error);
            setErrors(nextErrors);
            const firstErrorKey = Object.keys(nextErrors)[0];

            if (groups !== null && firstErrorKey !== undefined) {
                const errorGroupId = groupForError(firstErrorKey);

                if (errorGroupId !== null) {
                    changeGroup(errorGroupId);
                }
            }

            updateNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    const destroy = useMutation({
        mutationFn: (id: string) => {
            if (!remove) {
                return Promise.resolve();
            }

            return remove(id);
        },
        onSuccess: () => {
            invalidate();
            updateNotice({ message: 'Data dihapus.', tone: 'success' });
        },
        onError: (error) => updateNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const openCreate = () => {
        setEditing(null);
        setValues(valuesFor(null));
        setErrors({});
        setOpen(true);

        if (groups !== null) {
            changeGroup(firstGroupId);
        }
    };

    const openEdit = (row: T) => {
        setEditing(row);
        setValues(valuesFor(row));
        setErrors({});
        setOpen(true);

        if (groups !== null) {
            changeGroup(firstGroupId);
        }
    };

    const hasActions = Boolean(update || remove || rowActions || readOnly);
    const rows = query.data?.data ?? [];
    const allVisibleSelected =
        rows.length > 0 && rows.every((row) => selectedIds.includes(row.id));

    const toggleAllRows = (checked: boolean) => {
        if (!onSelectionChange) {
            return;
        }

        if (checked) {
            const visibleIds = rows.map((row) => row.id);
            onSelectionChange([...new Set([...selectedIds, ...visibleIds])]);

            return;
        }

        const visibleIds = new Set(rows.map((row) => row.id));
        onSelectionChange(selectedIds.filter((id) => !visibleIds.has(id)));
    };

    const toggleRow = (id: string, checked: boolean) => {
        if (!onSelectionChange) {
            return;
        }

        if (checked) {
            onSelectionChange(selectedIds.includes(id) ? selectedIds : [...selectedIds, id]);

            return;
        }

        onSelectionChange(selectedIds.filter((selectedId) => selectedId !== id));
    };

    const closeModal = () => {
        if (save.isPending) {
            return;
        }

        setOpen(false);
        setEditing(null);
    };

    const renderField = (field: CrudField<T>): ReactNode => {
        if (editing && field.hideOnEdit) {
            return null;
        }

        if (field.hideWhen?.(values)) {
            return null;
        }

        const value = values[field.key] ?? '';
        const error = errors[field.key];
        const label = field.labelFor?.(values) ?? field.label;
        const fieldOptions = typeof field.options === 'function'
            ? field.options(editing, values)
            : field.options;
        const applyChange = (next: FormValue) => {
            setValues(field.onChange?.(next, values) ?? { ...values, [field.key]: next });
        };

        if (field.type === 'multiselect') {
            const selectedIds = (Array.isArray(value) ? value : []) as string[];
            const disabled = field.disabledWhen?.(values) ?? false;

            return (
                <fieldset key={field.key} className="space-y-2">
                    <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                        {label}
                    </legend>
                    <div className="border-light-border dark:border-surface-300 max-h-48 space-y-2 overflow-y-auto rounded-xl border p-3">
                        {(fieldOptions ?? []).length === 0 ? (
                            <p className="text-light-muted text-xs dark:text-gray-400">
                                Belum ada pilihan.
                            </p>
                        ) : (
                            (fieldOptions ?? []).map((option) => {
                                const checked = selectedIds.includes(option.value);

                                return (
                                    <Checkbox
                                        key={option.value}
                                        label={option.label}
                                        checked={checked}
                                        disabled={readOnly || disabled}
                                        onChange={(event) => {
                                            const next = event.target.checked
                                                ? [...selectedIds, option.value]
                                                : selectedIds.filter(
                                                      (id) => id !== option.value
                                                  );

                                            applyChange(next);
                                        }}
                                    />
                                );
                            })
                        )}
                    </div>
                    {error ? (
                        <p className="text-xs text-red-600 dark:text-red-400">
                            {error}
                        </p>
                    ) : null}
                </fieldset>
            );
        }

        if (field.type === 'checkbox') {
            return (
                <Checkbox
                    key={field.key}
                    label={label}
                    checked={Boolean(value)}
                    error={error}
                    disabled={readOnly}
                    onChange={(event) => applyChange(event.target.checked)}
                />
            );
        }

        if (field.type === 'select') {
            return (
                <Select
                    key={field.key}
                    label={label}
                    value={String(value)}
                    error={error}
                    hint={field.hint}
                    required={field.required}
                    disabled={readOnly}
                    onChange={(event) => applyChange(event.target.value)}
                >
                    <option value="">
                        {field.emptyOptionLabel ?? field.placeholder ?? 'Pilih'}
                    </option>
                    {(fieldOptions ?? []).map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
            );
        }

        if (field.type === 'custom') {
            return <div key={field.key}>{field.render?.(values, setValues, errors, readOnly) ?? null}</div>;
        }

        if (field.type === 'textarea') {
            return (
                <Textarea
                    key={field.key}
                    label={label}
                    hint={field.hint}
                    value={String(value)}
                    error={error}
                    required={field.required}
                    placeholder={field.placeholder}
                    disabled={readOnly}
                    onChange={(event) => applyChange(event.target.value)}
                />
            );
        }

        return (
            <Input
                key={field.key}
                label={label}
                hint={field.hint}
                type={field.type ?? 'text'}
                value={String(value)}
                error={error}
                required={field.required}
                placeholder={field.placeholder}
                min={field.min}
                max={field.max}
                step={field.step}
                disabled={readOnly}
                onChange={(event) => applyChange(event.target.value)}
            />
        );
    };

    const renderFieldList = (list: Array<CrudField<T>>): ReactNode =>
        list.map((field, index) => {
            const content = renderField(field);

            if (content === null) {
                return null;
            }

            const showSection =
                Boolean(field.section) && list[index - 1]?.section !== field.section;

            return (
                <Fragment key={field.key}>
                    {showSection ? (
                        <h3 className="border-light-border dark:border-surface-300 border-t pt-2 text-sm font-semibold">
                            {field.section}
                        </h3>
                    ) : null}
                    {content}
                </Fragment>
            );
        });

    return (
        <div className="space-y-6">
            {hideBanner ? null : (
                <PageBanner eyebrow={eyebrow} title={title} description={description} />
            )}

            {summary}

            {toolbar}

            <Card>
                {create || hideBanner || cardTitle ? (
                    <CardHeader>
                        <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                            <h2 className="font-semibold">{cardTitle ?? listCardTitle(title)}</h2>
                            {cardNote ? (
                                <p className="text-light-muted-strong text-xs dark:text-gray-400">{cardNote}</p>
                            ) : null}
                        </div>
                        {create && !readOnly ? (
                            <Button size="sm" className="ml-auto" onClick={openCreate}>
                                {createLabel}
                            </Button>
                        ) : null}
                    </CardHeader>
                ) : null}
                <CardBody>
                    {query.isLoading ? (
                        <div className="flex justify-center py-10">
                            <Spinner className="text-brand-primary h-6 w-6" />
                        </div>
                    ) : query.isError ? (
                        <EmptyState
                            title="Data gagal dimuat"
                            description="Periksa koneksi lalu coba lagi."
                            action={
                                <Button variant="secondary" onClick={() => query.refetch()}>
                                    Coba lagi
                                </Button>
                            }
                        />
                    ) : (
                        <>
                            <Table ariaLabel={title}>
                                <TableHead>
                                    <TableRow>
                                        {selectable ? (
                                            <TableHeaderCell className="w-10">
                                                <Checkbox
                                                    label=""
                                                    aria-label="Pilih semua item di halaman ini"
                                                    checked={allVisibleSelected}
                                                    disabled={!onSelectionChange || rows.length === 0}
                                                    onChange={(event) =>
                                                        toggleAllRows(event.target.checked)
                                                    }
                                                />
                                            </TableHeaderCell>
                                        ) : null}
                                        {columns.map((column) => column.sortKey ? (
                                            <SortableHeader
                                                key={column.header}
                                                label={column.header}
                                                sortKey={column.sortKey}
                                                current={sort}
                                                onSort={(key) => setSort((current) => nextSort(current, key))}
                                                className={column.className}
                                            />
                                        ) : (
                                            <TableHeaderCell key={column.header} className={column.className}>
                                                {column.header}
                                            </TableHeaderCell>
                                        ))}
                                        {hasActions ? (
                                            <TableHeaderCell className="bg-light-surface border-light-border sticky right-0 border-l shadow-[-8px_0_12px_-10px_rgb(0_0_0/0.35)] dark:border-surface-300 dark:bg-surface-700">
                                                Aksi
                                            </TableHeaderCell>
                                        ) : null}
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableEmpty
                                            colSpan={
                                                columns.length +
                                                (selectable ? 1 : 0) +
                                                (hasActions ? 1 : 0)
                                            }
                                        >
                                            Belum ada data.
                                        </TableEmpty>
                                    ) : (
                                        rows.map((row) => {
                                            const label = rowLabel?.(row) ?? (row as { name?: string }).name;
                                            const showEdit =
                                                update !== undefined && (canEditRow?.(row) ?? true);
                                            const showDelete = remove !== undefined;

                                            return (
                                                <TableRow key={row.id} className={rowClassName?.(row)}>
                                                    {selectable ? (
                                                        <TableCell className="w-10">
                                                            <Checkbox
                                                                label=""
                                                                aria-label={
                                                                    label
                                                                        ? `Pilih ${label}`
                                                                        : 'Pilih baris'
                                                                }
                                                                checked={selectedIds.includes(row.id)}
                                                                disabled={!onSelectionChange}
                                                                onChange={(event) =>
                                                                    toggleRow(
                                                                        row.id,
                                                                        event.target.checked
                                                                    )
                                                                }
                                                            />
                                                        </TableCell>
                                                    ) : null}
                                                    {columns.map((column) => (
                                                        <TableCell key={column.header} className={column.className}>
                                                            {column.cell(row)}
                                                        </TableCell>
                                                    ))}
                                                    {hasActions ? (
                                                        <TableCell className="border-light-border sticky right-0 border-l bg-light-surface shadow-[-8px_0_12px_-10px_rgb(0_0_0/0.35)] dark:border-surface-300 dark:bg-surface-700">
                                                            <div className="flex flex-col items-stretch gap-1 sm:flex-row sm:flex-nowrap sm:items-center sm:justify-end sm:gap-1.5">
                                                                {rowActions?.(row)}
                                                                {readOnly ? (
                                                                    <Button
                                                                        size="xs"
                                                                        variant="secondary"
                                                                        aria-label={label ? `Lihat ${label}` : undefined}
                                                                        onClick={() => openEdit(row)}
                                                                    >
                                                                        Lihat
                                                                    </Button>
                                                                ) : (
                                                                    <>
                                                                        {showEdit ? (
                                                                            <Button
                                                                                size="xs"
                                                                                variant="secondary"
                                                                                aria-label={label ? `Ubah ${label}` : undefined}
                                                                                onClick={() => openEdit(row)}
                                                                            >
                                                                                Ubah
                                                                            </Button>
                                                                        ) : null}
                                                                        {showDelete ? (
                                                                            <Button
                                                                                size="xs"
                                                                                variant="danger"
                                                                                loading={destroy.isPending}
                                                                                aria-label={label ? `Hapus ${label}` : undefined}
                                                                                onClick={() => {
                                                                                    pendingDeleteId.current = row.id;
                                                                                    pendingDeleteLabel.current = label ?? null;
                                                                                    setDeleteOpen(true);
                                                                                }}
                                                                            >
                                                                                Hapus
                                                                            </Button>
                                                                        ) : null}
                                                                    </>
                                                                )}
                                                            </div>
                                                        </TableCell>
                                                    ) : null}
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>
                            <div className="mt-4">
                                {paginated ? (
                                    <Pagination
                                        page={query.data?.meta.current_page ?? 1}
                                        lastPage={query.data?.meta.last_page ?? 1}
                                        total={query.data?.meta.total}
                                        perPage={query.data?.meta.per_page}
                                        onPageChange={setPage}
                                    />
                                ) : null}
                            </div>
                        </>
                    )}
                </CardBody>
            </Card>

            {footer}

            <Modal
                open={open}
                onClose={closeModal}
                title={readOnly ? (viewTitle ?? 'Lihat data') : (editing ? (editTitle?.(editing) ?? 'Ubah data') : createLabel)}
                footer={
                    <>
                        {formFooter ? (
                            <div className="mr-auto flex max-w-full items-center">
                                {formFooter({
                                    values,
                                    editing,
                                    errors,
                                    disabled: readOnly || save.isPending,
                                })}
                            </div>
                        ) : null}
                        {readOnly ? (
                            <Button variant="secondary" onClick={closeModal}>
                                Tutup
                            </Button>
                        ) : (
                            <>
                                <Button variant="secondary" disabled={save.isPending} onClick={closeModal}>
                                    Batal
                                </Button>
                                <Button
                                    loading={save.isPending}
                                    onClick={() =>
                                        guardSave
                                            ? guardSave(values, editing, () => save.mutate())
                                            : save.mutate()
                                    }
                                >
                                    Simpan
                                </Button>
                            </>
                        )}
                    </>
                }
            >
                {groups !== null ? (
                    <>
                        <div
                            role="tablist"
                            aria-label="Bagian formulir"
                            className="border-light-border bg-light-surface dark:border-surface-300 dark:bg-surface-700 sticky top-0 z-10 -mx-5 -mt-5 flex flex-wrap gap-2 border-b px-5 py-3"
                        >
                            {groups.map((group, index) => {
                                const active = group.id === currentGroupId;
                                const errorCount = errorCountsByGroup.get(group.id) ?? 0;

                                return (
                                    <Button
                                        key={group.id}
                                        type="button"
                                        size="sm"
                                        variant={active ? 'primary' : 'secondary'}
                                        role="tab"
                                        id={tabId(group.id)}
                                        aria-controls={panelId(group.id)}
                                        aria-selected={active}
                                        aria-label={
                                            errorCount > 0
                                                ? `${group.label} (${errorCount} kesalahan)`
                                                : undefined
                                        }
                                        tabIndex={active ? 0 : -1}
                                        onClick={() => changeGroup(group.id)}
                                        onKeyDown={(event) => handleTabKeyDown(event, index)}
                                    >
                                        {group.label}
                                        {errorCount > 0 ? (
                                            <span
                                                aria-hidden="true"
                                                className="inline-flex min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-bold text-white"
                                            >
                                                {errorCount}
                                            </span>
                                        ) : null}
                                    </Button>
                                );
                            })}
                        </div>
                        <div className="mt-4 space-y-4">
                            {groups.map((group) => {
                                const active = group.id === currentGroupId;

                                return (
                                    <div
                                        key={group.id}
                                        id={panelId(group.id)}
                                        role="tabpanel"
                                        aria-labelledby={tabId(group.id)}
                                        hidden={!active}
                                        className="space-y-4"
                                    >
                                        {renderFieldList(
                                            fields.filter(
                                                (field) =>
                                                    (field.group ?? firstGroupId) === group.id
                                            )
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </>
                ) : (
                    <div className="space-y-4">{renderFieldList(fields)}</div>
                )}
            </Modal>

            <ConfirmDialog
                open={deleteOpen}
                onClose={() => {
                    pendingDeleteId.current = null;
                    pendingDeleteLabel.current = null;
                    setDeleteOpen(false);
                }}
                onConfirm={() => {
                    const id = pendingDeleteId.current;
                    pendingDeleteId.current = null;
                    pendingDeleteLabel.current = null;
                    setDeleteOpen(false);
                    if (id) destroy.mutate(id);
                }}
                title={`Hapus ${pendingDeleteLabel.current ?? title.replace(/^(Manajemen|Daftar) /, '')}?`}
                description="Data yang dihapus tidak dapat dikembalikan."
                confirmLabel="Hapus"
                loading={destroy.isPending}
            />

            {activeNotice ? (
                <Toast
                    message={activeNotice.message}
                    tone={activeNotice.tone}
                    onClose={() => updateNotice(null)}
                />
            ) : null}
        </div>
    );
}
