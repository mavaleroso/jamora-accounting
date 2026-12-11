import { useViewModeSwitch } from '@/hooks/use-view-mode-switch';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { UserRound } from 'lucide-react';

/** Reminds a dual-role user that they are in the employee view, with one click back to their workspace view. */
export function EmployeeViewBanner() {
    const { auth } = usePage<SharedData>().props;
    const { switchTo, switching } = useViewModeSwitch();
    if (auth?.viewMode !== 'employee') return null;

    const primaryRole = (auth.user?.roles ?? []).find((r) => r !== 'Employee');
    const backLabel = primaryRole ? `Back to ${primaryRole.toLowerCase()} view` : 'Back to admin view';

    return (
        <div className="bg-primary/10 text-foreground flex items-center justify-center gap-2 border-b px-4 py-1.5 text-xs print:hidden">
            <UserRound className="size-3.5 shrink-0" />
            <span>You are in the employee view.</span>
            <button
                type="button"
                disabled={switching}
                onClick={() => switchTo('admin')}
                className="text-primary font-semibold underline-offset-2 hover:underline disabled:opacity-60"
            >
                {backLabel}
            </button>
        </div>
    );
}
