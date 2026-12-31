import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { toast } from '@/lib/toast';
import type { SharedData } from '@/types';
import { useForm, usePage } from '@inertiajs/react';
import { Undo2 } from 'lucide-react';
import { firstError, REQUESTS_URL, type RequestItem } from '../lib';

type Props = {
    source: RequestItem['source'];
    id: number;
    employeeId?: number;
    label: string;
};

export function ReopenRequest({ source, id, employeeId, label }: Props) {
    const { auth } = usePage<SharedData>().props;
    const confirm = useConfirm();
    const form = useForm({});

    if (!auth.user?.roles?.includes('Admin') || auth.user.employee_id === employeeId) return null;

    return (
        <Button
            variant="outline"
            size="sm"
            className="mt-1 flex h-7 gap-1 px-2"
            disabled={form.processing}
            onClick={async (event) => {
                event.stopPropagation();
                const ok = await confirm({
                    title: 'Return this request to pending?',
                    description:
                        source === 'leave'
                            ? 'The request will need a new decision. Any tracked leave credits will be reserved again.'
                            : 'The request will need a new decision. The time record will stay unchanged.',
                    confirmLabel: label,
                });
                if (ok) {
                    form.post(`${REQUESTS_URL}/${source}/${id}/reopen`, {
                        preserveScroll: true,
                        onError: (errors) => toast.error(firstError(errors)),
                    });
                }
            }}
        >
            <Undo2 className="size-3.5" /> {label}
        </Button>
    );
}
