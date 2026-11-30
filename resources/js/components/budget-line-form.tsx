import { useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { maskBRLInput, parseBRLToCents } from '@/lib/currency';
import planRoute from '@/routes/plan';

/**
 * Só cria conta fixa. A renda é uma linha única mantida pelo servidor e não
 * passa por aqui.
 */
export function BudgetLineForm() {
    const form = useForm({
        kind: 'expense',
        name: '',
        default_amount_cents: 0,
    });
    const [amount, setAmount] = useState('');

    function submit(event: FormEvent) {
        event.preventDefault();

        form.post(planRoute.lines.store().url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('name', 'default_amount_cents');
                setAmount('');
            },
        });
    }

    return (
        <form onSubmit={submit} className="flex items-center gap-2 p-2">
            <Input
                value={form.data.name}
                onChange={(event) => form.setData('name', event.target.value)}
                placeholder="Nova conta"
                className="h-8 w-48"
            />
            <Input
                value={amount}
                onChange={(event) => {
                    const masked = maskBRLInput(event.target.value);

                    setAmount(masked);
                    form.setData(
                        'default_amount_cents',
                        parseBRLToCents(masked),
                    );
                }}
                placeholder="Valor estimado"
                inputMode="numeric"
                className="h-8 w-36"
            />
            <Button type="submit" size="sm" disabled={form.processing}>
                <Plus /> Adicionar
            </Button>
        </form>
    );
}
