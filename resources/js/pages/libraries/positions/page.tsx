import { Head, router, useForm } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { Loader2, MoreHorizontal, PencilIcon, PlusIcon, Trash2Icon } from 'lucide-react';
import * as React from 'react';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { DataTable } from '@/components/data-table';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import {
    getLibraryAuditColumns,
    libraryAuditColumnLabels,
    type LibraryAuditFields,
} from '@/components/library-audit-columns';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';

type PositionRow = LibraryAuditFields & {
    id: number;
    code: string;
    name: string;
    department: string | null;
    description: string | null;
    is_active: boolean;
    employees_count?: number;
};

type Props = {
    positions: PositionRow[];
    totalPositions: number;
    pageSize: number;
    currentPage: number;
    search?: string;
    departments?: string[];
};

const URL_BASE = '/libraries/positions';
const breadcrumbs: BreadcrumbItem[] = [{ title: 'Positions', href: URL_BASE }];

const columnLabels: Record<string, string> = {
    code: 'Code',
    name: 'Position',
    department: 'Department',
    employees_count: 'Employees',
    is_active: 'Status',
    ...libraryAuditColumnLabels,
    actions: 'Actions',
};

export default function PositionsPage({
    positions,
    totalPositions,
    pageSize,
    currentPage,
    search = '',
    departments = [],
}: Props) {
    const [formOpen, setFormOpen] = React.useState(false);
    const [deleteOpen, setDeleteOpen] = React.useState(false);
    const [deleting, setDeleting] = React.useState(false);
    const [togglingId, setTogglingId] = React.useState<number | null>(null);
    const [selected, setSelected] = React.useState<PositionRow | null>(null);

    const handleToggleStatus = React.useCallback((item: PositionRow, next: boolean) => {
        setTogglingId(item.id);
        router.put(
            `${URL_BASE}/${item.id}`,
            {
                code: item.code,
                name: item.name,
                department: item.department,
                description: item.description,
                is_active: next,
            },
            { preserveScroll: true, onFinish: () => setTogglingId(null) },
        );
    }, []);

    const openCreate = () => {
        setSelected(null);
        setFormOpen(true);
    };

    const openEdit = (item: PositionRow) => {
        setSelected(item);
        setFormOpen(true);
    };

    const openDelete = (item: PositionRow) => {
        setSelected(item);
        setDeleteOpen(true);
    };

    const columns = React.useMemo<ColumnDef<PositionRow>[]>(
        () => [
            {
                accessorKey: 'code',
                header: 'Code',
                cell: ({ row }) => <span className="font-mono text-xs font-medium">{row.original.code}</span>,
            },
            {
                accessorKey: 'name',
                header: 'Position',
                cell: ({ row }) => (
                    <div>
                        <p className="font-medium">{row.original.name}</p>
                        {row.original.description && (
                            <p className="text-muted-foreground line-clamp-1 text-xs">{row.original.description}</p>
                        )}
                    </div>
                ),
            },
            {
                accessorKey: 'department',
                header: 'Department',
                cell: ({ row }) =>
                    row.original.department ? (
                        <span className="text-sm">{row.original.department}</span>
                    ) : (
                        <span className="text-muted-foreground text-xs">—</span>
                    ),
            },
            {
                accessorKey: 'employees_count',
                header: 'Employees',
                cell: ({ row }) => (
                    <span className="font-mono text-xs tabular-nums">{row.original.employees_count ?? 0}</span>
                ),
            },
            {
                accessorKey: 'is_active',
                header: 'Status',
                cell: ({ row }) => (
                    <div className="flex items-center gap-2" onClick={(e) => e.stopPropagation()}>
                        <Switch
                            checked={row.original.is_active}
                            disabled={togglingId === row.original.id}
                            onCheckedChange={(checked) => handleToggleStatus(row.original, checked)}
                            aria-label={`Toggle status for ${row.original.name}`}
                        />
                        <span className="text-muted-foreground text-xs">
                            {row.original.is_active ? 'Active' : 'Inactive'}
                        </span>
                    </div>
                ),
            },
            ...getLibraryAuditColumns<PositionRow>(),
            {
                id: 'actions',
                header: '',
                enableHiding: false,
                cell: ({ row }) => (
                    <div className="flex justify-end">
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="ghost" size="icon" className="size-8">
                                    <MoreHorizontal className="size-4" />
                                    <span className="sr-only">Open actions</span>
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem onClick={() => openEdit(row.original)}>
                                    <PencilIcon className="mr-2 size-4" /> Edit
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onClick={() => openDelete(row.original)}
                                    className="text-destructive focus:text-destructive"
                                >
                                    <Trash2Icon className="mr-2 size-4" /> Delete
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                ),
            },
        ],
        [handleToggleStatus, togglingId],
    );

    const handlePaginationChange = React.useCallback(
        (params: { pageIndex: number; pageSize: number; search?: string }) => {
            const nextSearch = params.search !== undefined ? params.search.trim() : search.trim();

            router.get(
                URL_BASE,
                {
                    page: params.pageIndex + 1,
                    per_page: params.pageSize,
                    ...(nextSearch !== '' ? { search: nextSearch } : {}),
                },
                {
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                    only: ['positions', 'totalPositions', 'pageSize', 'currentPage', 'search'],
                },
            );
        },
        [search],
    );

    const handleConfirmDelete = () => {
        if (!selected) return;
        setDeleting(true);
        router.delete(`${URL_BASE}/${selected.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                setSelected(null);
                setDeleteOpen(false);
            },
            onFinish: () => setDeleting(false),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Positions" />
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <Heading
                        title="Positions"
                        description="Manage job titles and roles used across the Employee Directory."
                    />
                    <Button type="button" onClick={openCreate} className="shrink-0">
                        <PlusIcon className="size-4" />
                        Add position
                    </Button>
                </div>

                <DataTable
                    columns={columns}
                    data={positions}
                    filterableColumns={{ code: 'Code', name: 'Position', department: 'Department' }}
                    filterPlaceholder="Search code, position, or department..."
                    columnLabels={columnLabels}
                    serverSidePagination={{
                        totalRowCount: totalPositions,
                        pageIndex: Math.max(0, currentPage - 1),
                        pageSize,
                        search,
                        onPaginationChange: handlePaginationChange,
                    }}
                />
            </div>

            <PositionFormDialog
                open={formOpen}
                onOpenChange={setFormOpen}
                position={selected}
                departments={departments}
            />

            <ConfirmDialog
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title="Delete position?"
                description={
                    selected
                        ? `Remove "${selected.name}" (${selected.code}) from the Positions Library? Positions currently assigned to employees cannot be deleted.`
                        : ''
                }
                confirmLabel="Delete"
                variant="destructive"
                loading={deleting}
                onConfirm={handleConfirmDelete}
            />
        </AppLayout>
    );
}

function PositionFormDialog({
    open,
    onOpenChange,
    position,
    departments,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    position: PositionRow | null;
    departments: string[];
}) {
    const isEdit = position !== null;
    const form = useForm({
        code: position?.code ?? '',
        name: position?.name ?? '',
        department: position?.department ?? '',
        description: position?.description ?? '',
        is_active: position?.is_active ?? true,
    });
    const { data, setData, errors, processing } = form;

    React.useEffect(() => {
        if (!open) return;
        form.setData({
            code: position?.code ?? '',
            name: position?.name ?? '',
            department: position?.department ?? '',
            description: position?.description ?? '',
            is_active: position?.is_active ?? true,
        });
        form.clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, position?.id]);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (isEdit && position) {
            form.put(`${URL_BASE}/${position.id}`, opts);
        } else {
            form.post(URL_BASE, opts);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>{isEdit ? 'Edit position' : 'Add position'}</DialogTitle>
                        <DialogDescription>
                            {isEdit
                                ? 'Update this position title or default department.'
                                : 'Add a job title to the library so it is selectable in the Employee Directory.'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-code">Code</Label>
                            <Input
                                id="pos-code"
                                value={data.code}
                                onChange={(e) => setData('code', e.target.value)}
                                placeholder="POS-010"
                                className="font-mono"
                            />
                            <InputError message={errors.code} />
                        </div>
                        <div className="space-y-1.5 sm:col-span-2">
                            <Label htmlFor="pos-name">Position title</Label>
                            <Input
                                id="pos-name"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                placeholder="e.g. Warehouse Staff"
                            />
                            <InputError message={errors.name} />
                        </div>
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="pos-dept">Department (optional)</Label>
                        <Select
                            value={data.department || '__none__'}
                            onValueChange={(v) => setData('department', v === '__none__' ? '' : v)}
                        >
                            <SelectTrigger id="pos-dept">
                                <SelectValue placeholder="Select a department" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="__none__">None</SelectItem>
                                {(data.department && !departments.includes(data.department)
                                    ? [...departments, data.department]
                                    : departments
                                ).map((d) => (
                                    <SelectItem key={d} value={d}>
                                        {d}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={errors.department} />
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="pos-desc">Description (optional)</Label>
                        <Textarea
                            id="pos-desc"
                            rows={2}
                            value={data.description}
                            onChange={(e) => setData('description', e.target.value)}
                            placeholder="Brief summary of responsibilities..."
                        />
                        <InputError message={errors.description} />
                    </div>

                    <div className="flex items-center justify-between rounded-lg border px-3.5 py-2.5">
                        <div>
                            <Label htmlFor="pos-active" className="text-sm font-medium">
                                Active
                            </Label>
                            <p className="text-muted-foreground text-xs">Inactive positions are hidden from new employee forms.</p>
                        </div>
                        <Switch
                            id="pos-active"
                            checked={data.is_active}
                            onCheckedChange={(v) => setData('is_active', v)}
                        />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <Loader2 className="size-4 animate-spin" />}
                            {isEdit ? 'Save changes' : 'Create position'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
