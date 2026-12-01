import { isEntityScopedPath } from '@/components/app-sidebar-header';
import { Badge } from '@/components/ui/badge';
import { useContentWidth } from '@/hooks/use-app-layout';
import { shellWidthClass } from '@/lib/app-shell-layout';
import { resolveEntityVisual } from '@/lib/entities';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { Building2 } from 'lucide-react';

type EntityOption = {
    id: number;
    code: string;
    name: string;
};

/**
 * Displayed as a contextual company header bar on every module that has the company switcher,
 * elaborating which company's books, transactions and reports are currently selected.
 */
export function ActiveCompanyHeader() {
    const { props, url } = usePage<SharedData>();
    const current = props.entity?.current as EntityOption | null | undefined;
    const available = (props.entity?.available as EntityOption[] | undefined) ?? [];
    const { contentWidth } = useContentWidth();

    if (!isEntityScopedPath(url) || !current || available.length === 0) {
        return null;
    }

    const visual = resolveEntityVisual(current.code, current.name);
    const Logo = visual.logo;

    return (
        <div className="border-border/60 bg-primary/[0.035] dark:bg-primary/[0.08] border-b print:hidden">
            <div
                className={cn(
                    shellWidthClass(contentWidth),
                    'flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-2.5 sm:px-6',
                )}
            >
                <div className="flex min-w-0 items-center gap-3">
                    <div className="bg-card border-border/70 flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-lg border p-1 shadow-2xs">
                        <Logo className="size-full" />
                    </div>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-muted-foreground inline-flex items-center gap-1 text-[11px] font-semibold tracking-wider uppercase">
                                <Building2 className="text-primary size-3" />
                                Selected Company
                            </span>
                            <span className="text-muted-foreground/40">•</span>
                            <span className="text-foreground truncate text-sm font-semibold">{current.name}</span>
                            <Badge variant="secondary" className="h-5 px-1.5 font-mono text-[10px] font-medium">
                                {current.code}
                            </Badge>
                        </div>
                        <p className="text-muted-foreground truncate text-xs">
                            <span className="text-foreground/80 font-medium">{visual.plan}</span>
                            {' — '}
                            {visual.description}
                        </p>
                    </div>
                </div>

                {available.length > 1 && (
                    <span className="text-muted-foreground hidden shrink-0 text-xs md:inline">
                        Scoped to <strong className="text-foreground font-medium">{current.name}</strong> ({available.length} companies available)
                    </span>
                )}
            </div>
        </div>
    );
}
