import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';
import type { SharedData, User } from '@/types';
import { usePage } from '@inertiajs/react';
import { ShieldCheck, UserRound } from 'lucide-react';

export function UserInfo({
    user,
    showPosition = true,
    showRole = true,
    detailsClassName,
}: {
    user: User;
    showPosition?: boolean;
    showRole?: boolean;
    detailsClassName?: string;
}) {
    const getInitials = useInitials();
    const { auth } = usePage<SharedData>().props;
    const roles = Array.isArray(user.roles) ? user.roles : [];
    const primaryRole = roles.find((r) => r !== 'Employee') ?? roles[0];
    const isEmployeePov = auth?.viewMode === 'employee' || (roles.length > 0 && roles.every((r) => r === 'Employee'));
    const rawRole = isEmployeePov ? 'Employee' : primaryRole;
    const activeRole = rawRole ? rawRole.replace(/\s+Only$/i, '') : undefined;
    const PovIcon = isEmployeePov ? UserRound : ShieldCheck;

    return (
        <>
            <Avatar className="h-8 w-8 overflow-hidden rounded-lg">
                <AvatarImage src={user.avatar ?? undefined} alt={user.name} />
                <AvatarFallback className="rounded-lg bg-sidebar-primary/25 text-xs font-medium text-sidebar-primary">
                    {getInitials(user.name)}
                </AvatarFallback>
            </Avatar>
            <div className={cn('grid min-w-0 flex-1 text-left text-sm leading-tight', detailsClassName)}>
                <span className="truncate font-medium">{user.name}</span>
                {showRole && activeRole ? (
                    <span className="mt-0.5 flex items-center">
                        <span
                            className={cn(
                                'inline-flex max-w-full items-center gap-1 rounded px-1.5 py-0.5 text-[10px] font-semibold tracking-wide uppercase',
                                isEmployeePov
                                    ? 'bg-sky-500/15 text-sky-400 ring-1 ring-sky-500/30'
                                    : 'bg-amber-500/15 text-amber-400 ring-1 ring-amber-500/30',
                            )}
                        >
                            <PovIcon className="size-2.5 shrink-0" />
                            <span className="truncate">{activeRole}</span>
                        </span>
                    </span>
                ) : showPosition && user.position ? (
                    <span className="truncate text-xs opacity-70">{user.position}</span>
                ) : null}
            </div>
        </>
    );
}
