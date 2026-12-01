import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { resolveEntityVisual } from '@/lib/entities';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { Check, ChevronsUpDown } from 'lucide-react';

type EntityOption = {
    id: number;
    code: string;
    name: string;
};

type EntitySwitcherProps = {
    variant?: 'sidebar' | 'header';
    className?: string;
};

export function EntitySwitcher({ variant = 'sidebar', className }: EntitySwitcherProps) {
    const { entity } = usePage<SharedData>().props;
    const current = entity?.current as EntityOption | null | undefined;
    const available = (entity?.available as EntityOption[] | undefined) ?? [];

    if (!current || available.length === 0) {
        return null;
    }

    const currentVisual = resolveEntityVisual(current.code, current.name);
    const CurrentLogo = currentVisual.logo;

    const switchEntity = (entityId: number) => {
        if (entityId === current.id) {
            return;
        }
        // Pages fetched ahead show the other company's books: drop them, before the switch and again after it.
        router.flushAll();
        router.post('/entities/switch', { entity_id: entityId }, { preserveScroll: true, onSuccess: () => router.flushAll() });
    };

    const renderOptions = () => (
        <>
            <DropdownMenuLabel className="text-muted-foreground text-xs font-medium">
                Switch company
            </DropdownMenuLabel>
            {available.map((item) => {
                const visual = resolveEntityVisual(item.code, item.name);
                const ItemLogo = visual.logo;
                const isActive = item.id === current.id;

                return (
                    <DropdownMenuItem
                        key={item.id}
                        onClick={() => switchEntity(item.id)}
                        className={cn('cursor-pointer gap-2.5 p-2', isActive && 'bg-primary/5')}
                    >
                        <div className="bg-muted/40 flex size-7 shrink-0 items-center justify-center overflow-hidden rounded-md border p-0.5">
                            <ItemLogo className="size-full" />
                        </div>
                        <div className="grid min-w-0 flex-1 text-left leading-tight">
                            <span className="truncate text-sm font-medium">{item.name}</span>
                            <span className="text-muted-foreground truncate text-xs">{visual.plan}</span>
                        </div>
                        {isActive ? (
                            <span className="text-primary inline-flex shrink-0 items-center gap-1 text-[10px] font-semibold tracking-wide uppercase">
                                <Check className="size-3.5" />
                                Active
                            </span>
                        ) : null}
                    </DropdownMenuItem>
                );
            })}
        </>
    );

    if (variant === 'header') {
        return (
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        aria-label={`Active company: ${current.name}. Switch company`}
                        className={cn(
                            'border-border/70 bg-primary/8 text-foreground hover:bg-primary/14 hover:text-foreground data-[state=open]:bg-primary/14 h-10 max-w-[230px] gap-2 rounded-lg border px-2.5 sm:max-w-[260px]',
                            className,
                        )}
                    >
                        <div className="flex size-7 shrink-0 items-center justify-center overflow-hidden rounded-md p-0.5">
                            <CurrentLogo className="size-full" />
                        </div>
                        <div className="grid min-w-0 text-left leading-tight">
                            <span className="truncate text-sm font-semibold">{current.name}</span>
                            <span className="text-muted-foreground hidden truncate text-[11px] sm:block">{currentVisual.plan}</span>
                        </div>
                        <ChevronsUpDown className="size-4 shrink-0 opacity-70" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent className="z-[60] min-w-64 rounded-lg" align="end" sideOffset={6}>
                    {renderOptions()}
                </DropdownMenuContent>
            </DropdownMenu>
        );
    }

    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton
                            size="lg"
                            className={cn(
                                'bg-primary/15 text-sidebar-foreground data-[state=open]:bg-sidebar-accent data-[state=open]:text-sidebar-accent-foreground cursor-pointer',
                                className,
                            )}
                        >
                            <div className="flex aspect-square size-9 shrink-0 items-center justify-center overflow-hidden rounded-lg p-0.5">
                                <CurrentLogo className="size-full" />
                            </div>
                            <div className="grid min-w-0 flex-1 text-left text-sm leading-tight">
                                <span className="truncate font-semibold">{current.name}</span>
                                <span className="truncate text-xs opacity-75">{currentVisual.plan}</span>
                            </div>
                            <ChevronsUpDown className="ml-auto" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        className="w-(--radix-dropdown-menu-trigger-width) min-w-64 rounded-lg"
                        align="start"
                        side="right"
                        sideOffset={4}
                    >
                        {renderOptions()}
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarMenuItem>
        </SidebarMenu>
    );
}
