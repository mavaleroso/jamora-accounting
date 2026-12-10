import type { ColumnDef } from '@tanstack/react-table';
import { PersonAvatar } from '@/components/person-avatar';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';

export type LibraryAuditUser = {
    id: number;
    name?: string | null;
    username?: string | null;
    avatar?: string | null;
};

/** @deprecated Kept as alias for backwards compatibility. */
export type LibraryCreator = LibraryAuditUser;

export type LibraryAuditFields = {
    created_at?: string | null;
    updated_at?: string | null;
    updater?: LibraryAuditUser | null;
    creator?: LibraryAuditUser | null;
};

export const libraryAuditColumnLabels: Record<string, string> = {
    updater: 'Updated by',
    created_at: 'Created',
    updated_at: 'Updated',
};

export function formatLibraryTimestamp(value?: string | null): string {
    if (!value) return '—';
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return '—';
    return d.toLocaleString('en-PH', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}

function userAvatarSrc(avatar?: string | null): string | null {
    if (!avatar) return null;
    return avatar.startsWith('http') || avatar.startsWith('/') ? avatar : `/storage/${avatar.replace(/^\/+/, '')}`;
}

export function UpdatedByAvatar({ user }: { user?: LibraryAuditUser | null }) {
    if (!user) {
        return <span className="text-muted-foreground text-xs">—</span>;
    }

    const label = user.name || user.username || `User #${user.id}`;
    const seed = user.username || String(user.id);

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <div className="inline-flex cursor-default items-center" aria-label={label}>
                    <PersonAvatar
                        src={userAvatarSrc(user.avatar)}
                        seed={seed}
                        name={label}
                        className="size-7 ring-1 ring-border"
                    />
                </div>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

export function getLibraryAuditColumns<T extends LibraryAuditFields>(): ColumnDef<T>[] {
    return [
        {
            id: 'updater',
            accessorFn: (row) => row.updater?.name ?? row.updater?.username ?? '',
            header: 'Updated by',
            cell: ({ row }) => <UpdatedByAvatar user={row.original.updater ?? row.original.creator} />,
        },
        {
            accessorKey: 'created_at',
            header: 'Created',
            cell: ({ row }) => (
                <span className="text-muted-foreground whitespace-nowrap text-xs tabular-nums">
                    {formatLibraryTimestamp(row.original.created_at)}
                </span>
            ),
        },
        {
            accessorKey: 'updated_at',
            header: 'Updated',
            cell: ({ row }) => (
                <span className="text-muted-foreground whitespace-nowrap text-xs tabular-nums">
                    {formatLibraryTimestamp(row.original.updated_at)}
                </span>
            ),
        },
    ];
}
