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
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';

type DepartmentRow = LibraryAuditFields & {
    id: number;
    code: string;
    name: string;
    description: string | null;
    is_active: boolean;
    employees_count?: number;
    positions_count?: number;
};

type Props = {
    departments: DepartmentRow[];
    totalDepartments: number;
    pageSize: number;
    currentPage: number;
    search?: string;
};

const URL_BASE = '/libraries/departments';
const breadcrumbs: BreadcrumbItem[] = [{ title: 'Departments', href: URL_BASE }];

const columnLabels: Record<string, string> = {
    code: 'Code',
    name: 'Department',
    employees_count: 'Employees',
    positions_count: 'Positions',
    is_active: 'Status',
    ...libraryAuditColumnLabels,
    actions: 'Actions',
};

export default function DepartmentsPage({
    departments,
    totalDepartments,
    pageSize,
    currentPage,
    search = '',
}: Props) {
    const [formOpen, setFormOpen] = React.useState(false);
    const [deleteOpen, setDeleteOpen] = React.useState(false);
    const [deleting, setDeleting] = React.useState(false);
    const [togglingId, setTogglingId] = React.useState<number | null>(null);
    const [selected, setSelected] = React.useState<DepartmentRow | null>(null);

    const openCreate = () => {
        setSelected(null);
        setFormOpen(true);
    };

    const openEdit = (item: DepartmentRow) => {
        setSelected(item);
        setFormOpen(true);
    };

    const openDelete = (item: DepartmentRow) => {
        setSelected(item);
        setDeleteOpen(true);
    };

    const handleToggleStatus = React.useCallback((item: DepartmentRow, next: boolean) => {
        setTogglingId(item.id);
        router.put(
            `${URL_BASE}/${item.id}`,
            {
                code: item.code,
                name: item.name,
                description: item.description,
                is_active: next,
            },
            { preserveScroll: true, onFinish: () => setTogglingId(null) },
        );
    }, []);

    const columns = React.useMemo<ColumnDef<DepartmentRow>[]>(
        () => [
            {
                accessorKey: 'code',
                header: 'Code',
                cell: ({ row }) => <span className="font-mono text-xs font-medium">{row.original.code}</span>,
            },
            {
                accessorKey: 'name',
                header: 'Department',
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
                accessorKey: 'employees_count',
                header: 'Employees',
                cell: ({ row }) => (
                    <span className="font-mono text-xs tabular-nums">{row.original.employees_count ?? 0}</span>
                ),
            },
            {
                accessorKey: 'positions_count',
                header: 'Positions',
                cell: ({ row }) => (
                    <span className="font-mono text-xs tabular-nums">{row.original.positions_count ?? 0}</span>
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
            ...getLibraryAuditColumns<DepartmentRow>(),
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
                    only: ['departments', 'totalDepartments', 'pageSize', 'currentPage', 'search'],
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
            <Head title="Departments" />
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <Heading
                        title="Departments"
                        description="Manage departments used across Employees, Positions, and Payroll Sheets."
                    />
                    <Button type="button" onClick={openCreate} className="shrink-0">
                        <PlusIcon className="size-4" />
                        Add department
                    </Button>
                </div>

                <DataTable
                    columns={columns}
                    data={departments}
                    filterableColumns={{ code: 'Code', name: 'Department' }}
                    filterPlaceholder="Search code or department..."
                    columnLabels={columnLabels}
                    serverSidePagination={{
                        totalRowCount: totalDepartments,
                        pageIndex: Math.max(0, currentPage - 1),
                        pageSize,
                        search,
                        onPaginationChange: handlePaginationChange,
                    }}
                />
            </div>

            <DepartmentFormDialog open={formOpen} onOpenChange={setFormOpen} department={selected} />

            <ConfirmDialog
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title="Delete department?"
                description={
                    selected
                        ? `Remove "${selected.name}" (${selected.code}) from the Departments Library? Departments assigned to employees or positions cannot be deleted.`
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

function DepartmentFormDialog({
    open,
    onOpenChange,
    department,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    department: DepartmentRow | null;
}) {
    const isEdit = department !== null;
    const form = useForm({
        code: department?.code ?? '',
        name: department?.name ?? '',
        description: department?.description ?? '',
        is_active: department?.is_active ?? true,
    });
    const { data, setData, errors, processing } = form;

    React.useEffect(() => {
        if (!open) return;
        form.setData({
            code: department?.code ?? '',
            name: department?.name ?? '',
            description: department?.description ?? '',
            is_active: department?.is_active ?? true,
        });
        form.clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, department?.id]);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (isEdit && department) {
            form.put(`${URL_BASE}/${department.id}`, opts);
        } else {
            form.post(URL_BASE, opts);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>{isEdit ? 'Edit department' : 'Add department'}</DialogTitle>
                        <DialogDescription>
                            {isEdit
                                ? 'Update this department name or description. Assigned employees and positions update automatically.'
                                : 'Add a department to the library so it can be assigned to positions and employees.'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="dept-code">Code</Label>
                            <Input
                                id="dept-code"
                                value={data.code}
                                onChange={(e) => setData('code', e.target.value)}
                                placeholder="DEPT-004"
                                className="font-mono"
                            />
                            <InputError message={errors.code} />
                        </div>
                        <div className="space-y-1.5 sm:col-span-2">
                            <Label htmlFor="dept-name">Department name</Label>
                            <Input
                                id="dept-name"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                placeholder="e.g. FINANCE"
                            />
                            <InputError message={errors.name} />
                        </div>
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="dept-desc">Description (optional)</Label>
                        <Textarea
                            id="dept-desc"
                            rows={2}
                            value={data.description}
                            onChange={(e) => setData('description', e.target.value)}
                            placeholder="Brief summary of department scope..."
                        />
                        <InputError message={errors.description} />
                    </div>

                    <div className="flex items-center justify-between rounded-lg border px-3.5 py-2.5">
                        <div>
                            <Label htmlFor="dept-active" className="text-sm font-medium">
                                Active
                            </Label>
                            <p className="text-muted-foreground text-xs">Inactive departments are hidden from employee and position options.</p>
                        </div>
                        <Switch
                            id="dept-active"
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
                            {isEdit ? 'Save changes' : 'Create department'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
