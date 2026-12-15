import { cn } from '@/lib/utils';
import { RefreshCw } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

type HealthState = {
    configured: boolean;
    connected: boolean;
    label: string | null;
    problem: string | null;
    checked_at: string;
};

const HEALTH_URL = '/integration/optical/health';
const CLIENT_CACHE_MS = 30_000;

let cachedHealth: HealthState | null = null;
let cachedAt = 0;

/**
 * Non-blocking connection status pill for optical-new's HTTP API in the navbar.
 * Caches the reading for 30s across page navigations; clicking refreshes immediately.
 */
export function OpticalStatusBadge({ className }: { className?: string }) {
    const [health, setHealth] = useState<HealthState | null>(cachedHealth);
    const [checking, setChecking] = useState(false);

    const check = useCallback(async (fresh = false) => {
        if (!fresh && cachedHealth && Date.now() - cachedAt < CLIENT_CACHE_MS) {
            setHealth(cachedHealth);
            return;
        }

        setChecking(true);
        try {
            const res = await fetch(fresh ? `${HEALTH_URL}?fresh=1` : HEALTH_URL, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!res.ok) return;
            const data = (await res.json()) as HealthState;
            cachedHealth = data;
            cachedAt = Date.now();
            setHealth(data);
        } catch {
            // Leave prior state or stay hidden if network failed transiently.
        } finally {
            setChecking(false);
        }
    }, []);

    useEffect(() => {
        void check(false);
    }, [check]);

    if (!health) {
        return null;
    }

    const connected = health.connected;
    const tooltip = connected
        ? `Connected to optical-new API${health.label ? ` (${health.label})` : ''}. Click to re-check.`
        : `${health.problem ?? 'Disconnected from optical-new API.'} Click to retry.`;

    return (
        <button
            type="button"
            onClick={() => void check(true)}
            title={tooltip}
            aria-label={tooltip}
            className={cn(
                'inline-flex h-7 shrink-0 items-center gap-1.5 rounded-full border px-2.5 text-xs font-medium transition-colors',
                connected
                    ? 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300 dark:hover:bg-emerald-950'
                    : 'border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300 dark:hover:bg-rose-950',
                className,
            )}
        >
            <span
                className={cn(
                    'size-2 shrink-0 rounded-full',
                    connected ? 'bg-emerald-500' : 'bg-rose-500',
                )}
            />
            <span className="hidden sm:inline">
                {connected ? 'Optical POS Connected' : 'Optical POS Offline'}
            </span>
            <span className="sm:hidden">{connected ? 'POS' : 'POS Off'}</span>
            {checking && <RefreshCw className="size-3 animate-spin opacity-70" />}
        </button>
    );
}
